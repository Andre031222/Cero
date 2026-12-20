package cero

import (
	"fmt"
	"math"
	"math/rand/v2"
	"strconv"
	"strings"
	"testing"
	"time"
)

func cabeceraDe(r Respuesta, nombre string) string {
	for _, c := range r.Cabeceras {
		if strings.EqualFold(c[0], nombre) {
			return c[1]
		}
	}
	return ""
}

func appConLimite(cupo int, ventana time.Duration, atendidas *int) *Aplicacion {
	contar := func(p *Peticion) any {
		*atendidas++
		p.Sesion().Poner("visto", "1")
		return "ok"
	}
	return Servidor().
		Limite(cupo, ventana).
		Get("/", contar).
		Get("/otra/{x}", contar)
}

func pedirCliente(s *Aplicacion, metodo, destino, cliente string) Respuesta {
	return s.Responder(&Peticion{Metodo: metodo, Destino: destino, Version: "HTTP/1.1", Cliente: cliente})
}

func TestSEG_021_AnunciaElLimiteYLoQueQueda(t *testing.T) {
	atendidas := 0
	s := appConLimite(3, 30*time.Second, &atendidas)
	for _, queda := range []string{"2", "1", "0"} {
		r := pedirCliente(s, "GET", "/", "10.0.0.1")
		igual(t, r.Estado, 200, "estado")
		igual(t, cabeceraDe(r, "X-RateLimit-Limit"), "3", "límite")
		igual(t, cabeceraDe(r, "X-RateLimit-Remaining"), queda, "restante")
	}
	igual(t, atendidas, 3, "atendidas")
}

func TestSEG_020_AlAlcanzarElLimite429ConRetryAfter(t *testing.T) {
	atendidas := 0
	s := appConLimite(3, 30*time.Second, &atendidas)
	for range 3 {
		igual(t, pedirCliente(s, "GET", "/", "10.0.0.1").Estado, 200, "dentro del cupo")
	}
	r := pedirCliente(s, "GET", "/", "10.0.0.1")
	igual(t, r.Estado, 429, "estado")
	igual(t, atendidas, 3, "la acción no corre al pasarse")
	igual(t, cabeceraDe(r, "X-RateLimit-Remaining"), "0", "restante")
	igual(t, puesta(r), "", "sin Set-Cookie en 429")
	espera, err := strconv.Atoi(cabeceraDe(r, "Retry-After"))
	if err != nil || espera < 1 || espera > 30 {
		t.Fatalf("Retry-After inválido: %q", cabeceraDe(r, "Retry-After"))
	}
}

func TestSEG_022_CambiarDeRutaNoDaCupoNuevo(t *testing.T) {
	atendidas := 0
	s := appConLimite(3, 30*time.Second, &atendidas)
	for range 3 {
		igual(t, pedirCliente(s, "GET", "/", "10.0.0.1").Estado, 200, "cupo")
	}
	for _, caso := range [][2]string{
		{"GET", "/otra/1"},
		{"GET", "/otra/2"},
		{"GET", "/nada"},
		{"GET", "/OTRA"},
		{"GET", "//"},
		{"OPTIONS", "*"},
	} {
		r := pedirCliente(s, caso[0], caso[1], "10.0.0.1")
		igual(t, r.Estado, 429, caso[0]+" "+caso[1])
		igual(t, puesta(r), "", "sin Set-Cookie")
	}
	igual(t, pedirCliente(s, "GET", "/", "10.0.0.2").Estado, 200, "otro cliente")
}

func TestSEG_022_OtraConexionDelMismoClienteNoDaCupoNuevo(t *testing.T) {
	atendidas := 0
	dir := arrancar(t, appConLimite(3, 30*time.Second, &atendidas))
	esperados := []int{200, 200, 200, 429, 429}
	for i, esperado := range esperados {
		v := pedir(t, dir, fmt.Sprintf("GET /otra/%d HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n", i))
		igual(t, v.estado, esperado, fmt.Sprintf("petición %d", i))
	}
}

func TestSEG_022_LasClavesNoCrecenConLasRutas(t *testing.T) {
	atendidas := 0
	s := appConLimite(3, 30*time.Second, &atendidas)
	for i := range 200 {
		pedirCliente(s, "GET", fmt.Sprintf("/otra/%d", i), "10.0.0.1")
	}
	igual(t, s.limitador.claves(), 1, "claves")
}

func TestLosClientesVencidosSeBarren(t *testing.T) {
	reloj := time.Unix(1000, 0)
	l := nuevoLimitador(3, 10*time.Second, 1000)
	l.ahora = func() time.Time { return reloj }
	for i := range 100 {
		l.pedir(fmt.Sprintf("10.0.%d.1", i))
	}
	reloj = reloj.Add(11 * time.Second)
	l.pedir("10.9.9.9")
	igual(t, l.claves(), 1, "claves tras vencer")
}

func TestUnBloqueIPv6EsUnSoloCliente(t *testing.T) {
	atendidas := 0
	s := appConLimite(3, 30*time.Second, &atendidas)
	for i := range 3 {
		igual(t, pedirCliente(s, "GET", "/", fmt.Sprintf("2001:db8:1:2::%d", i+1)).Estado, 200, "mismo /64")
	}
	igual(t, pedirCliente(s, "GET", "/", "2001:db8:1:2:ffff:ffff:ffff:ffff").Estado, 429, "bloque agotado")
	igual(t, pedirCliente(s, "GET", "/", "2001:db8:1:3::1").Estado, 200, "otro /64")
}

