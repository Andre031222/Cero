package cero

import (
	"fmt"
	"maps"
	"math/rand"
	"regexp"
	"strings"
	"sync"
	"testing"
	"time"
)

type navegador struct {
	t       *testing.T
	s       *Aplicacion
	galleta string
	token   string
}

func (n *navegador) pedir(metodo, destino string) Respuesta {
	n.t.Helper()
	p := &Peticion{Metodo: metodo, Destino: destino, Version: "HTTP/1.1", cabeceras: map[string]string{}}
	if n.galleta != "" {
		p.cabeceras["cookie"] = "otra=1; " + cookieDeSesion + "=" + n.galleta
	}
	if n.token != "" {
		p.cabeceras["x-csrf-token"] = n.token
	}
	r := n.s.Responder(p)
	if nueva := puesta(r); nueva != "" {
		n.galleta = idDeCookie(nueva)
	}
	return r
}

func puesta(r Respuesta) string {
	for _, c := range r.Cabeceras {
		if c[0] == "Set-Cookie" {
			return c[1]
		}
	}
	return ""
}

func conSesiones() *Aplicacion {
	return Servidor().
		Get("/leer/{k}", func(p *Peticion) any { return p.Sesion().Leer(p.Variable("k")) }).
		Post("/poner/{k}/{v}", func(p *Peticion) any {
			p.Sesion().Poner(p.Variable("k"), p.Variable("v"))
			return "ok"
		}).
		Post("/quitar/{k}", func(p *Peticion) any {
			p.Sesion().Quitar(p.Variable("k"))
			return "ok"
		}).
		Post("/rotar", func(p *Peticion) any {
			p.Sesion().Rotar()
			return "ok"
		}).
		Post("/salir", func(p *Peticion) any {
			p.Sesion().Invalidar()
			return "ok"
		}).
		Post("/falla/{v}", func(p *Peticion) any {
			s := p.Sesion()
			s.Poner("a", p.Variable("v"))
			s.Rotar()
			panic("después de escribir")
		})
}

func igual[T comparable](t *testing.T, visto, esperado T, que string) {
	t.Helper()
	if visto != esperado {
		t.Fatalf("%s: esperado %v, visto %v", que, esperado, visto)
	}
}

func TestSES_001_SinCookieNoSeRecuperaNada(t *testing.T) {
	s := conSesiones()
	ana := &navegador{t: t, s: s}
	ana.pedir("POST", "/poner/a/1")
	for _, galleta := range []string{"", "inventada", strings.Repeat("a", 64), strings.Repeat("A", 64)} {
		otro := &navegador{t: t, s: s, galleta: galleta}
		igual(t, string(otro.pedir("GET", "/leer/a").Cuerpo), "", "cookie "+galleta)
	}
}

func TestSES_002_003_IdentificadorLargoAleatorioYDistinto(t *testing.T) {
	vistos := map[string]bool{}
	for range 10_000 {
		id := identificador()
		if !regexp.MustCompile(`^[0-9a-f]{64}$`).MatchString(id) || vistos[id] {
			t.Fatalf("SES-002, SES-003: identificador %q corto o repetido", id)
		}
		vistos[id] = true
	}
}

func TestSES_004_006_InvalidadaNoSeLeeNiSeEscribeNiSeRota(t *testing.T) {
	usos := map[string]func(*Sesion){
		"leer":  func(s *Sesion) { s.Leer("a") },
		"poner": func(s *Sesion) { s.Poner("a", "2") },
		"rotar": func(s *Sesion) { s.Rotar() },
	}
	for nombre, usar := range usos {
		s := conSesiones().Post("/mal", func(p *Peticion) any {
			p.Sesion().Invalidar()
			usar(p.Sesion())
			return "no debería"
		})
		ana := &navegador{t: t, s: s}
		ana.pedir("POST", "/poner/a/1")
		igual(t, ana.pedir("POST", "/mal").Estado, 500, "SES-004, SES-006: "+nombre+" tras invalidar")
		igual(t, string(ana.pedir("GET", "/leer/a").Cuerpo), "", "y la sesión ya no existe")
	}
}

