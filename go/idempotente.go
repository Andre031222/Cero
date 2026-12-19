package cero

import (
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"strings"
	"sync"
	"time"
)

const (
	retencionIdempotente = 24 * time.Hour
	topeGuardable        = 1 << 20
	entradasIdempotente  = 10000
	octetosIdempotente   = 256 << 20
	purgaIdempotente     = 5 * time.Second
)

var ErrAlmacenLleno = errors.New("el almacén de idempotencia está lleno")

type Guardada struct {
	Huella    string
	Lista     bool
	Usada     bool
	Estado    int
	Tipo      string
	Cuerpo    []byte
	Cabeceras [][2]string
	Vence     time.Time
}

type Almacen interface {
	Reservar(clave string, g Guardada) (Guardada, bool, error)
	Guardar(clave string, g Guardada) error
	Liberar(clave string) error
}

type almacenMemoria struct {
	mu       sync.Mutex
	entradas map[string]Guardada
	octetos  int
	purgado  time.Time
}

func AlmacenEnMemoria() Almacen {
	return &almacenMemoria{entradas: map[string]Guardada{}}
}

func peso(g Guardada) int {
	if g.Lista {
		return len(g.Cuerpo) + 256
	}
	return topeGuardable + 256
}

func (a *almacenMemoria) quitar(clave string) {
	if g, hay := a.entradas[clave]; hay {
		a.octetos -= peso(g)
		delete(a.entradas, clave)
	}
}

func (a *almacenMemoria) Reservar(clave string, g Guardada) (Guardada, bool, error) {
	a.mu.Lock()
	defer a.mu.Unlock()
	ahora := time.Now()
	if ahora.Sub(a.purgado) > purgaIdempotente {
		for k, e := range a.entradas {
			if ahora.After(e.Vence) {
				a.quitar(k)
			}
		}
		a.purgado = ahora
	}
	if e, hay := a.entradas[clave]; hay {
		if ahora.Before(e.Vence) {
			return e, false, nil
		}
		a.quitar(clave)
	}
	if len(a.entradas) >= entradasIdempotente || a.octetos+peso(g) > octetosIdempotente {
		return Guardada{}, false, ErrAlmacenLleno
	}
	a.entradas[clave] = g
	a.octetos += peso(g)
	return g, true, nil
}

func (a *almacenMemoria) Guardar(clave string, g Guardada) error {
	a.mu.Lock()
	defer a.mu.Unlock()
	a.quitar(clave)
	a.entradas[clave] = g
	a.octetos += peso(g)
	return nil
}

func (a *almacenMemoria) Liberar(clave string) error {
	a.mu.Lock()
	defer a.mu.Unlock()
	a.quitar(clave)
	return nil
}

func (s *Aplicacion) Idempotente(almacen ...Almacen) *Aplicacion {
	s.almacen = AlmacenEnMemoria()
	if len(almacen) > 0 {
		s.almacen = almacen[0]
	}
	return s
}

func claveValida(clave string) bool {
	if len(clave) < 1 || len(clave) > 255 {
		return false
	}
	for i := range len(clave) {
		c := clave[i]
		if !(c >= 'A' && c <= 'Z' || c >= 'a' && c <= 'z' || c >= '0' && c <= '9' || strings.IndexByte("-_.:", c) >= 0) {
			return false
		}
	}
	return true
}

func resumen(partes ...[]byte) string {
	h := sha256.New()
	for _, parte := range partes {
		r := sha256.Sum256(parte)
		h.Write(r[:])
	}
	return hex.EncodeToString(h.Sum(nil))
}

func (s *Aplicacion) idempotente(resolucion resolucion, p *Peticion) Respuesta {
	valor, hay := p.cabeceras["idempotency-key"]
	if !hay {
		r, _ := s.actuar(resolucion, p)
		return r
	}
	if len(valor) >= 2 && valor[0] == '"' && valor[len(valor)-1] == '"' {
		valor = valor[1 : len(valor)-1]
	}
	if !claveValida(valor) {
		return Estado(400, "Idempotency-Key mal formada")
	}
	camino, consulta, _ := strings.Cut(p.Destino, "?")
	huella := resumen([]byte(p.Metodo), []byte(camino), []byte(consulta), p.Cuerpo)
	clave := resumen([]byte(p.cabeceras["authorization"]), []byte(p.cabeceras["cookie"]), []byte(valor))
	previa, nueva, err := s.almacen.Reservar(clave, Guardada{Huella: huella, Vence: time.Now().Add(s.apagado)})
	if err != nil {
		s.registro.Printf("idempotencia: %v", err)
		return Estado(503, "el almacén de idempotencia está lleno").Con("Retry-After", "60")
	}
	if !nueva {
		switch {
		case previa.Huella != huella:
			return Estado(422, "la misma Idempotency-Key con otra petición")
		case !previa.Lista && !previa.Usada:
			return Estado(409, "la petición con esta Idempotency-Key sigue en curso")
		case previa.Usada:
			return Estado(409, "la primera respuesta con esta Idempotency-Key no se pudo guardar")
		}
		return Respuesta{Estado: previa.Estado, Tipo: previa.Tipo, Cuerpo: previa.Cuerpo, Cabeceras: previa.Cabeceras}.Con("Idempotent-Replayed", "true")
	}
	liberar := true
	defer func() {
		if liberar {
			s.almacen.Liberar(clave)
		}
	}()
	r, fallo := s.actuar(resolucion, p)
	if fallo {
		return r
	}
	liberar = false
	g := Guardada{Huella: huella, Vence: time.Now().Add(retencionIdempotente)}
	if r.Estado >= 500 || len(r.Cuerpo) > topeGuardable {
		if r.Estado < 500 {
			s.registro.Printf("idempotencia: %s %s dio una respuesta de más de 1 MiB y no se guardó", p.Metodo, resolucion.molde)
		}
		g.Usada = true
	} else {
		g.Lista, g.Estado, g.Tipo, g.Cuerpo = true, r.Estado, r.Tipo, r.Cuerpo
		for _, c := range r.Cabeceras {
			if !strings.EqualFold(c[0], "set-cookie") {
				g.Cabeceras = append(g.Cabeceras, c)
			}
		}
	}
	if err := s.almacen.Guardar(clave, g); err != nil {
		s.registro.Printf("idempotencia: %v", err)
	}
	return r
}
