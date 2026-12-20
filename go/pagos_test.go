package cero

import (
	"bufio"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"io"
	"log"
	"math"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"
)

const secretoPrueba = "un-secreto-de-prueba-largo"

func firmar(secreto string, t int64, cuerpo string) string {
	m := hmac.New(sha256.New, []byte(secreto))
	m.Write([]byte(strconv.FormatInt(t, 10) + "." + cuerpo))
	return "t=" + strconv.FormatInt(t, 10) + ",v1=" + hex.EncodeToString(m.Sum(nil))
}

func peticion(metodo, destino, cuerpo string, cabeceras map[string]string) *Peticion {
	c := map[string]string{"host": "x"}
	for k, v := range cabeceras {
		c[strings.ToLower(k)] = v
	}
	return &Peticion{Metodo: metodo, Destino: destino, Version: "HTTP/1.1", Cuerpo: []byte(cuerpo), cabeceras: c}
}

func silencio(s *Aplicacion) *Aplicacion {
	s.registro = log.New(io.Discard, "", 0)
	return s
}

func conAviso(veces *atomic.Int64) *Aplicacion {
	return silencio(Servidor().Idempotente().Aviso("/aviso", secretoPrueba, func(p *Peticion) any {
		if strings.Contains(string(p.Cuerpo), "falla") {
			return errors.New("falla")
		}
		veces.Add(1)
		return map[string]string{"ok": "1"}
	}))
}

func avisar(s *Aplicacion, firma, cuerpo string) Respuesta {
	return s.Responder(peticion("POST", "/aviso", cuerpo, map[string]string{"Firma": firma}))
}

func TestPAG_001_PAG_002_PAG_006_LaFirmaSobreElCuerpoCrudoYBastaUnV1(t *testing.T) {
	var veces atomic.Int64
	s := conAviso(&veces)
	ahora := time.Now().Unix()
	cuerpo := "{ \"b\":1,\t\"a\":\"\\u0041\" }"
	if r := avisar(s, firmar(secretoPrueba, ahora, cuerpo), cuerpo); r.Estado != 200 || veces.Load() != 1 {
		t.Fatalf("estado %d, veces %d", r.Estado, veces.Load())
	}
	buena := strings.TrimPrefix(firmar(secretoPrueba, ahora, "{}"), "t="+strconv.FormatInt(ahora, 10)+",")
	firma := "t=" + strconv.FormatInt(ahora, 10) + ",v1=00ff,v0=abcd," + buena
	if r := avisar(s, firma, "{}"); r.Estado != 200 {
		t.Fatalf("con un v1 bueno entre otros: %d", r.Estado)
	}
}

func TestPAG_004_FirmaAusenteIlegibleODobleDa400(t *testing.T) {
	var veces atomic.Int64
	s := conAviso(&veces)
	ahora := time.Now().Unix()
	buena := firmar(secretoPrueba, ahora, "{}")
	for _, firma := range []string{"basura", "v1=00", "t=" + strconv.FormatInt(ahora, 10), "t=1a,v1=00", "t=+1,v1=00", buena + ", " + buena} {
		if r := avisar(s, firma, "{}"); r.Estado != 400 {
			t.Fatalf("%q dio %d", firma, r.Estado)
		}
	}
	texto := "POST /aviso HTTP/1.1\r\nHost: x\r\nFirma: " + buena + "\r\nFirma: v1=00\r\nContent-Length: 2\r\n\r\n{}"
	l := &lectura{r: bufio.NewReader(strings.NewReader(texto)), tope: fijo(10)}
	if p, err := l.peticion(); err != nil || s.Responder(p).Estado != 400 {
		t.Fatalf("dos cabeceras Firma tienen que dar 400: %v", err)
	}
	if r := s.Responder(peticion("POST", "/aviso", "{}", nil)); r.Estado != 400 || veces.Load() != 0 {
		t.Fatalf("sin firma: %d", r.Estado)
	}
}