func TestSES_004_OtraVistaNoResucitaLaInvalidada(t *testing.T) {
	var ana *navegador
	s := conSesiones().Post("/lenta", func(p *Peticion) any {
		p.Sesion().Poner("a", "2")
		ana.s.Responder(&Peticion{Metodo: "POST", Destino: "/salir", cabeceras: map[string]string{"cookie": cookieDeSesion + "=" + ana.galleta}})
		return "ok"
	})
	ana = &navegador{t: t, s: s}
	ana.pedir("POST", "/poner/a/1")
	ana.pedir("POST", "/lenta")
	igual(t, string(ana.pedir("GET", "/leer/a").Cuerpo), "", "la que terminó tarde no la resucita")
}

func TestSES_005_RotarCambiaElIdYConservaLosDatos(t *testing.T) {
	ana := &navegador{t: t, s: conSesiones()}
	ana.pedir("POST", "/poner/a/1")
	vieja := ana.galleta
	if r := ana.pedir("POST", "/rotar"); puesta(r) == "" || ana.galleta == vieja {
		t.Fatal("rotar no reemitió la cookie")
	}
	r := ana.pedir("GET", "/leer/a")
	igual(t, string(r.Cuerpo)+puesta(r), "1", "los datos siguen y la cookie sale una vez")
	ladron := &navegador{t: t, s: ana.s, galleta: vieja}
	igual(t, string(ladron.pedir("GET", "/leer/a").Cuerpo), "", "el identificador viejo ya no vale")
}

func TestSES_007_PeticionesALaVezNoSePisan(t *testing.T) {
	s := conSesiones()
	ana := &navegador{t: t, s: s}
	ana.pedir("POST", "/poner/a/1")
	var grupo sync.WaitGroup
	for i := range 200 {
		grupo.Go(func() {
			(&navegador{t: t, s: s, galleta: ana.galleta}).pedir("POST", fmt.Sprintf("/poner/k%d/%d", i, i))
		})
	}
	grupo.Wait()
	for i := range 200 {
		igual(t, string(ana.pedir("GET", fmt.Sprintf("/leer/k%d", i)).Cuerpo), fmt.Sprint(i), "escritura perdida")
	}
}

func TestSES_008_009_LaCookieSaleUnaVezYConSusBanderas(t *testing.T) {
	ana := &navegador{t: t, s: conSesiones()}
	igual(t, puesta(ana.pedir("GET", "/leer/a")), "", "leer no abre sesión")
	cookie := puesta(ana.pedir("POST", "/poner/a/1"))
	igual(t, cookie, cookieDeSesion+"="+ana.galleta+"; Path=/; HttpOnly; SameSite=Lax", "SES-009")
	igual(t, puesta(ana.pedir("POST", "/poner/a/2")), "", "SES-008: no se reemite")
	segura := &Peticion{Metodo: "POST", Destino: "/poner/a/1", Segura: true, cabeceras: map[string]string{}}
	if !strings.HasSuffix(puesta(ana.s.Responder(segura)), "; Secure") {
		t.Fatal("SES-009: falta Secure en una conexión segura")
	}
}

func TestSES_010_LaCookieViajaPorElSocketYVuelve(t *testing.T) {
	direccion := arrancar(t, conSesiones())
	v := pedir(t, direccion, "POST /poner/a/1 HTTP/1.1\r\nHost: x\r\nContent-Length: 0\r\n\r\n")
	id := idDeCookie(v.cabeceras["set-cookie"])
	v = pedir(t, direccion, "GET /leer/a HTTP/1.1\r\nHost: x\r\nCookie: "+cookieDeSesion+"="+id+"\r\n\r\n")
	igual(t, v.cuerpo, "1", "SES-010")
}

func TestSES_012_UnAlmacenCompartidoValeEnDosInstancias(t *testing.T) {
	almacen := SesionesEnMemoria(time.Minute, 10)
	ana := &navegador{t: t, s: conSesiones().SesionesEn(almacen)}
	ana.pedir("POST", "/poner/a/1")
	ana.s = conSesiones().SesionesEn(almacen)
	igual(t, string(ana.pedir("GET", "/leer/a").Cuerpo), "1", "SES-012")
}

