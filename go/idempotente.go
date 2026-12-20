package cero

import (
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"slices"
	"strings"
	"sync"
	"time"
)

const (
	retencionIdempotente = 24 * time.Hour
	topeGuardable        = 64 << 10
	entradasIdempotente  = 100_000
	octetosIdempotente   = 256 << 20
	purgaIdempotente     = 5 * time.Second
	arriendoIdempotente  = 30 * time.Second
)

var ErrAlmacenLleno = errors.New("el almacén de idempotencia está lleno")

type Fase int

const (
	EnCurso Fase = iota
	Guardada
	Usada
)

type Entrada struct {
	Ficha     string
	Huella    string
	Fase      Fase
	Respuesta Respuesta
	Vence     time.Time
}

type Almacen interface {
	Reservar(clave string, e Entrada) (previa Entrada, nueva bool, err error)
	Renovar(clave, ficha string, vence time.Time) error
	Guardar(clave string, e Entrada) error
}

type almacenMemoria struct {
	mu       sync.Mutex
	entradas map[string]Entrada
	octetos  int
	purgado  time.Time
}

func AlmacenEnMemoria() Almacen {
	return &almacenMemoria{entradas: map[string]Entrada{}}
}

func octetos(r Respuesta) int {
	n := len(r.Cuerpo) + len(r.Tipo)
	for _, c := range r.Cabeceras {
		n += len(c[0]) + len(c[1])
	}
	return n
}

func peso(e Entrada) int {
	if e.Fase == EnCurso {
		return topeGuardable + 512
	}
	return octetos(e.Respuesta) + 512
}

func (a *almacenMemoria) poner(clave string, e Entrada) {
	a.quitar(clave)
	a.entradas[clave] = e
	a.octetos += peso(e)
}

func (a *almacenMemoria) quitar(clave string) {
	if e, hay := a.entradas[clave]; hay {
		a.octetos -= peso(e)
		delete(a.entradas, clave)
	}
}

func vencida(e Entrada, ahora time.Time) bool {
	return e.Fase != EnCurso && ahora.After(e.Vence)
}

func (a *almacenMemoria) Reservar(clave string, e Entrada) (Entrada, bool, error) {
	a.mu.Lock()
	defer a.mu.Unlock()
	ahora := time.Now()
	if ahora.Sub(a.purgado) > purgaIdempotente {
		for k, v := range a.entradas {
			if vencida(v, ahora) {
				a.quitar(k)
			}
		}
		a.purgado = ahora
	}
	if previa, hay := a.entradas[clave]; hay && !vencida(previa, ahora) {
		return previa, false, nil
	}
	a.quitar(clave)
	if len(a.entradas) >= entradasIdempotente || a.octetos+peso(e) > octetosIdempotente {
		return Entrada{}, false, ErrAlmacenLleno
	}
	a.poner(clave, e)
	return e, true, nil
}

func (a *almacenMemoria) Renovar(clave, ficha string, vence time.Time) error {
	return nil
}

func (a *almacenMemoria) Guardar(clave string, e Entrada) error {
	a.mu.Lock()
	defer a.mu.Unlock()
	if previa, hay := a.entradas[clave]; hay && previa.Fase == EnCurso && previa.Ficha == e.Ficha {
		a.poner(clave, e)
	}
	return nil
}

func (s *Aplicacion) Idempotente() *Aplicacion {
	return s.IdempotenteEn(AlmacenEnMemoria())
}

func (s *Aplicacion) IdempotenteEn(almacen Almacen) *Aplicacion {
	s.almacen = almacen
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

func identidad(autorizacion string) string {
	esquema, credencial, _ := strings.Cut(strings.ReplaceAll(autorizacion, "\t", " "), " ")
	return strings.ToLower(esquema) + " " + strings.TrimSpace(credencial)
}

func ficha() string {
	b := make([]byte, 16)
	rand.Read(b)
	return hex.EncodeToString(b)
}

func (s *Aplicacion) renovar(clave, propia string, listo chan struct{}) {
	pulso := time.NewTicker(arriendoIdempotente / 2)
	defer pulso.Stop()
	for {
		select {
		case <-listo:
			return
		case <-pulso.C:
			if err := s.almacen.Renovar(clave, propia, time.Now().Add(arriendoIdempotente)); err != nil {
				s.registro.Printf("idempotencia: no se pudo renovar la marca en curso: %v", err)
			}
		}
	}
}

func (s *Aplicacion) idempotente(resolucion resolucion, p *Peticion) Respuesta {
	valor, hay := p.cabeceras["idempotency-key"]
	if !hay {
		return s.actuar(resolucion, p)
	}
	if len(valor) >= 2 && valor[0] == '"' && valor[len(valor)-1] == '"' {
		valor = valor[1 : len(valor)-1]
	}
	if !claveValida(valor) {
		return Estado(400, "Idempotency-Key mal formada")
	}
	camino, consulta, _ := strings.Cut(p.Destino, "?")
	huella := resumen([]byte(p.Metodo), []byte(camino), []byte(consulta), p.Cuerpo)
	clave := resumen([]byte(identidad(p.cabeceras["authorization"])), []byte(idDeCookie(p.cabeceras["cookie"])), []byte(valor))
	propia := ficha()
	previa, nueva, err := s.almacen.Reservar(clave, Entrada{Ficha: propia, Huella: huella, Vence: time.Now().Add(arriendoIdempotente)})
	if err != nil {
		s.registro.Printf("idempotencia: %v", err)
		return Estado(503, "el almacén de idempotencia no admite la clave ahora").Con("Retry-After", "60")
	}
	if !nueva {
		switch {
		case previa.Huella != huella:
			return Estado(422, "la misma Idempotency-Key con otra petición")
		case previa.Fase == EnCurso:
			return Estado(409, "la petición con esta Idempotency-Key sigue en curso")
		case previa.Fase == Usada:
			return Estado(409, "la primera respuesta con esta Idempotency-Key no se pudo guardar")
		}
		return previa.Respuesta.Con("Idempotent-Replayed", "true")
	}
	listo := make(chan struct{})
	go s.renovar(clave, propia, listo)
	r := s.actuar(resolucion, p)
	close(listo)
	guardada := r
	guardada.Cabeceras = slices.DeleteFunc(slices.Clone(r.Cabeceras), func(c [2]string) bool {
		return strings.EqualFold(c[0], "set-cookie")
	})
	e := Entrada{Ficha: propia, Huella: huella, Fase: Usada, Vence: time.Now().Add(retencionIdempotente)}
	if octetos(guardada) > topeGuardable {
		s.registro.Printf("idempotencia: %s %s dio una respuesta de más de 64 KiB y no se guardó", p.Metodo, resolucion.molde)
	} else {
		guardada.Cuerpo = slices.Clone(r.Cuerpo)
		e.Fase, e.Respuesta = Guardada, guardada
	}
	if err := s.almacen.Guardar(clave, e); err != nil {
		s.registro.Printf("idempotencia: %s %s no pudo guardar su respuesta: %v", p.Metodo, resolucion.molde, err)
	}
	return r
}