func TestPAG_005_PAG_007_PAG_016_FirmaMalaDa401IgualSinPistas(t *testing.T) {
	var veces atomic.Int64
	s := conAviso(&veces)
	ahora := time.Now().Unix()
	a := avisar(s, firmar("otro-secreto-de-prueba-largo", ahora, "{}"), "{}")
	b := avisar(s, firmar(secretoPrueba, ahora, "{}"), "{ }")
	c := avisar(s, firmar(secretoPrueba, ahora-600, "{}"), "{}")
	for _, r := range []Respuesta{a, b, c} {
		if r.Estado != 401 || string(r.Cuerpo) != string(a.Cuerpo) || strings.Contains(string(r.Cuerpo), secretoPrueba) {
			t.Fatalf("estado %d, cuerpo %s", r.Estado, r.Cuerpo)
		}
		if !strings.Contains(string(r.Cabeceras[0][1]), "Firma") {
			t.Fatal("falta WWW-Authenticate: Firma")
		}
	}
}

func TestPAG_008_ToleranciaHaciaAtrasYHaciaDelante(t *testing.T) {
	var veces atomic.Int64
	s := conAviso(&veces)
	ahora := time.Now().Unix()
	for desfase, estado := range map[int64]int{-600: 401, 600: 401, -240: 200, 240: 200} {
		cuerpo := `{"d":` + strconv.FormatInt(desfase, 10) + `}`
		if r := avisar(s, firmar(secretoPrueba, ahora+desfase, cuerpo), cuerpo); r.Estado != estado {
			t.Fatalf("desfase %d dio %d", desfase, r.Estado)
		}
	}
}

func TestPAG_009_PAG_010_PAG_013_RepeticionEnCursoYFallo(t *testing.T) {
	var veces atomic.Int64
	s := conAviso(&veces)
	ahora := time.Now().Unix()
	firma := firmar(secretoPrueba, ahora, "{}")
	avisar(s, firma, "{}")
	if r := avisar(s, firma, "{}"); r.Estado != 200 || veces.Load() != 1 {
		t.Fatalf("repetición: %d, veces %d", r.Estado, veces.Load())
	}
	falla := `{"falla":1}`
	for range 2 {
		if r := avisar(s, firmar(secretoPrueba, ahora, falla), falla); r.Estado != 500 {
			t.Fatalf("el fallo dio %d", r.Estado)
		}
	}
	m := AlmacenEnMemoria().(*almacenMemoria)
	m.Reservar("visto", Entrada{Ficha: "a"})
	m.Guardar("visto", Entrada{Ficha: "a", Fase: Guardada, Vence: time.Now().Add(-time.Second)})
	m.Reservar("en curso", Entrada{Ficha: "b", Vence: time.Now().Add(-time.Hour)})
	m.purgado = time.Time{}
	m.Reservar("otra", Entrada{Ficha: "c"})
	if _, hay := m.entradas["visto"]; hay {
		t.Fatal("la purga no olvidó lo vencido")
	}
	if _, hay := m.entradas["en curso"]; !hay {
		t.Fatal("la purga borró un aviso en curso")
	}
}

func TestPAG_003_PAG_011_TopePorPatronYPorTrozos(t *testing.T) {
	s := silencio(Servidor().Aviso("/avisos/{proveedor}", secretoPrueba, func(*Peticion) any { return nil }))
	p := peticion("POST", "/avisos/x", "", nil)
	if s.topeDe(p) != topeAvisos || s.topeDe(peticion("POST", "/otra", "", nil)) != s.maxCuerpo {
		t.Fatal("el tope de avisos no sigue al patrón")
	}
	texto := "POST /avisos/x HTTP/1.1\r\nHost: x\r\nContent-Length: 1048577\r\n\r\n"
	l := &lectura{r: bufio.NewReader(strings.NewReader(texto)), tope: s.topeDe}
	if _, err := l.peticion(); err == nil || err.(*rechazo).estado != 413 {
		t.Fatalf("esperaba 413: %v", err)
	}
	trozos := "POST /avisos/x HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n1\r\n{\r\n1\r\n}\r\n0\r\n\r\n"
	l = &lectura{r: bufio.NewReader(strings.NewReader(trozos)), tope: s.topeDe}
	if p, err := l.peticion(); err != nil || string(p.Cuerpo) != "{}" {
		t.Fatalf("por trozos: %v", err)
	}
}

