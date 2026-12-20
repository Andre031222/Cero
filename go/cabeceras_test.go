package cero

import (
	"io"
	"log"
	"math/rand/v2"
	"strings"
	"testing"
	"time"
)

func appCabeceras() *Aplicacion {
	s := Servidor().
		Get("/", func(*Peticion) any { return "ok" }).
		Get("/falla", func(*Peticion) any { panic("boom") }).
		Get("/propia", func(*Peticion) any { return Estado(200, "ok").Con("X-Frame-Options", "SAMEORIGIN") }).
		Get("/mal", func(*Peticion) any { return Estado(200, "ok").Con("X-Vista", "a\nb") })
	s.registro = log.New(io.Discard, "", 0)
	return s
}

func pedirSegura(s *Aplicacion, metodo, destino string, segura bool) Respuesta {
	return s.Responder(&Peticion{Metodo: metodo, Destino: destino, Version: "HTTP/1.1", Segura: segura})
}

func TestSEG_001_NosniffEnTodaRespuesta(t *testing.T) {
	s := appCabeceras()
	for _, caso := range []struct {
		metodo  string
		destino string
		estado  int
	}{
		{"GET", "/", 200},
		{"GET", "/nada", 404},
		{"PUT", "/", 405},
		{"GET", "/falla", 500},
	} {
		r := pedirSegura(s, caso.metodo, caso.destino, false)
		igual(t, r.Estado, caso.estado, caso.metodo+" "+caso.destino)
		igual(t, cabeceraDe(r, "X-Content-Type-Options"), "nosniff", "nosniff")
	}
	s.Limite(1, time.Minute)
	pedirCliente(s, "GET", "/", "10.0.0.1")
	r := pedirCliente(s, "GET", "/", "10.0.0.1")
	igual(t, r.Estado, 429, "429")
	igual(t, cabeceraDe(r, "X-Content-Type-Options"), "nosniff", "nosniff en 429")
}

func TestSEG_001_NosniffEnRechazoDelParser(t *testing.T) {
	dir := arrancar(t, appCabeceras())
	v := pedir(t, dir, "GET / HTTP/1.1\r\nConnection: close\r\n\r\n")
	igual(t, v.estado, 400, "400 sin Host")
	igual(t, v.cabeceras["x-content-type-options"], "nosniff", "nosniff en 400")
	igual(t, v.cabeceras["x-frame-options"], "DENY", "X-Frame-Options en 400")
}

func TestSEG_002_ImpideElEnmarcado(t *testing.T) {
	r := pedirSegura(appCabeceras(), "GET", "/", false)
	igual(t, cabeceraDe(r, "X-Frame-Options"), "DENY", "X-Frame-Options")
}

func TestSEG_003_DeclaraPoliticaDeReferente(t *testing.T) {
	r := pedirSegura(appCabeceras(), "GET", "/", false)
	igual(t, cabeceraDe(r, "Referrer-Policy"), "strict-origin-when-cross-origin", "Referrer-Policy")
}

func TestSEG_004_DeniegaCamaraMicrofonoYUbicacion(t *testing.T) {
	politica := cabeceraDe(pedirSegura(appCabeceras(), "GET", "/", false), "Permissions-Policy")
	for _, permiso := range []string{"camera=()", "microphone=()", "geolocation=()"} {
		if !strings.Contains(politica, permiso) {
			t.Fatalf("falta %s en Permissions-Policy: %q", permiso, politica)
		}
	}
}

