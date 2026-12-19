package cero

import (
	"log"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"testing/synctest"
	"time"
)

func TestPAG_026_LaMarcaEnCursoNoCaducaConLaAccionCorriendo(t *testing.T) {
	var veces atomic.Int64
	empezo, seguir := make(chan struct{}, 4), make(chan struct{})
	s := silencio(Servidor().Apagado(50*time.Millisecond).Idempotente().Post("/cobro", func(p *Peticion) any {
		veces.Add(1)
		empezo <- struct{}{}
		<-seguir
		return Estado(503, "falla tarde")
	}))
	var wg sync.WaitGroup
	wg.Go(func() { cobrar(s, "k", `{"m":1}`) })
	<-empezo
	time.Sleep(200 * time.Millisecond)
	listo := make(chan Respuesta, 1)
	go func() { listo <- cobrar(s, "k", `{"m":1}`) }()
	select {
	case r := <-listo:
		if r.Estado != 409 {
			t.Fatalf("el reintento con la acción corriendo dio %d", r.Estado)
		}
	case <-time.After(time.Second):
		close(seguir)
		t.Fatal("el reintento volvió a ejecutar la acción")
	}
	if r := cobrar(s, "k", `{"m":2}`); r.Estado != 422 {
		t.Fatalf("otra huella con la acción corriendo dio %d", r.Estado)
	}
	close(seguir)
	wg.Wait()
	if veces.Load() != 1 {
		t.Fatalf("la acción corrió %d veces", veces.Load())
	}
}

func TestPAG_026_QuienTerminaTardeNoTocaLaReservaDeOtro(t *testing.T) {
	var veces atomic.Int64
	seguir := make(chan struct{})
	s := silencio(Servidor().Apagado(50*time.Millisecond).Idempotente().Post("/cobro", func(p *Peticion) any {
		if veces.Add(1) == 1 {
			<-seguir
			return Estado(500, "falla tarde")
		}
		time.Sleep(300 * time.Millisecond)
		return "ok"
	}))
	var wg sync.WaitGroup
	wg.Go(func() { cobrar(s, "k", "{}") })
	time.Sleep(150 * time.Millisecond)
	wg.Go(func() { cobrar(s, "k", "{}") })
	time.Sleep(50 * time.Millisecond)
	close(seguir)
	time.Sleep(50 * time.Millisecond)
	cobrar(s, "k", "{}")
	wg.Wait()
	if n := veces.Load(); n > 2 {
		t.Fatalf("la acción corrió %d veces: un 5xx tardío borró la reserva de otro", n)
	}
}

func TestPAG_023_SoloAuthorizationCuentaYSeNormalizaElEsquema(t *testing.T) {
	var veces atomic.Int64
	s := conCobro(&veces)
	cobrar(s, "k", "{}", "Authorization", "Bearer abc", "Cookie", "sesion=1")
	for _, extra := range [][]string{
		{"Authorization", "Bearer abc", "Cookie", "sesion=1; _ga=2"},
		{"Authorization", "Bearer abc", "Cookie", "_ga=2;sesion=1"},
		{"Authorization", "bearer abc"},
		{"Authorization", "BEARER   abc"},
		{"Authorization", "Bearer\tabc"},
	} {
		if r := cobrar(s, "k", "{}", extra...); !replayed(r) {
			t.Fatalf("%v se tomó por otra identidad: %d", extra, r.Estado)
		}
	}
	if r := cobrar(s, "k", "{}", "Authorization", "Bearer abd"); replayed(r) || veces.Load() != 2 {
		t.Fatal("otro token tiene que ser otra operación")
	}
}

func TestPAG_032_LaRutaDeAvisosEsLaResueltaNoElCaminoQueCasa(t *testing.T) {
	var veces atomic.Int64
	s := silencio(Servidor().Idempotente().
		Aviso("/pagos/{proveedor}", secretoPrueba, func(*Peticion) any { return nil }).
		Post("/pagos/cobro", func(*Peticion) any { return veces.Add(1) }))
	if s.topeDe(peticion("POST", "/pagos/cobro", "", nil)) != s.maxCuerpo {
		t.Fatal("una ruta que no es de avisos tomó el tope de avisos")
	}
	if s.topeDe(peticion("POST", "/pagos/stripe", "", nil)) != topeAvisos {
		t.Fatal("la ruta de avisos perdió su tope")
	}
	cobro := func() Respuesta {
		return s.Responder(peticion("POST", "/pagos/cobro", "{}", map[string]string{"Idempotency-Key": "k"}))
	}
	cobro()
	if r := cobro(); !replayed(r) || veces.Load() != 1 {
		t.Fatal("un POST junto a un aviso dejó de ser idempotente")
	}
}