func TestPAG_012_PAG_014_NoJSONDa400YSinSetCookie(t *testing.T) {
	var veces atomic.Int64
	s := conAviso(&veces)
	ahora := time.Now().Unix()
	if r := avisar(s, firmar(secretoPrueba, ahora, "hola"), "hola"); r.Estado != 400 || veces.Load() != 0 {
		t.Fatalf("no JSON: %d", r.Estado)
	}
	r := avisar(s, firmar(secretoPrueba, ahora, "[]"), "[]")
	for _, c := range r.Cabeceras {
		if strings.EqualFold(c[0], "set-cookie") {
			t.Fatal("un aviso no emite Set-Cookie")
		}
	}
}

func TestPAG_015_SecretoCortoOCabeceraMalaNoArranca(t *testing.T) {
	if Servidor().Aviso("/a", "corto", func(*Peticion) any { return nil }).validar() == nil {
		t.Fatal("arrancó con un secreto corto")
	}
	if Servidor().Aviso("/a", secretoPrueba, func(*Peticion) any { return nil }, CabeceraFirma("con espacio")).validar() == nil {
		t.Fatal("arrancó con una cabecera que no es token")
	}
	s := silencio(Servidor().Aviso("/aviso", secretoPrueba, func(*Peticion) any { return nil }, CabeceraFirma("Stripe-Signature")))
	ahora := time.Now().Unix()
	if r := s.Responder(peticion("POST", "/aviso", "{}", map[string]string{"Stripe-Signature": firmar(secretoPrueba, ahora, "{}")})); r.Estado != 204 {
		t.Fatalf("cabecera configurable: %d", r.Estado)
	}
}

type cobro struct {
	Falla           bool `json:"falla"`
	Irrepresentable bool `json:"irrepresentable"`
	Cuatro          bool `json:"cuatro"`
	Grande          bool `json:"grande"`
	Panico          bool `json:"panico"`
	Quinientos      bool `json:"quinientos"`
}

func conCobro(veces *atomic.Int64) *Aplicacion {
	return silencio(Servidor().Idempotente().Post("/cobro", func(p *Peticion) any {
		d := JSON[cobro](p)
		n := veces.Add(1)
		switch {
		case d.Falla:
			return errors.New("falla")
		case d.Panico:
			panic("falla")
		case d.Quinientos:
			return Estado(503, "después").Con("Retry-After", "9")
		case d.Irrepresentable:
			return math.NaN()
		case d.Cuatro:
			return Estado(403, "no").Con("Set-Cookie", "s=1")
		case d.Grande:
			return strings.Repeat("x", topeGuardable+1)
		}
		return Estado(201, map[string]int64{"cobro": n}).Con("Set-Cookie", "s=1")
	}).Get("/cuenta", func(*Peticion) any { return "ok" }))
}

func cobrar(s *Aplicacion, clave, cuerpo string, extra ...string) Respuesta {
	c := map[string]string{}
	if clave != "-" {
		c["Idempotency-Key"] = clave
	}
	for i := 0; i+1 < len(extra); i += 2 {
		c[extra[i]] = extra[i+1]
	}
	return s.Responder(peticion("POST", "/cobro", cuerpo, c))
}

func replayed(r Respuesta) bool {
	for _, c := range r.Cabeceras {
		if c[0] == "Idempotent-Replayed" && c[1] == "true" {
			return true
		}
	}
	return false
}