func TestSEG_005_SinTLSNoHayHSTS(t *testing.T) {
	s := appCabeceras()
	igual(t, cabeceraDe(pedirSegura(s, "GET", "/", false), "Strict-Transport-Security"), "", "sin TLS")
	if hsts := cabeceraDe(pedirSegura(s, "GET", "/", true), "Strict-Transport-Security"); !strings.Contains(hsts, "max-age=") {
		t.Fatalf("con TLS esperaba HSTS, vi %q", hsts)
	}
	dir := arrancar(t, s)
	v := pedir(t, dir, "GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
	igual(t, v.estado, 200, "estado")
	igual(t, v.cabeceras["strict-transport-security"], "", "sin TLS por socket")
}

func TestSEG_006_SinCSPDeclaradaNoSeInventa(t *testing.T) {
	s := appCabeceras()
	for _, segura := range []bool{false, true} {
		igual(t, cabeceraDe(pedirSegura(s, "GET", "/", segura), "Content-Security-Policy"), "", "sin CSP")
	}
}

func TestSEG_007_AflojarEnmarcadoYDeclararCSPSinTocarElResto(t *testing.T) {
	base := pedirSegura(appCabeceras(), "GET", "/", false)
	c := CabecerasPorDefecto()
	c.Enmarcado = "SAMEORIGIN"
	c.CSP = "default-src 'self'"
	medida := appCabeceras().Cabeceras(c)
	r := pedirSegura(medida, "GET", "/", false)
	igual(t, cabeceraDe(r, "X-Frame-Options"), "SAMEORIGIN", "enmarcado")
	igual(t, cabeceraDe(r, "Content-Security-Policy"), "default-src 'self'", "CSP")
	for _, nombre := range []string{"X-Content-Type-Options", "Referrer-Policy", "Permissions-Policy"} {
		igual(t, cabeceraDe(r, nombre), cabeceraDe(base, nombre), nombre)
	}
}

func TestLaCabeceraPropiaGanaSinDuplicarse(t *testing.T) {
	r := pedirSegura(appCabeceras(), "GET", "/propia", false)
	cuenta := 0
	for _, par := range r.Cabeceras {
		if strings.EqualFold(par[0], "x-frame-options") {
			cuenta++
		}
	}
	igual(t, cuenta, 1, "una sola X-Frame-Options")
	igual(t, cabeceraDe(r, "X-Frame-Options"), "SAMEORIGIN", "gana la propia")
}

func TestCadaServidorTieneSusCabeceras(t *testing.T) {
	a, b := appCabeceras(), appCabeceras()
	c := CabecerasPorDefecto()
	c.Enmarcado = "SAMEORIGIN"
	a.Cabeceras(c)
	igual(t, cabeceraDe(pedirSegura(b, "GET", "/", false), "X-Frame-Options"), "DENY", "b intacto")
}

func TestCabecerasAlAzar(t *testing.T) {
	const semilla = uint64(20261219)
	azar := rand.New(rand.NewPCG(semilla, 2))
	s := appCabeceras()
	caminos := []string{"/", "/nada", "/propia", "/falla", "/mal"}
	metodos := []string{"GET", "POST", "PUT", "DELETE"}
	for paso := range 2000 {
		metodo := metodos[azar.IntN(len(metodos))]
		camino := caminos[azar.IntN(len(caminos))]
		segura := azar.IntN(2) == 1
		r := pedirSegura(s, metodo, camino, segura)
		if cabeceraDe(r, "X-Content-Type-Options") != "nosniff" {
			t.Fatalf("semilla=%d paso=%d %s %s: sin nosniff", semilla, paso, metodo, camino)
		}
		if cabeceraDe(r, "Referrer-Policy") != "strict-origin-when-cross-origin" {
			t.Fatalf("semilla=%d paso=%d %s %s: sin Referrer-Policy", semilla, paso, metodo, camino)
		}
		if hsts := cabeceraDe(r, "Strict-Transport-Security"); (hsts != "") != segura {
			t.Fatalf("semilla=%d paso=%d segura=%v: HSTS=%q", semilla, paso, segura, hsts)
		}
		if cabeceraDe(r, "Content-Security-Policy") != "" {
			t.Fatalf("semilla=%d paso=%d: CSP inesperada", semilla, paso)
		}
	}
}