func TestPAG_031_UnEstadoQueNoExisteGastaLaClave(t *testing.T) {
	var veces atomic.Int64
	s := silencio(Servidor().Idempotente().Post("/cobro", func(*Peticion) any {
		veces.Add(1)
		return Respuesta{Estado: 600}
	}))
	if r := cobrar(s, "k", "{}"); r.Estado != 500 {
		t.Fatalf("estado 600: %d", r.Estado)
	}
	if r := cobrar(s, "k", "{}"); r.Estado != 409 || veces.Load() != 1 {
		t.Fatalf("el reintento dio %d y la acción corrió %d veces", r.Estado, veces.Load())
	}
	if !strings.Contains(string(cobrar(s, "k", "{}").Cuerpo), "no se pudo guardar") {
		t.Fatal("el 409 no dice por qué")
	}
}

func TestPAG_031_UnaCabeceraQueNoSePuedeMandarGastaLaClave(t *testing.T) {
	var veces atomic.Int64
	s := silencio(Servidor().Idempotente().Post("/cobro", func(*Peticion) any {
		veces.Add(1)
		return Estado(200, "ok").Con("X-Mala", "a\r\nb")
	}))
	if r := cobrar(s, "k", "{}"); r.Estado != 500 {
		t.Fatalf("cabecera con un salto de línea: %d", r.Estado)
	}
	if r := cobrar(s, "k", "{}"); r.Estado != 409 || veces.Load() != 1 {
		t.Fatalf("el reintento dio %d y la acción corrió %d veces", r.Estado, veces.Load())
	}
}

func TestPAG_032_OtroVerboEnElCaminoDelAvisoSigueSiendoIdempotente(t *testing.T) {
	var veces atomic.Int64
	s := silencio(Servidor().Idempotente().
		Aviso("/pagos", secretoPrueba, func(*Peticion) any { return nil }).
		Patch("/pagos", func(*Peticion) any { return veces.Add(1) }))
	if s.topeDe(peticion("PATCH", "/pagos", "", nil)) != s.maxCuerpo {
		t.Fatal("el PATCH tomó el tope de avisos")
	}
	for range 2 {
		s.Responder(peticion("PATCH", "/pagos", "{}", map[string]string{"Idempotency-Key": "k"}))
	}
	if veces.Load() != 1 {
		t.Fatalf("la acción corrió %d veces", veces.Load())
	}
}

func TestPAG_027_LosTopesPorOmision(t *testing.T) {
	if entradasIdempotente != 100_000 || octetosIdempotente != 256<<20 {
		t.Fatalf("topes %d y %d", entradasIdempotente, octetosIdempotente)
	}
}

func TestPAG_026_GuardarYLiberarSoloConLaFichaPropia(t *testing.T) {
	m := AlmacenEnMemoria().(*almacenMemoria)
	m.Reservar("k", Entrada{Ficha: "b", Huella: "h"})
	m.Liberar("k", "a")
	m.Guardar("k", Entrada{Ficha: "a", Fase: Guardada, Estado: 200, Vence: time.Now().Add(time.Hour)})
	if e := m.entradas["k"]; e.Ficha != "b" || e.Fase != EnCurso {
		t.Fatalf("una ficha ajena tocó la reserva: %+v", e)
	}
	m.Guardar("k", Entrada{Ficha: "b", Fase: Guardada, Estado: 201, Vence: time.Now().Add(time.Hour)})
	m.Liberar("k", "b")
	if e := m.entradas["k"]; e.Fase != Guardada || e.Estado != 201 {
		t.Fatalf("liberar borró una respuesta guardada: %+v", e)
	}
}

func TestPAG_009_UnAvisoDuplicadoEnCursoDa409YCorreUnaVez(t *testing.T) {
	var veces atomic.Int64
	seguir := make(chan struct{})
	s := silencio(Servidor().Aviso("/aviso", secretoPrueba, func(*Peticion) any {
		veces.Add(1)
		<-seguir
		return nil
	}))
	firma := firmar(secretoPrueba, time.Now().Unix(), "{}")
	var wg sync.WaitGroup
	estados := make(chan int, 8)
	for range 8 {
		wg.Go(func() { estados <- avisar(s, firma, "{}").Estado })
	}
	time.Sleep(100 * time.Millisecond)
	close(seguir)
	wg.Wait()
	close(estados)
	for e := range estados {
		if e != 204 && e != 409 {
			t.Fatalf("estado %d", e)
		}
	}
	if veces.Load() != 1 {
		t.Fatalf("el aviso corrió %d veces", veces.Load())
	}
}

type almacenRoto struct {
	Almacen
	reservar, guardar bool
}