func TestElAlmacenOlvidaLoInactivoYTieneTope(t *testing.T) {
	a := SesionesEnMemoria(40*time.Millisecond, 2).(*sesionesEnMemoria)
	for _, id := range []string{"1", "2", "3"} {
		a.Crear(id, map[string]string{"a": id})
		if id == "2" {
			a.Abrir("1")
		}
	}
	_, uno, _ := a.Abrir("1")
	_, dos, _ := a.Abrir("2")
	igual(t, uno && !dos && len(a.filas) == 2, true, "al llenarse sale la que lleva más sin usarse")
	time.Sleep(60 * time.Millisecond)
	a.Crear("4", nil)
	igual(t, len(a.filas), 1, "lo inactivo se suelta")
}

func TestSES_AlAzarContraUnModelo(t *testing.T) {
	azar := rand.New(rand.NewSource(7))
	s := conSesiones()
	const personas = 5
	var ellas [personas]*navegador
	var modelo [personas]map[string]string
	var viejas []string
	for i := range ellas {
		ellas[i], modelo[i] = &navegador{t: t, s: s}, map[string]string{}
	}
	for paso := range 50_000 {
		i := azar.Intn(personas)
		clave, valor := string(rune('a'+azar.Intn(4))), fmt.Sprint(paso)
		antes := ellas[i].galleta
		switch azar.Intn(8) {
		case 0, 1:
			ellas[i].pedir("POST", "/poner/"+clave+"/"+valor)
			modelo[i][clave] = valor
		case 2:
			ellas[i].pedir("POST", "/quitar/"+clave)
			delete(modelo[i], clave)
		case 3:
			ellas[i].pedir("POST", "/rotar")
		case 4:
			igual(t, ellas[i].pedir("POST", "/falla/"+valor).Estado, 500, "la acción falla")
			igual(t, ellas[i].galleta, antes, "un 5xx no cambia la cookie")
		case 5:
			if azar.Intn(10) == 0 {
				ellas[i].pedir("POST", "/salir")
				clear(modelo[i])
				viejas = append(viejas, antes)
			}
		case 6:
			if len(viejas) > 0 {
				ladron := &navegador{t: t, s: s, galleta: viejas[azar.Intn(len(viejas))]}
				igual(t, string(ladron.pedir("GET", "/leer/"+clave).Cuerpo), "", "una cookie vieja no recupera nada")
			}
		}
		if antes != ellas[i].galleta && antes != "" {
			viejas = append(viejas, antes)
		}
		visto := map[string]string{}
		for _, k := range []string{"a", "b", "c", "d"} {
			if v := string(ellas[i].pedir("GET", "/leer/"+k).Cuerpo); v != "" {
				visto[k] = v
			}
		}
		if !maps.Equal(visto, modelo[i]) {
			t.Fatalf("paso %d, persona %d: esperado %v, visto %v", paso, i, modelo[i], visto)
		}
	}
}

func conGuardia(veces *int) *Aplicacion {
	escribir := func(*Peticion) any { *veces++; return "hecho" }
	return Servidor().Csrf("/api/publico/").
		Get("/token", func(p *Peticion) any { return p.TokenCsrf() }).
		Post("/escribir", escribir).Put("/escribir", escribir).Patch("/escribir", escribir).Delete("/escribir", escribir).
		Post("/api/publico", escribir).Post("/api/publico/{x}", escribir).Post("/api/publicoSECRETO", escribir).
		Post("/rotar", func(p *Peticion) any { p.Sesion().Rotar(); return "ok" })
}

