package cero

import (
	"crypto/hmac"
	"crypto/sha256"
	"crypto/subtle"
	"encoding/hex"
	"encoding/json"
	"strconv"
	"strings"
	"sync"
	"time"
)

const (
	toleranciaAvisos = 300 * time.Second
	topeAvisos       = 1 << 20
	purgaAvisos      = 5 * time.Second
)

type aviso struct {
	molde      *molde
	secreto    []byte
	cabecera   string
	tolerancia time.Duration
	mu         sync.Mutex
	vistos     map[string]estadoAviso
	purgado    time.Time
}

type estadoAviso struct {
	visto bool
	hasta time.Time
}

type OpcionAviso func(*aviso)

func CabeceraFirma(nombre string) OpcionAviso {
	return func(a *aviso) { a.cabecera = nombre }
}

func Tolerancia(d time.Duration) OpcionAviso {
	return func(a *aviso) { a.tolerancia = d }
}

func (s *Aplicacion) Aviso(camino, secreto string, accion Accion, opciones ...OpcionAviso) *Aplicacion {
	a := &aviso{secreto: []byte(secreto), cabecera: "Firma", tolerancia: toleranciaAvisos, vistos: map[string]estadoAviso{}}
	for _, o := range opciones {
		o(a)
	}
	switch {
	case len(a.secreto) < 16:
		s.malas = append(s.malas, "el secreto del aviso "+camino+" tiene que tener 16 octetos o más")
		return s
	case !esToken(a.cabecera):
		s.malas = append(s.malas, "la cabecera de firma del aviso "+camino+" no es un token")
		return s
	case a.tolerancia <= 0:
		s.malas = append(s.malas, "la tolerancia del aviso "+camino+" tiene que ser mayor que cero")
		return s
	}
	m, err := nuevoMolde(camino)
	if err != nil {
		s.malas = append(s.malas, err.Error())
		return s
	}
	a.molde = m
	s.avisos = append(s.avisos, a)
	return s.registrar("POST", camino, a.envolver(accion))
}

func (s *Aplicacion) esAviso(p *Peticion) bool {
	camino := p.Camino()
	for _, a := range s.avisos {
		if _, ok := a.molde.casar(camino); ok {
			return true
		}
	}
	return false
}

func (s *Aplicacion) topeDe(p *Peticion) int {
	if s.esAviso(p) {
		return topeAvisos
	}
	return s.maxCuerpo
}

func noAutentico() Respuesta {
	return Estado(401, "firma no válida").Con("WWW-Authenticate", "Firma")
}

func (a *aviso) firma(valor string) (int64, [][]byte, bool) {
	var t string
	var firmas [][]byte
	conT := false
	for parte := range strings.SplitSeq(valor, ",") {
		clave, dato, ok := strings.Cut(strings.TrimSpace(parte), "=")
		if !ok {
			return 0, nil, false
		}
		switch clave {
		case "t":
			if conT {
				return 0, nil, false
			}
			t, conT = dato, true
		case "v1":
			b, err := hex.DecodeString(dato)
			if err != nil {
				b = nil
			}
			firmas = append(firmas, b)
		}
	}
	if !conT || len(firmas) == 0 || t == "" || len(t) > 18 || strings.Trim(t, "0123456789") != "" {
		return 0, nil, false
	}
	n, err := strconv.ParseInt(t, 10, 64)
	return n, firmas, err == nil
}

func (a *aviso) envolver(accion Accion) Accion {
	return func(p *Peticion) any {
		nombre := strings.ToLower(a.cabecera)
		valor, hay := p.cabeceras[nombre]
		if !hay || p.repetidas[nombre] {
			return Estado(400, "falta la cabecera de firma o viene dos veces")
		}
		t, firmas, ok := a.firma(valor)
		if !ok {
			return Estado(400, "cabecera de firma ilegible")
		}
		mac := hmac.New(sha256.New, a.secreto)
		mac.Write([]byte(strconv.FormatInt(t, 10) + "."))
		mac.Write(p.Cuerpo)
		esperada := mac.Sum(nil)
		valida := 0
		for _, f := range firmas {
			valida |= subtle.ConstantTimeCompare(f, esperada)
		}
		if valida != 1 {
			return noAutentico()
		}
		ahora := time.Now()
		desfase := ahora.Sub(time.Unix(t, 0))
		if desfase > a.tolerancia || desfase < -a.tolerancia {
			return noAutentico()
		}
		if !json.Valid(p.Cuerpo) {
			return Estado(400, "el aviso no es JSON")
		}
		resumen := sha256.Sum256(p.Cuerpo)
		clave := strconv.FormatInt(t, 10) + "." + hex.EncodeToString(resumen[:])
		if r, ok := a.reservar(clave, ahora, time.Unix(t, 0).Add(a.tolerancia)); !ok {
			return r
		}
		bien := false
		defer func() { a.terminar(clave, bien) }()
		v := accion(p)
		if _, esError := v.(error); esError {
			return v
		}
		r := comoRespuesta(v)
		bien = r.Estado >= 200 && r.Estado < 300
		return r
	}
}

func (a *aviso) reservar(clave string, ahora, hasta time.Time) (Respuesta, bool) {
	a.mu.Lock()
	defer a.mu.Unlock()
	if ahora.Sub(a.purgado) > purgaAvisos {
		for k, e := range a.vistos {
			if ahora.After(e.hasta) {
				delete(a.vistos, k)
			}
		}
		a.purgado = ahora
	}
	if e, hay := a.vistos[clave]; hay {
		if e.visto {
			return Estado(200, map[string]bool{"repetido": true}), false
		}
		return Estado(409, "el mismo aviso sigue en curso"), false
	}
	a.vistos[clave] = estadoAviso{hasta: hasta}
	return Respuesta{}, true
}

func (a *aviso) terminar(clave string, bien bool) {
	a.mu.Lock()
	defer a.mu.Unlock()
	if bien {
		e := a.vistos[clave]
		e.visto = true
		a.vistos[clave] = e
		return
	}
	delete(a.vistos, clave)
}
