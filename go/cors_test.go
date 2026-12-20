package cero

import (
	"strconv"
	"strings"
	"testing"
	"time"
)

func appCors(o OpcionesCors, llamadas *int) *Aplicacion {
	return Servidor().
		Cors(o).
		Get("/api", func(*Peticion) any {
			*llamadas++
			return "ok"
		}).
		Get("/variada", func(*Peticion) any {
			return Estado(200, "ok").Con("Vary", "Accept-Encoding")
		})
}

func pedirCors(s *Aplicacion, metodo, destino string, cab map[string]string) Respuesta {
	bajas := map[string]string{}
	for k, v := range cab {
		bajas[strings.ToLower(k)] = v
	}
	return s.Responder(&Peticion{Metodo: metodo, Destino: destino, Version: "HTTP/1.1", cabeceras: bajas, Cliente: "10.0.0.1"})
}

func deCors(r Respuesta) map[string]string {
	m := map[string]string{}
	for _, c := range r.Cabeceras {
		if n := strings.ToLower(c[0]); strings.HasPrefix(n, "access-control-") {
			m[n] = c[1]
		}
	}
	return m
}

func TestSEG_008_OrigenPermitidoRecibePermiso(t *testing.T) {
	llamadas := 0
	s := appCors(OpcionesCors{Origenes: []string{"https://app.pe"}}, &llamadas)
	r := pedirCors(s, "GET", "/api", map[string]string{"Origin": "https://app.pe"})
	igual(t, r.Estado, 200, "estado")
	igual(t, string(r.Cuerpo), "ok", "cuerpo")
	igual(t, cabeceraDe(r, "Access-Control-Allow-Origin"), "https://app.pe", "allow-origin")
}

func TestSEG_009_VaryOriginSeAnadeYSeSuma(t *testing.T) {
	llamadas := 0
	s := appCors(OpcionesCors{Origenes: []string{"https://app.pe"}}, &llamadas)
	for _, origen := range []string{"https://app.pe", "https://malo.pe"} {
		r := pedirCors(s, "GET", "/api", map[string]string{"Origin": origen})
		if !strings.Contains(cabeceraDe(r, "Vary"), "Origin") {
			t.Fatalf("%s sin Vary: Origin", origen)
		}
	}
	r := pedirCors(s, "GET", "/variada", map[string]string{"Origin": "https://app.pe"})
	cuenta := 0
	for _, c := range r.Cabeceras {
		if strings.EqualFold(c[0], "vary") {
			cuenta++
		}
	}
	igual(t, cuenta, 1, "un solo Vary")
	igual(t, cabeceraDe(r, "Vary"), "Accept-Encoding, Origin", "Vary combinado")
}

func TestSEG_010_OrigenAjenoSinPermisoPeroNoBloqueado(t *testing.T) {
	llamadas := 0
	s := appCors(OpcionesCors{Origenes: []string{"https://app.pe"}, Credenciales: true}, &llamadas)
	r := pedirCors(s, "GET", "/api", map[string]string{"Origin": "https://malo.pe"})
	igual(t, r.Estado, 200, "estado")
	igual(t, llamadas, 1, "la acción corre")
	igual(t, len(deCors(r)), 0, "sin cabeceras CORS")
}

func TestSEG_011_SinOriginNingunaCabeceraCors(t *testing.T) {
	llamadas := 0
	s := appCors(OpcionesCors{Origenes: []string{"https://app.pe"}, Credenciales: true}, &llamadas)
	r := pedirCors(s, "GET", "/api", nil)
	igual(t, r.Estado, 200, "estado")
	igual(t, len(deCors(r)), 0, "sin cabeceras CORS")
}