func TestPAG_017_PAG_018_PAG_019_ClaveIgnoradaAusenteYMalFormada(t *testing.T) {
	var veces atomic.Int64
	s := conCobro(&veces)
	if r := s.Responder(peticion("GET", "/cuenta", "", map[string]string{"Idempotency-Key": "ñ ñ"})); r.Estado != 200 {
		t.Fatalf("GET: %d", r.Estado)
	}
	cobrar(s, "-", "{}")
	cobrar(s, "-", "{}")
	if veces.Load() != 2 {
		t.Fatal("sin clave la acción corre cada vez")
	}
	for _, clave := range []string{"", strings.Repeat("a", 256), "a b", "ñ", "a/b", "a, b"} {
		if r := cobrar(s, clave, "{}"); r.Estado != 400 {
			t.Fatalf("%q dio %d", clave, r.Estado)
		}
	}
	cobrar(s, strings.Repeat("a", 255), "{}")
	if r := cobrar(s, `"`+strings.Repeat("a", 255)+`"`, "{}"); !replayed(r) || veces.Load() != 3 {
		t.Fatal("entre comillas es la misma clave")
	}
}

func TestPAG_020_PAG_021_PAG_033_RepeticionHuellaYSinSetCookie(t *testing.T) {
	var veces atomic.Int64
	s := conCobro(&veces)
	a := cobrar(s, "k1", `{"m":1}`)
	b := cobrar(s, "k1", `{"m":1}`)
	if replayed(a) || !replayed(b) || a.Estado != b.Estado || string(a.Cuerpo) != string(b.Cuerpo) || a.Tipo != b.Tipo || veces.Load() != 1 {
		t.Fatal("la repetición no es la primera respuesta")
	}
	for _, c := range b.Cabeceras {
		if strings.EqualFold(c[0], "set-cookie") {
			t.Fatal("Set-Cookie repetido")
		}
	}
	if r := cobrar(s, "k1", `{"m":2}`); r.Estado != 422 {
		t.Fatalf("otra huella: %d", r.Estado)
	}
	if r := cobrar(s, "k1", `{"m":1}`); !replayed(r) {
		t.Fatal("el 422 tocó lo guardado")
	}
	if resumen([]byte("a\nb"), []byte("c")) == resumen([]byte("a"), []byte("b\nc")) {
		t.Fatal("huella ambigua")
	}
}

func TestPAG_022_PAG_026_LaMismaClaveEnParaleloCorreUnaVez(t *testing.T) {
	var veces atomic.Int64
	empezo, seguir := make(chan struct{}), make(chan struct{})
	s := silencio(Servidor().Idempotente().Post("/cobro", func(*Peticion) any {
		veces.Add(1)
		close(empezo)
		<-seguir
		return "ok"
	}))
	var wg sync.WaitGroup
	wg.Go(func() { cobrar(s, "k", "{}") })
	<-empezo
	if r := cobrar(s, "k", "{}"); r.Estado != 409 {
		t.Fatalf("en curso: %d", r.Estado)
	}
	close(seguir)
	wg.Wait()
	if r := cobrar(s, "k", "{}"); !replayed(r) || veces.Load() != 1 {
		t.Fatal("la acción corrió más de una vez")
	}
}

func TestPAG_023_OtraIdentidadEsOtraOperacionYCookiesPartidas(t *testing.T) {
	var veces atomic.Int64
	s := conCobro(&veces)
	cobrar(s, "k", "{}", "Authorization", "Bearer a")
	cobrar(s, "k", "{}", "Authorization", "Bearer b")
	if veces.Load() != 2 {
		t.Fatalf("veces %d", veces.Load())
	}
	texto := "GET / HTTP/1.1\r\nHost: x\r\nCookie: a=1\r\nCookie: sesion=2\r\n\r\n"
	l := &lectura{r: bufio.NewReader(strings.NewReader(texto)), tope: fijo(10)}
	if p, _ := l.peticion(); p.Cabecera("cookie") != "a=1; sesion=2" {
		t.Fatalf("cookies unidas: %q", p.Cabecera("cookie"))
	}
}