func TestIPv4DentroDeIPv6EsLaMismaDireccion(t *testing.T) {
	atendidas := 0
	s := appConLimite(3, 30*time.Second, &atendidas)
	for range 3 {
		pedirCliente(s, "GET", "/", "10.0.0.1")
	}
	igual(t, pedirCliente(s, "GET", "/", "::ffff:10.0.0.1").Estado, 429, "ipv4 mapeada")
}

func TestLaTablaTieneTopeYEchaLaMasVieja(t *testing.T) {
	l := nuevoLimitador(1, 30*time.Second, 3)
	for i := range 10 {
		l.pedir(fmt.Sprintf("10.0.0.%d", i))
	}
	igual(t, l.claves(), 3, "tope")
	admitida, _ := l.pedir("10.0.0.9")
	igual(t, admitida, false, "la reciente sigue agotada")
	admitida, _ = l.pedir("10.0.0.0")
	igual(t, admitida, true, "la vieja salió y vuelve con cupo")
}

func TestPasadaLaVentanaVuelveElCupo(t *testing.T) {
	reloj := time.Unix(1000, 0)
	atendidas := 0
	s := appConLimite(1, 10*time.Second, &atendidas)
	s.limitador.ahora = func() time.Time { return reloj }
	igual(t, pedirCliente(s, "GET", "/", "10.0.0.1").Estado, 200, "primera")
	igual(t, pedirCliente(s, "GET", "/", "10.0.0.1").Estado, 429, "segunda")
	reloj = reloj.Add(11 * time.Second)
	igual(t, pedirCliente(s, "GET", "/", "10.0.0.1").Estado, 200, "tras la ventana")
}

func TestLimiteInvalidoNoArranca(t *testing.T) {
	for _, caso := range []struct {
		cupo    int
		ventana time.Duration
	}{
		{0, time.Second},
		{-1, time.Second},
		{1, 0},
		{1, -time.Second},
	} {
		s := Servidor().Limite(caso.cupo, caso.ventana)
		if err := s.validar(); err == nil {
			t.Fatalf("esperaba error para (%d, %v)", caso.cupo, caso.ventana)
		}
		igual(t, pedirCliente(s, "GET", "/", "10.0.0.1").Estado, 500, "Responder con mala config")
	}
}

func TestNoPisaCabecerasExistentes(t *testing.T) {
	original := Respuesta{Estado: 200, Cabeceras: [][2]string{{"x-ratelimit-remaining", "propia"}}}
	r := conCabeceras(original, [][2]string{{"X-RateLimit-Limit", "5"}, {"X-RateLimit-Remaining", "4"}})
	igual(t, len(original.Cabeceras), 1, "no muta la original")
	igual(t, cabeceraDe(r, "X-RateLimit-Remaining"), "propia", "conserva la existente")
	igual(t, cabeceraDe(r, "X-RateLimit-Limit"), "5", "añade la que falta")
}

func TestLimiteAlAzarContraUnModelo(t *testing.T) {
	const semilla = uint64(20261219)
	azar := rand.New(rand.NewPCG(semilla, 1))
	ventana := 10 * time.Second
	cupo := 3
	reloj := time.Unix(1000, 0)
	atendidas := 0
	s := appConLimite(cupo, ventana, &atendidas)
	s.limitador.ahora = func() time.Time { return reloj }

	clientes := []string{
		"10.0.0.1", "::ffff:10.0.0.1", "10.0.0.2",
		"2001:db8:1:2::1", "2001:db8:1:2::ffff", "2001:db8:1:3::1",
		"no-es-ip",
	}
	grupo := map[string]string{
		"10.0.0.1":           "a",
		"::ffff:10.0.0.1":    "a",
		"10.0.0.2":           "b",
		"2001:db8:1:2::1":    "c",
		"2001:db8:1:2::ffff": "c",
		"2001:db8:1:3::1":    "d",
		"no-es-ip":           "e",
	}
	type estado struct {
		usadas int
		desde  time.Time
	}
	modelo := map[string]estado{}
	caminos := []string{"/", "/otra/1", "/otra/2", "/nada", "//"}
	aceptadas := 0

	for paso := range 20_000 {
		if azar.IntN(4) == 0 {
			reloj = reloj.Add(time.Duration(azar.Int64N(int64(ventana / 2))))
			continue
		}
		cliente := clientes[azar.IntN(len(clientes))]
		camino := caminos[azar.IntN(len(caminos))]
		r := pedirCliente(s, "GET", camino, cliente)

		g := grupo[cliente]
		e, ok := modelo[g]
		if !ok || reloj.Sub(e.desde) > ventana {
			e = estado{usadas: 0, desde: reloj}
		}
		e.usadas++
		modelo[g] = e

		esperado := 200
		if camino == "/nada" {
			esperado = 404
		} else if camino == "//" {
			esperado = 400
		}
		if e.usadas > cupo {
			esperado = 429
		} else if esperado == 200 {
			aceptadas++
		}
		if r.Estado != esperado {
			t.Fatalf("semilla=%d paso=%d cliente=%s camino=%s: esperado %d, visto %d", semilla, paso, cliente, camino, esperado, r.Estado)
		}
		queda := strconv.Itoa(max(cupo-e.usadas, 0))
		if got := cabeceraDe(r, "X-RateLimit-Remaining"); got != queda {
			t.Fatalf("semilla=%d paso=%d: remaining esperado %s, visto %s", semilla, paso, queda, got)
		}
		if e.usadas > cupo {
			espera := strconv.Itoa(max(int(math.Ceil((ventana - reloj.Sub(e.desde)).Seconds())), 1))
			if got := cabeceraDe(r, "Retry-After"); got != espera {
				t.Fatalf("semilla=%d paso=%d: Retry-After esperado %s, visto %s", semilla, paso, espera, got)
			}
		}
	}
	igual(t, atendidas, aceptadas, "atendidas igual a 200")
}