func TestSEG_015_016_018_SoloEscribeQuienTraeSuToken(t *testing.T) {
	veces := 0
	s := conGuardia(&veces)
	ana, eva := &navegador{t: t, s: s}, &navegador{t: t, s: s}
	igual(t, ana.pedir("GET", "/token").Estado, 200, "SEG-015")
	deAna := string(ana.pedir("GET", "/token").Cuerpo)
	deEva := string(eva.pedir("GET", "/token").Cuerpo)
	for _, metodo := range []string{"POST", "PUT", "PATCH", "DELETE"} {
		for _, malo := range []string{"", "x", deEva, deAna[:63], deAna + "0", strings.ToUpper(deAna)} {
			ana.token = malo
			igual(t, ana.pedir(metodo, "/escribir").Estado, 403, "SEG-016 "+metodo+" con "+malo)
		}
		igual(t, veces, 0, "SEG-016: la acción no corre")
		ana.token = deAna
		igual(t, ana.pedir(metodo, "/escribir").Estado, 200, "SEG-018 "+metodo)
		veces = 0
	}
	igual(t, (&navegador{t: t, s: s, token: deAna}).pedir("POST", "/escribir").Estado, 403, "SEG-018: el token sin su sesión no vale")
	igual(t, ana.pedir("POST", "/no-hay").Estado, 404, "el CSRF no tapa el 404")
	ana.pedir("POST", "/rotar")
	igual(t, ana.pedir("POST", "/escribir").Estado, 403, "rotar descarta el token viejo")
}

func TestSEG_017_ElTokenAbreLaSesionQueLoAta(t *testing.T) {
	veces := 0
	ana := &navegador{t: t, s: conGuardia(&veces)}
	r := ana.pedir("GET", "/token")
	if puesta(r) == "" || len(r.Cuerpo) < 40 {
		t.Fatalf("SEG-017: token %q sin sesión", r.Cuerpo)
	}
	igual(t, string(ana.pedir("GET", "/token").Cuerpo), string(r.Cuerpo), "SEG-017: el token dura lo que la sesión")
}

func TestSEG_018_ElTokenPuedeVenirEnElFormulario(t *testing.T) {
	veces := 0
	ana := &navegador{t: t, s: conGuardia(&veces)}
	token := string(ana.pedir("GET", "/token").Cuerpo)
	for cuerpo, estado := range map[string]int{"a=1&_csrf=" + token: 200, "_csrf=x": 403, "_csrf=" + token + "&_csrf=" + token: 403} {
		p := &Peticion{Metodo: "POST", Destino: "/escribir", Cuerpo: []byte(cuerpo), cabeceras: map[string]string{
			"cookie": cookieDeSesion + "=" + ana.galleta, "content-type": "application/x-www-form-urlencoded; charset=utf-8"}}
		igual(t, ana.s.Responder(p).Estado, estado, cuerpo)
	}
}

func TestSEG_019_LaExencionCasaPorSegmentoCompleto(t *testing.T) {
	veces := 0
	ana := &navegador{t: t, s: conGuardia(&veces)}
	igual(t, ana.pedir("POST", "/api/publico").Estado, 200, "la exenta")
	igual(t, ana.pedir("POST", "/api/publico/x").Estado, 200, "lo que cuelga de ella")
	igual(t, ana.pedir("POST", "/api/publicoSECRETO").Estado, 403, "SEG-019: por prefijo pelado no")
	if Servidor().Csrf("/").validar() == nil {
		t.Fatal("eximir la raíz tiene que impedir el arranque")
	}
}

func TestElMedioEnvuelveTodaPeticionYSuPanicoEsUn500(t *testing.T) {
	s := Servidor().Get("/a", func(*Peticion) any { return "a" }).
		Usar(func(p *Peticion, siguiente func() Respuesta) Respuesta {
			if p.Camino() == "/panico" {
				panic("medio")
			}
			return siguiente().Con("X-Medio", "1")
		})
	n := &navegador{t: t, s: s}
	for camino, estado := range map[string]int{"/a": 200, "/b": 404, "/panico": 500} {
		r := n.pedir("GET", camino)
		igual(t, r.Estado, estado, camino)
		igual(t, cabeceraDe(r, "X-Medio") == "1", estado != 500, camino+": el medio también ve el 404")
	}
}