func TestPAG_024_PAG_025_LoQueDiceLaAccionGastaLaClave(t *testing.T) {
	var veces atomic.Int64
	s := conCobro(&veces)
	for i, cuerpo := range []string{`{"falla":true}`, `{"panico":true}`, `{"quinientos":true}`, `{"irrepresentable":true}`} {
		clave := "f" + strconv.Itoa(i)
		a, b := cobrar(s, clave, cuerpo), cobrar(s, clave, cuerpo)
		if a.Estado < 500 || replayed(a) || !replayed(b) || b.Estado != a.Estado || string(a.Cuerpo) != string(b.Cuerpo) || veces.Load() != int64(i+1) {
			t.Fatalf("%s: %d, %d y la acción corrió %d veces", cuerpo, a.Estado, b.Estado, veces.Load())
		}
	}
	cobrar(s, "c", `{"cuatro":true}`)
	if r := cobrar(s, "c", `{"cuatro":true}`); r.Estado != 403 || !replayed(r) || veces.Load() != 5 {
		t.Fatal("el 403 de la acción no se guardó")
	}
	cobrar(s, "j", `{roto`)
	if r := cobrar(s, "j", `{roto`); r.Estado != 400 || !replayed(r) {
		t.Fatal("el 400 de un JSON roto no se guardó")
	}
	if r := cobrar(s, "ñ", "{}"); r.Estado != 400 {
		t.Fatal("clave mala")
	}
	m := s.almacen.(*almacenMemoria)
	for clave, g := range m.entradas {
		if g.Fase == Guardada && g.Vence.Sub(time.Now()) < retencionIdempotente-time.Minute {
			t.Fatalf("%s no dura 24 h", clave)
		}
	}
}

func TestPAG_027_AlmacenLlenoDa503AntesDeLaAccion(t *testing.T) {
	var veces atomic.Int64
	s := conCobro(&veces)
	m := s.almacen.(*almacenMemoria)
	m.octetos = octetosIdempotente
	if r := cobrar(s, "n", "{}"); r.Estado != 503 || veces.Load() != 0 || r.Cabeceras[0][0] != "Retry-After" {
		t.Fatalf("lleno: %d", r.Estado)
	}
}

func TestPAG_028_PAG_029_PAG_030_LaRespuestaGrandeGastaLaClaveYAvisaSinFiltrar(t *testing.T) {
	var veces atomic.Int64
	var registro strings.Builder
	s := conCobro(&veces)
	s.registro = log.New(&registro, "", 0)
	cobrar(s, "g", `{"grande":true}`)
	if r := cobrar(s, "g", `{"grande":true}`); r.Estado != 409 || veces.Load() != 1 {
		t.Fatalf("grande: %d", r.Estado)
	}
	if !strings.Contains(registro.String(), "no se guardó") || strings.Contains(registro.String(), "xxxx") || strings.Contains(registro.String(), `"g"`) {
		t.Fatal("el log no avisa o filtra")
	}
	if strings.Contains(registro.String(), secretoPrueba) {
		t.Fatal("secreto en el log")
	}
}

func TestPAG_032_UnAvisoNoPasaPorIdempotente(t *testing.T) {
	var veces atomic.Int64
	s := conAviso(&veces)
	ahora := time.Now().Unix()
	mala := s.Responder(peticion("POST", "/aviso", "{}", map[string]string{"Firma": "t=1,v1=00", "Idempotency-Key": "k"}))
	buena := s.Responder(peticion("POST", "/aviso", "{}", map[string]string{"Firma": firmar(secretoPrueba, ahora, "{}"), "Idempotency-Key": "k"}))
	if mala.Estado != 401 || buena.Estado != 200 || replayed(buena) {
		t.Fatalf("%d y %d", mala.Estado, buena.Estado)
	}
}
