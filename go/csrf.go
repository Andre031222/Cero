package cero

import (
	"crypto/subtle"
	"mime"
	"net/url"
	"slices"
	"strings"
)

const claveCsrf = "csrf"

func (s *Aplicacion) Csrf(exentas ...string) *Aplicacion {
	s.conCsrf = true
	for _, exenta := range exentas {
		partes := trozos(exenta)
		if len(partes) == 0 {
			s.malas = append(s.malas, "eximir la raíz del CSRF eximiría todos los caminos")
		}
		s.exentas = append(s.exentas, partes)
	}
	return s
}

func (p *Peticion) TokenCsrf() string {
	s := p.Sesion()
	token := s.Leer(claveCsrf)
	if token == "" {
		token = identificador()
		s.Poner(claveCsrf, token)
	}
	return token
}

func (s *Aplicacion) csrfAdmite(p *Peticion) bool {
	if slices.Contains([]string{"GET", "HEAD", "OPTIONS", "TRACE"}, p.Metodo) {
		return true
	}
	partes := trozos(p.Camino())
	for _, exenta := range s.exentas {
		if len(partes) >= len(exenta) && slices.Equal(partes[:len(exenta)], exenta) {
			return true
		}
	}
	sesion := p.sesionAbierta()
	if sesion == nil {
		return false
	}
	esperado, dado := sesion.Leer(claveCsrf), p.Cabecera("x-csrf-token")
	if dado == "" {
		dado = campoCsrf(p)
	}
	return esperado != "" && subtle.ConstantTimeCompare([]byte(esperado), []byte(dado)) == 1
}

func campoCsrf(p *Peticion) string {
	if tipo, _, _ := mime.ParseMediaType(p.Cabecera("content-type")); tipo != "application/x-www-form-urlencoded" {
		return ""
	}
	campos, err := url.ParseQuery(string(p.Cuerpo))
	if err != nil || len(campos["_csrf"]) != 1 {
		return ""
	}
	return campos["_csrf"][0]
}

func trozos(camino string) []string {
	return strings.FieldsFunc(camino, func(c rune) bool { return c == '/' })
}