func TestSEG_012_PreflightAdmitido204YSoloLoAnunciado(t *testing.T) {
	llamadas := 0
	s := appCors(OpcionesCors{Origenes: []string{"https://app.pe"}}, &llamadas)
	r := pedirCors(s, "OPTIONS", "/api", map[string]string{
		"Origin":                        "https://app.pe",
		"Access-Control-Request-Method": "POST",
	})
	igual(t, r.Estado, 204, "estado")
	igual(t, llamadas, 0, "preflight no ejecuta la acción")
	igual(t, cabeceraDe(r, "Access-Control-Allow-Origin"), "https://app.pe", "allow-origin")
	if !strings.Contains(cabeceraDe(r, "Access-Control-Allow-Methods"), "POST") {
		t.Fatal("falta POST en allow-methods")
	}
	if !strings.Contains(cabeceraDe(r, "Access-Control-Allow-Headers"), "Content-Type") {
		t.Fatal("falta Content-Type en allow-headers")
	}
	maxAge, err := strconv.Atoi(cabeceraDe(r, "Access-Control-Max-Age"))
	if err != nil || maxAge <= 0 {
		t.Fatalf("Max-Age inválido: %q", cabeceraDe(r, "Access-Control-Max-Age"))
	}
	r = pedirCors(s, "OPTIONS", "/api", map[string]string{
		"Origin":                         "https://app.pe",
		"Access-Control-Request-Method":  "PUT",
		"Access-Control-Request-Headers": "content-type, X-CSRF-TOKEN",
	})
	igual(t, r.Estado, 204, "cabeceras sin distinguir mayúsculas")
	r = pedirCors(s, "OPTIONS", "/api", map[string]string{
		"Origin":                        "https://app.pe",
		"Access-Control-Request-Method": "PROPFIND",
	})
	igual(t, r.Estado, 403, "método no admitido")
	r = pedirCors(s, "OPTIONS", "/api", map[string]string{
		"Origin":                         "https://app.pe",
		"Access-Control-Request-Method":  "POST",
		"Access-Control-Request-Headers": "content-type, x-secreta",
	})
	igual(t, r.Estado, 403, "cabecera no admitida")
}

func TestSEG_013_PreflightAjeno403(t *testing.T) {
	llamadas := 0
	s := appCors(OpcionesCors{Origenes: []string{"https://app.pe"}}, &llamadas)
	r := pedirCors(s, "OPTIONS", "/api", map[string]string{
		"Origin":                        "https://malo.pe",
		"Access-Control-Request-Method": "POST",
	})
	igual(t, r.Estado, 403, "estado")
	igual(t, llamadas, 0, "no ejecuta")
	igual(t, len(deCors(r)), 0, "sin cabeceras CORS")
}

func TestSEG_014_ComodinYCredenciales(t *testing.T) {
	llamadas := 0
	s := appCors(OpcionesCors{Origenes: []string{"*"}}, &llamadas)
	r := pedirCors(s, "GET", "/api", map[string]string{"Origin": "https://cualquiera.pe"})
	igual(t, cabeceraDe(r, "Access-Control-Allow-Origin"), "*", "comodín")
	s = appCors(OpcionesCors{Origenes: []string{"https://app.pe"}, Credenciales: true}, &llamadas)
	r = pedirCors(s, "GET", "/api", map[string]string{"Origin": "https://app.pe"})
	igual(t, cabeceraDe(r, "Access-Control-Allow-Origin"), "https://app.pe", "origen concreto")
	igual(t, cabeceraDe(r, "Access-Control-Allow-Credentials"), "true", "credenciales")
	mal := Servidor().Cors(OpcionesCors{Origenes: []string{"*"}, Credenciales: true})
	if mal.validar() == nil {
		t.Fatal("comodín con credenciales no debe arrancar")
	}
}

func TestEl429LlevaCors(t *testing.T) {
	llamadas := 0
	s := appCors(OpcionesCors{Origenes: []string{"https://app.pe"}}, &llamadas).Limite(1, time.Minute)
	pedirCors(s, "GET", "/api", map[string]string{"Origin": "https://app.pe"})
	r := pedirCors(s, "GET", "/api", map[string]string{"Origin": "https://app.pe"})
	igual(t, r.Estado, 429, "429")
	igual(t, cabeceraDe(r, "Access-Control-Allow-Origin"), "https://app.pe", "CORS en 429")
}

func TestOptionsSinRequestMethodNoEsPreflight(t *testing.T) {
	llamadas := 0
	s := appCors(OpcionesCors{Origenes: []string{"https://app.pe"}}, &llamadas)
	igual(t, pedirCors(s, "OPTIONS", "/api", map[string]string{"Origin": "https://app.pe"}).Estado, 405, "405")
}