func (a almacenRoto) Reservar(clave string, e Entrada) (Entrada, bool, error) {
	if a.reservar {
		return Entrada{}, false, ErrAlmacenLleno
	}
	return a.Almacen.Reservar(clave, e)
}

func (a almacenRoto) Guardar(clave string, e Entrada) error {
	if a.guardar {
		return ErrAlmacenLleno
	}
	return a.Almacen.Guardar(clave, e)
}

func TestPAG_027_UnAlmacenQueFallaAntesDa503YDespuesEntregaLaRespuesta(t *testing.T) {
	var veces atomic.Int64
	var registro strings.Builder
	accion := func(*Peticion) any { return veces.Add(1) }
	antes := silencio(Servidor().IdempotenteEn(almacenRoto{AlmacenEnMemoria(), true, false}).Post("/cobro", accion))
	if r := cobrar(antes, "k", "{}"); r.Estado != 503 || veces.Load() != 0 {
		t.Fatalf("antes de la acción: %d", r.Estado)
	}
	despues := Servidor().IdempotenteEn(almacenRoto{AlmacenEnMemoria(), false, true}).Post("/cobro", accion)
	despues.registro = log.New(&registro, "", 0)
	if r := cobrar(despues, "k", "{}"); r.Estado != 200 || veces.Load() != 1 || !strings.Contains(registro.String(), "no pudo guardar") {
		t.Fatalf("después de la acción: %d, log %q", r.Estado, registro.String())
	}
}

func TestPAG_027_LosOctetosCuentanCabecerasYLaReservaApartaUnMiB(t *testing.T) {
	m := AlmacenEnMemoria().(*almacenMemoria)
	m.Reservar("k", Entrada{Ficha: "a"})
	if m.octetos < topeGuardable {
		t.Fatalf("la reserva aparta %d octetos", m.octetos)
	}
	largo := strings.Repeat("v", 4096)
	m.Guardar("k", Entrada{Ficha: "a", Fase: Guardada, Cabeceras: [][2]string{{"X-Larga", largo}}, Vence: time.Now().Add(time.Hour)})
	if m.octetos < len(largo) || m.octetos >= topeGuardable {
		t.Fatalf("guardada pesa %d octetos", m.octetos)
	}
	m.octetos = octetosIdempotente - topeGuardable
	if _, _, err := m.Reservar("otra", Entrada{Ficha: "b"}); err != ErrAlmacenLleno {
		t.Fatal("sin sitio para 1 MiB tiene que estar lleno")
	}
}

type almacenConArriendo struct {
	Almacen
	mu          sync.Mutex
	vence       time.Time
	renovadas   int
	seLibero    bool
	fichaPropia string
}

func (a *almacenConArriendo) Reservar(clave string, e Entrada) (Entrada, bool, error) {
	a.mu.Lock()
	defer a.mu.Unlock()
	if a.fichaPropia != "" && time.Now().Before(a.vence) {
		return Entrada{Huella: e.Huella, Fase: EnCurso}, false, nil
	}
	a.fichaPropia, a.vence = e.Ficha, e.Vence
	return e, true, nil
}

func (a *almacenConArriendo) Renovar(_, ficha string, vence time.Time) error {
	a.mu.Lock()
	defer a.mu.Unlock()
	if ficha == a.fichaPropia {
		a.vence = vence
		a.renovadas++
	}
	return nil
}

func (a *almacenConArriendo) Liberar(_, ficha string) error {
	a.mu.Lock()
	defer a.mu.Unlock()
	a.seLibero = ficha == a.fichaPropia
	return nil
}

func TestPAG_026_ElArriendoSeRenuevaMientrasLaAccionCorre(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		var veces atomic.Int64
		a := &almacenConArriendo{}
		s := silencio(Servidor().IdempotenteEn(a).Post("/cobro", func(*Peticion) any {
			veces.Add(1)
			time.Sleep(10 * time.Minute)
			return Estado(500, "falla")
		}))
		var wg sync.WaitGroup
		wg.Go(func() { cobrar(s, "k", "{}") })
		for range 9 {
			time.Sleep(time.Minute)
			if r := cobrar(s, "k", "{}"); r.Estado != 409 {
				t.Errorf("el reintento dio %d", r.Estado)
			}
		}
		wg.Wait()
		synctest.Wait()
		renovadas := a.renovadas
		time.Sleep(5 * time.Minute)
		if veces.Load() != 1 || !a.seLibero || renovadas < 39 || a.renovadas != renovadas {
			t.Errorf("veces %d, liberada %v, renovada %d y después %d", veces.Load(), a.seLibero, renovadas, a.renovadas)
		}
	})
}
