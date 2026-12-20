package cero

import (
	"bufio"
	"bytes"
	"errors"
	"io"
	"log"
	"net"
	"os"
	"os/exec"
	"runtime"
	"strconv"
	"strings"
	"syscall"
	"testing"
	"time"
)

func arrancar(t *testing.T, s *Aplicacion) string {
	t.Helper()
	s.registro = log.New(io.Discard, "", 0)
	oyente, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { oyente.Close() })
	go s.Servir(oyente)
	return oyente.Addr().String()
}

func conectar(t *testing.T, direccion string) net.Conn {
	t.Helper()
	c, err := net.DialTimeout("tcp", direccion, 5*time.Second)
	if err != nil {
		t.Fatal(err)
	}
	c.SetDeadline(time.Now().Add(10 * time.Second))
	t.Cleanup(func() { c.Close() })
	return c
}

type visto struct {
	estado    int
	cabeceras map[string]string
	cuerpo    string
}

func respuesta(t *testing.T, r *bufio.Reader, conCuerpo bool) visto {
	t.Helper()
	linea, err := r.ReadString('\n')
	if err != nil {
		t.Fatalf("sin línea de estado: %v", err)
	}
	estado, _ := strconv.Atoi(strings.Fields(linea)[1])
	v := visto{estado: estado, cabeceras: map[string]string{}}
	for {
		l, err := r.ReadString('\n')
		if err != nil {
			t.Fatal(err)
		}
		if l == "\r\n" {
			break
		}
		nombre, valor, _ := strings.Cut(strings.TrimRight(l, "\r\n"), ": ")
		v.cabeceras[strings.ToLower(nombre)] = valor
	}
	if largo, err := strconv.Atoi(v.cabeceras["content-length"]); err == nil && conCuerpo {
		cuerpo := make([]byte, largo)
		if _, err := io.ReadFull(r, cuerpo); err != nil {
			t.Fatal(err)
		}
		v.cuerpo = string(cuerpo)
	}
	return v
}

func pedir(t *testing.T, direccion, crudo string) visto {
	t.Helper()
	c := conectar(t, direccion)
	io.WriteString(c, crudo)
	return respuesta(t, bufio.NewReader(c), !strings.HasPrefix(crudo, "HEAD "))
}

func demo() *Aplicacion {
	return Servidor().
		Get("/", func(*Peticion) any { return map[string]string{"hola": "mundo"} }).
		Get("/saludo/{nombre}", func(p *Peticion) any { return "hola, " + p.Variable("nombre") }).
		Post("/eco", func(p *Peticion) any { return JSON[any](p) }).
		Delete("/vacio", func(*Peticion) any { return nil }).
		Get("/octetos", func(*Peticion) any { return []byte{0, 1} }).
		Get("/falla/{n}", func(*Peticion) any { return errors.New("SECRETO-7f3") }).
		Get("/panico", func(*Peticion) any { panic("SECRETO-9a1") }).
		Get("/prohibido", func(*Peticion) any { return Falla(403, "no puedes") }).
		Get("/creado", func(*Peticion) any { return Estado(201, []int{1}) }).
		Get("/inyecta", func(*Peticion) any { return Estado(200, "x").Con("X-A", "a\r\nSet-Cookie: b") }).
		Get("/grande", func(*Peticion) any { return strings.Repeat("x", 8<<20) }).
		Get("/encuadre/{n}", func(p *Peticion) any {
			cabeceras := map[string][2]string{
				"1": {"Content-Length", "100"},
				"2": {"Transfer-Encoding", "chunked"},
				"3": {"connection", "keep-alive"},
				"4": {"X-A", "a\x01b"},
				"5": {"X-A", "a\x7fb"},
			}
			c := cabeceras[p.Variable("n")]
			return Estado(200, "hola").Con(c[0], c[1])
		}).
		Get("/estado/{n}", func(p *Peticion) any {
			n, _ := strconv.Atoi(p.Variable("n"))
			return Estado(n, "")
		})
}

func TestLoQueDevuelveLaAccionDecideLaRespuesta(t *testing.T) {
	direccion := arrancar(t, demo())
	casos := []struct {
		crudo, tipo, cuerpo string
		estado              int
	}{
		{"GET / HTTP/1.1\r\nHost: x\r\n\r\n", tipoJSON, `{"hola":"mundo"}`, 200},
		{"GET /saludo/ana HTTP/1.1\r\nHost: x\r\n\r\n", tipoTexto, "hola, ana", 200},
		{"DELETE /vacio HTTP/1.1\r\nHost: x\r\n\r\n", "", "", 204},
		{"GET /octetos HTTP/1.1\r\nHost: x\r\n\r\n", tipoOctetos, "\x00\x01", 200},
		{"GET /creado HTTP/1.1\r\nHost: x\r\n\r\n", tipoJSON, "[1]", 201},
	}
	for _, c := range casos {
		if v := pedir(t, direccion, c.crudo); v.estado != c.estado || v.cabeceras["content-type"] != c.tipo || v.cuerpo != c.cuerpo {
			t.Errorf("%q: visto %+v", c.crudo, v)
		}
	}
}

func TestRUT_012_RutaInexistenteDa404(t *testing.T) {
	if v := pedir(t, arrancar(t, demo()), "GET /nada HTTP/1.1\r\nHost: x\r\n\r\n"); v.estado != 404 {
		t.Fatalf("visto %d", v.estado)
	}
}

func TestRUT_013_VerboNoAdmitidoDa405ConAllow(t *testing.T) {
	v := pedir(t, arrancar(t, demo()), "DELETE /saludo/ana HTTP/1.1\r\nHost: x\r\n\r\n")
	if v.estado != 405 || v.cabeceras["allow"] != "GET, HEAD" {
		t.Fatalf("visto %d, Allow %q", v.estado, v.cabeceras["allow"])
	}
}

func TestRUT_011_HeadSinCuerpoConElLargoDeGet(t *testing.T) {
	direccion := arrancar(t, demo())
	c := conectar(t, direccion)
	io.WriteString(c, "HEAD /saludo/ana HTTP/1.1\r\nHost: x\r\n\r\nGET /saludo/eva HTTP/1.1\r\nHost: x\r\n\r\n")
	r := bufio.NewReader(c)
	cabeza := respuesta(t, r, false)
	if cabeza.estado != 200 || cabeza.cabeceras["content-length"] != "9" {
		t.Fatalf("HEAD: %+v", cabeza)
	}
	if siguiente := respuesta(t, r, true); siguiente.cuerpo != "hola, eva" {
		t.Fatalf("tras HEAD llegó %+v: el HEAD llevaba cuerpo", siguiente)
	}
}

func TestRUT_002_LaVariableLlegaALaAccion(t *testing.T) {
	if v := pedir(t, arrancar(t, demo()), "GET /saludo/ana/ HTTP/1.1\r\nHost: x\r\n\r\n"); v.cuerpo != "hola, ana" {
		t.Fatalf("visto %+v", v)
	}
}

func TestRUT_024_UnFalloDa500SinFiltrarElMensaje(t *testing.T) {
	direccion := arrancar(t, demo())
	for _, camino := range []string{"/falla/1", "/panico"} {
		v := pedir(t, direccion, "GET "+camino+" HTTP/1.1\r\nHost: x\r\n\r\n")
		if v.estado != 500 || strings.Contains(v.cuerpo, "SECRETO") {
			t.Fatalf("%s: visto %d %q", camino, v.estado, v.cuerpo)
		}
	}
	if v := pedir(t, direccion, "GET / HTTP/1.1\r\nHost: x\r\n\r\n"); v.estado != 200 {
		t.Fatalf("tras un pánico el servidor no atiende: %d", v.estado)
	}
}

func TestRUT_025_El500NombraLaRuta(t *testing.T) {
	v := pedir(t, arrancar(t, demo()), "GET /falla/7 HTTP/1.1\r\nHost: x\r\n\r\n")
	if v.cuerpo != `{"error":"error interno","ruta":"/falla/{n}"}` {
		t.Fatalf("visto %q", v.cuerpo)
	}
}

func TestRUT_026_UnFalloConEstadoLoConserva(t *testing.T) {
	v := pedir(t, arrancar(t, demo()), "GET /prohibido HTTP/1.1\r\nHost: x\r\n\r\n")
	if v.estado != 403 || v.cuerpo != "no puedes" {
		t.Fatalf("visto %d %q", v.estado, v.cuerpo)
	}
}

func TestEcoJSONYCuerpoQueNoEsJSON(t *testing.T) {
	direccion := arrancar(t, demo())
	if v := pedir(t, direccion, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 11\r\n\r\n{\"a\":[1,2]}"); v.estado != 200 || v.cuerpo != `{"a":[1,2]}` {
		t.Fatalf("visto %+v", v)
	}
	for _, cuerpo := range []string{`"hola"`, `"a\nb"`, "null", "3", " [1, 2.50] "} {
		crudo := "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: " + strconv.Itoa(len(cuerpo)) + "\r\n\r\n" + cuerpo
		v := pedir(t, direccion, crudo)
		if v.estado != 200 || v.cabeceras["content-type"] != tipoJSON || (v.cuerpo != strings.TrimSpace(cuerpo) && v.cuerpo != "[1,2.50]") {
			t.Errorf("%q: visto %+v", cuerpo, v)
		}
	}
	if v := pedir(t, direccion, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 2\r\n\r\nno"); v.estado != 400 {
		t.Fatalf("visto %d", v.estado)
	}
}

func TestUnComodinYUnaVariableEnElMismoSitioConviven(t *testing.T) {
	s := Servidor().
		Get("/a/{x}", func(p *Peticion) any { return "x=" + p.Variable("x") }).
		Get("/a/*", func(*Peticion) any { return "comodín" })
	if r := s.Responder(&Peticion{Metodo: "GET", Destino: "/a/b"}); string(r.Cuerpo) != "x=b" {
		t.Fatalf("visto %d %q", r.Estado, r.Cuerpo)
	}
	if r := s.Responder(&Peticion{Metodo: "GET", Destino: "/a/b/c"}); string(r.Cuerpo) != "comodín" {
		t.Fatalf("visto %d %q", r.Estado, r.Cuerpo)
	}
}

func TestConContentTypeCambiaElTipo(t *testing.T) {
	r := Estado(200, "<p>").Con("content-type", "text/html")
	cabeza, _ := r.cabeza(false)
	if r.Tipo != "text/html" || strings.Count(strings.ToLower(string(cabeza)), "content-type") != 1 {
		t.Fatalf("visto %q", cabeza)
	}
}

func TestEstadoConPunteroYConError(t *testing.T) {
	r := Estado(201, "hecho")
	if v := comoRespuesta(&r); v.Estado != 201 || string(v.Cuerpo) != "hecho" {
		t.Fatalf("visto %+v", v)
	}
	if v := Estado(400, errors.New("falta el nombre")); v.Estado != 400 || v.Tipo != tipoTexto || string(v.Cuerpo) != "falta el nombre" {
		t.Fatalf("visto %+v", v)
	}
}

func TestHTTP_031_PUERTOSoloAdmiteDigitosDe1A65535(t *testing.T) {
	for _, malo := range []string{"", "abc", "0", "-1", "+8080", " 8080", "8080 ", "80 80", "8_080", "0x50", "65536", "99999999999999999999", "٨٠٨٠"} {
		t.Setenv("PUERTO", malo)
		if puerto, err := puertoPedido(); err == nil || !strings.Contains(err.Error(), "PUERTO") {
			t.Errorf("%q: visto %d, %v", malo, puerto, err)
		}
	}
	for bueno, esperado := range map[string]int{"1": 1, "9000": 9000, "65535": 65535} {
		t.Setenv("PUERTO", bueno)
		if puerto, err := puertoPedido(); err != nil || puerto != esperado {
			t.Errorf("%q: visto %d, %v", bueno, puerto, err)
		}
	}
}

func TestHTTP_031_SinPUERTOEs8080EnLaPropiaMaquina(t *testing.T) {
	t.Setenv("PUERTO", "")
	os.Unsetenv("PUERTO")
	if puerto, err := puertoPedido(); err != nil || puerto != 8080 {
		t.Fatalf("visto %d, %v", puerto, err)
	}
	if direccion := Servidor().direccion; direccion != "127.0.0.1" {
		t.Fatalf("escucha en %s", direccion)
	}
}

func TestHTTP_029_HTTP10ConTransferEncodingCierraTrasResponder(t *testing.T) {
	c := conectar(t, arrancar(t, demo()))
	io.WriteString(c, "POST /eco HTTP/1.0\r\nConnection: keep-alive\r\nTransfer-Encoding: chunked\r\n\r\n2\r\n[]\r\n0\r\n\r\n")
	r := bufio.NewReader(c)
	if v := respuesta(t, r, true); v.estado != 200 || v.cabeceras["connection"] != "close" {
		t.Fatalf("visto %+v", v)
	}
	if _, err := r.ReadByte(); err != io.EOF {
		t.Fatal("la conexión sigue abierta")
	}
}

func TestSinCupoElQueYaMandoElCuerpoLeeEl503(t *testing.T) {
	direccion := arrancar(t, demo().Conexiones(1))
	ocupada := conectar(t, direccion)
	io.WriteString(ocupada, "GET / HTTP/1.1\r\nHost: x\r\n\r\n")
	respuesta(t, bufio.NewReader(ocupada), true)
	c := conectar(t, direccion)
	io.WriteString(c, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 32768\r\n\r\n")
	time.Sleep(100 * time.Millisecond)
	io.WriteString(c, strings.Repeat("a", 32768))
	time.Sleep(50 * time.Millisecond)
	if v := respuesta(t, bufio.NewReader(c), true); v.estado != 503 {
		t.Fatalf("visto %+v", v)
	}
}

func TestUnaCabeceraConSaltoDeLineaNoSale(t *testing.T) {
	v := pedir(t, arrancar(t, demo()), "GET /inyecta HTTP/1.1\r\nHost: x\r\n\r\n")
	if v.estado != 500 || v.cabeceras["set-cookie"] != "" {
		t.Fatalf("visto %+v", v)
	}
}

func TestExpect100Continue(t *testing.T) {
	c := conectar(t, arrancar(t, demo()))
	io.WriteString(c, "POST /eco HTTP/1.1\r\nHost: x\r\nExpect: 100-continue\r\nContent-Length: 2\r\n\r\n")
	r := bufio.NewReader(c)
	if v := respuesta(t, r, false); v.estado != 100 {
		t.Fatalf("visto %d", v.estado)
	}
	io.WriteString(c, "[]")
	if v := respuesta(t, r, true); v.estado != 200 || v.cuerpo != "[]" {
		t.Fatalf("visto %+v", v)
	}
}

func TestUnClienteQueCortaAMediaRespuestaNoTumbaElServidor(t *testing.T) {
	direccion := arrancar(t, demo())
	c := conectar(t, direccion)
	io.WriteString(c, "GET /grande HTTP/1.1\r\nHost: x\r\n\r\n")
	io.ReadFull(c, make([]byte, 1024))
	c.Close()
	if v := pedir(t, direccion, "GET / HTTP/1.1\r\nHost: x\r\n\r\n"); v.cuerpo != `{"hola":"mundo"}` {
		t.Fatalf("visto %+v", v)
	}
}

func TestConnectionCloseYHTTP10Cierran(t *testing.T) {
	direccion := arrancar(t, demo())
	for _, crudo := range []string{"GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n", "GET / HTTP/1.0\r\n\r\n"} {
		c := conectar(t, direccion)
		io.WriteString(c, crudo)
		r := bufio.NewReader(c)
		if v := respuesta(t, r, true); v.cabeceras["connection"] != "close" {
			t.Fatalf("%q: visto %+v", crudo, v)
		}
		if _, err := r.ReadByte(); err != io.EOF {
			t.Fatalf("%q: la conexión sigue abierta", crudo)
		}
	}
}

func TestHTTP_028_CloseEntreLosTokensDeConnectionCierra(t *testing.T) {
	direccion := arrancar(t, demo())
	for _, cabeceras := range []string{
		"Connection: close",
		"Connection: CLOSE",
		"Connection: keep-alive, close",
		"Connection: Close ,\tkeep-alive",
		"connection: upgrade,,close,x",
		"Connection: keep-alive\r\nConnection: close",
		"Connection: close\r\nX-A: b\r\nCONNECTION: keep-alive",
	} {
		c := conectar(t, direccion)
		io.WriteString(c, "GET / HTTP/1.1\r\nHost: x\r\n"+cabeceras+"\r\n\r\n")
		r := bufio.NewReader(c)
		if v := respuesta(t, r, true); v.estado != 200 || v.cabeceras["connection"] != "close" {
			t.Fatalf("%q: visto %+v", cabeceras, v)
		}
		if _, err := r.ReadByte(); err != io.EOF {
			t.Fatalf("%q: la conexión sigue abierta", cabeceras)
		}
	}
	c := conectar(t, direccion)
	io.WriteString(c, strings.Repeat("GET / HTTP/1.1\r\nHost: x\r\nConnection: closed, not-close\r\n\r\n", 2))
	r := bufio.NewReader(c)
	respuesta(t, r, true)
	respuesta(t, r, true)
}

func TestHTTP_024_LaConexionOciosaSeCierra(t *testing.T) {
	plazo := 200 * time.Millisecond
	c := conectar(t, arrancar(t, demo().ConPlazos(Plazos{SinAvance: plazo, Escritura: plazo, Inactividad: 2 * plazo, Cuerpo: 4 * plazo})))
	io.WriteString(c, "GET / HTTP/1.1\r\nHost: x\r\n\r\n")
	r := bufio.NewReader(c)
	respuesta(t, r, true)
	empezo := time.Now()
	if _, err := r.ReadByte(); err != io.EOF {
		t.Fatalf("esperado cierre, visto %v", err)
	}
	if tardo := time.Since(empezo); tardo < 3*plazo/2 {
		t.Fatalf("cerró a los %v, antes de la inactividad", tardo)
	}
}

func TestUnaCabezaQueNoTerminaRecibe408(t *testing.T) {
	plazo := 200 * time.Millisecond
	c := conectar(t, arrancar(t, demo().ConPlazos(Plazos{SinAvance: plazo, Escritura: plazo, Inactividad: 2 * plazo, Cuerpo: 4 * plazo})))
	io.WriteString(c, "GET / HTTP/1.1\r\nHost:")
	if v := respuesta(t, bufio.NewReader(c), true); v.estado != 408 {
		t.Fatalf("visto %d", v.estado)
	}
}

func TestHTTP_030_QuienLeeDespacioNoSostieneLaRespuesta(t *testing.T) {
	plazo := 400 * time.Millisecond
	s := demo().ConPlazos(Plazos{SinAvance: plazo, Escritura: plazo, Inactividad: 20 * plazo, Cuerpo: plazo})
	c := conectar(t, arrancar(t, s))
	c.(*net.TCPConn).SetReadBuffer(64 << 10)
	io.WriteString(c, "GET /grande HTTP/1.1\r\nHost: x\r\n\r\n")
	recibidos := 0
	trozo := make([]byte, 32<<10)
	for empezo := time.Now(); time.Since(empezo) < 5*plazo; time.Sleep(plazo / 10) {
		n, err := c.Read(trozo)
		recibidos += n
		if err != nil {
			break
		}
	}
	resto, _ := io.Copy(io.Discard, c)
	if recibidos += int(resto); recibidos >= 8<<20 {
		t.Fatalf("la respuesta salió entera, %d KiB, a quien lee 32 KiB cada %v", recibidos>>10, plazo/10)
	}
}

func TestHTTP_030_QuienCumpleElRitmoRecibeTodoAunqueTardeVariosPlazos(t *testing.T) {
	plazo := 500 * time.Millisecond
	s := demo().ConPlazos(Plazos{SinAvance: plazo, Escritura: plazo, Inactividad: 20 * plazo, Cuerpo: plazo})
	c := conectar(t, arrancar(t, s))
	c.(*net.TCPConn).SetReadBuffer(64 << 10)
	io.WriteString(c, "GET /grande HTTP/1.1\r\nHost: x\r\n\r\n")
	recibidos := 0
	trozo := make([]byte, 256<<10)
	empezo := time.Now()
	for recibidos < 8<<20 {
		n, err := io.ReadFull(c, trozo)
		recibidos += n
		if err != nil {
			break
		}
		time.Sleep(plazo / 10)
	}
	if tardo := time.Since(empezo); recibidos < 8<<20 || tardo < 2*plazo {
		t.Fatalf("recibidos %d KiB en %v", recibidos>>10, tardo)
	}
}

func parable(t *testing.T, s *Aplicacion) (string, net.Listener, chan error) {
	t.Helper()
	s.registro = log.New(io.Discard, "", 0)
	oyente, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	fin := make(chan error, 1)
	go func() { fin <- s.Servir(oyente) }()
	t.Cleanup(func() { oyente.Close() })
	return oyente.Addr().String(), oyente, fin
}

func acaba(t *testing.T, fin chan error, limite time.Duration) {
	t.Helper()
	select {
	case err := <-fin:
		if err != nil {
			t.Fatal(err)
		}
	case <-time.After(limite):
		t.Fatalf("no terminó en %v", limite)
	}
}

func TestHTTP_032_AlPararTerminaLoQueTieneYCierraLasOciosas(t *testing.T) {
	entro := make(chan struct{})
	s := demo().Get("/lenta", func(*Peticion) any {
		close(entro)
		time.Sleep(400 * time.Millisecond)
		return "hecho"
	})
	direccion, oyente, fin := parable(t, s)
	ociosa, media, lenta := conectar(t, direccion), conectar(t, direccion), conectar(t, direccion)
	io.WriteString(ociosa, "GET / HTTP/1.1\r\nHost: x\r\n\r\n")
	rociosa := bufio.NewReader(ociosa)
	respuesta(t, rociosa, true)
	io.WriteString(media, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 4\r\n\r\n[1")
	io.WriteString(lenta, "GET /lenta HTTP/1.1\r\nHost: x\r\n\r\nGET / HTTP/1.1\r\nHost: x\r\n\r\n")
	<-entro
	time.Sleep(50 * time.Millisecond)
	oyente.Close()
	empezo := time.Now()
	if _, err := rociosa.ReadByte(); err != io.EOF || time.Since(empezo) > 300*time.Millisecond {
		t.Fatalf("la ociosa: %v a los %v", err, time.Since(empezo))
	}
	if _, err := net.Dial("tcp", direccion); err == nil {
		t.Fatal("sigue aceptando")
	}
	io.WriteString(media, "1]")
	if v := respuesta(t, bufio.NewReader(media), true); v.estado != 200 || v.cuerpo != "[11]" || v.cabeceras["connection"] != "close" {
		t.Fatalf("la que estaba a medias: %+v", v)
	}
	rlenta := bufio.NewReader(lenta)
	if v := respuesta(t, rlenta, true); v.cuerpo != "hecho" {
		t.Fatalf("la que se atendía: %+v", v)
	}
	if v := respuesta(t, rlenta, true); v.estado != 200 || v.cabeceras["connection"] != "close" {
		t.Fatalf("la que ya había llegado detrás: %+v", v)
	}
	acaba(t, fin, 2*time.Second)
}

func TestHTTP_032_ElMargenDeApagadoAcotaLaEspera(t *testing.T) {
	if margen := Servidor().apagado; margen != 10*time.Second {
		t.Fatalf("por defecto %v", margen)
	}
	entro, soltar := make(chan struct{}), make(chan struct{})
	defer close(soltar)
	direccion, oyente, fin := parable(t, demo().Apagado(200*time.Millisecond).Get("/eterna", func(*Peticion) any {
		close(entro)
		<-soltar
		return nil
	}))
	io.WriteString(conectar(t, direccion), "GET /eterna HTTP/1.1\r\nHost: x\r\n\r\n")
	<-entro
	empezo := time.Now()
	oyente.Close()
	acaba(t, fin, 2*time.Second)
	if tardo := time.Since(empezo); tardo < 200*time.Millisecond {
		t.Fatalf("no esperó el margen: %v", tardo)
	}
}

func TestHTTP_032_SIGTERMSaleConCodigo0(t *testing.T) {
	if os.Getenv("CERO_HIJO") != "" {
		demo().Escuchar()
		return
	}
	if runtime.GOOS == "windows" {
		t.Skip("Windows no manda SIGTERM a otro proceso")
	}
	oyente, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	direccion := oyente.Addr().String()
	oyente.Close()
	_, puerto, _ := net.SplitHostPort(direccion)
	hijo := exec.Command(os.Args[0], "-test.run=^TestHTTP_032_SIGTERMSaleConCodigo0$")
	hijo.Env = append(os.Environ(), "CERO_HIJO=1", "PUERTO="+puerto)
	if err := hijo.Start(); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { hijo.Process.Kill() })
	var c net.Conn
	for limite := time.Now().Add(10 * time.Second); ; time.Sleep(20 * time.Millisecond) {
		if c, err = net.Dial("tcp", direccion); err == nil {
			break
		}
		if time.Now().After(limite) {
			t.Fatal("el hijo no arrancó")
		}
	}
	defer c.Close()
	c.SetDeadline(time.Now().Add(10 * time.Second))
	io.WriteString(c, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 4\r\n\r\n[1")
	time.Sleep(100 * time.Millisecond)
	hijo.Process.Signal(syscall.SIGTERM)
	time.Sleep(200 * time.Millisecond)
	io.WriteString(c, "1]")
	if v := respuesta(t, bufio.NewReader(c), true); v.estado != 200 || v.cuerpo != "[11]" {
		t.Fatalf("visto %+v", v)
	}
	if err := hijo.Wait(); err != nil {
		t.Fatalf("sale con %v", err)
	}
}

func TestHTTP_025_PlazosYTopesInvalidosNoArrancan(t *testing.T) {
	malos := []*Aplicacion{
		Servidor().ConPlazos(Plazos{SinAvance: 0, Escritura: time.Second, Inactividad: time.Second, Cuerpo: time.Second}),
		Servidor().ConPlazos(Plazos{SinAvance: time.Second, Escritura: -time.Second, Inactividad: time.Second, Cuerpo: time.Second}),
		Servidor().ConPlazos(Plazos{SinAvance: time.Second, Escritura: time.Second, Cuerpo: time.Second}),
		Servidor().ConPlazos(Plazos{SinAvance: time.Second, Escritura: time.Second, Inactividad: time.Second}),
		Servidor().CuerpoMaximo(0),
		Servidor().Conexiones(0),
		Servidor().Apagado(0),
	}
	for i, s := range malos {
		oyente, err := net.Listen("tcp", "127.0.0.1:0")
		if err != nil {
			t.Fatal(err)
		}
		if s.Servir(oyente) == nil {
			t.Fatalf("%d: arrancó", i)
		}
		if _, err := net.Dial("tcp", oyente.Addr().String()); err == nil {
			t.Fatalf("%d: sigue escuchando", i)
		}
	}
}

func TestHTTP_026_UnCuerpoDeclaradoDeMasRecibe413SinEsperarlo(t *testing.T) {
	c := conectar(t, arrancar(t, demo()))
	io.WriteString(c, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 11534336\r\n\r\n")
	c.SetReadDeadline(time.Now().Add(2 * time.Second))
	if v := respuesta(t, bufio.NewReader(c), true); v.estado != 413 {
		t.Fatalf("visto %d", v.estado)
	}
}

func TestUnPatronMalEscritoNoArranca(t *testing.T) {
	s := Servidor().Get("/saludo/{nombre", accion("x"))
	if err := s.escuchar(0); err == nil || !strings.Contains(err.Error(), "/saludo/{nombre") {
		t.Fatalf("visto %v", err)
	}
	if r := s.Responder(&Peticion{Metodo: "GET", Destino: "/"}); r.Estado != 500 {
		t.Fatalf("visto %d", r.Estado)
	}
}

func TestUnPuertoOcupadoDaError(t *testing.T) {
	oyente, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer oyente.Close()
	puerto := oyente.Addr().(*net.TCPAddr).Port
	if err := demo().escuchar(puerto); err == nil {
		t.Fatal("arrancó en un puerto ocupado")
	}
}

func TestResponderSinSocket(t *testing.T) {
	r := demo().Responder(&Peticion{Metodo: "GET", Destino: "/saludo/sin-red"})
	if r.Estado != 200 || !bytes.Equal(r.Cuerpo, []byte("hola, sin-red")) {
		t.Fatalf("visto %+v", r)
	}
}

func asignado() uint64 {
	var m runtime.MemStats
	runtime.GC()
	runtime.ReadMemStats(&m)
	return m.TotalAlloc
}

func TestHTTP_027_LaMemoriaCreceConLoQueLlegaNoConLoQueSeDeclara(t *testing.T) {
	direccion := arrancar(t, demo())
	for _, cabeza := range []string{
		"POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 10485760\r\n\r\n{",
		"POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\na00000\r\n{",
	} {
		antes := asignado()
		for range 4 {
			c := conectar(t, direccion)
			io.WriteString(c, cabeza)
		}
		time.Sleep(300 * time.Millisecond)
		if crecio := asignado() - antes; crecio > 2<<20 {
			t.Fatalf("%q: cuatro conexiones con un octeto de cuerpo asignaron %d KiB", cabeza[:30], crecio>>10)
		}
	}
}

func TestHTTP_027_LosTrozosDeUnOctetoNoOcupanMasQueSusDatos(t *testing.T) {
	const octetos = 256 << 10
	cuerpo := strings.Repeat("1\r\na\r\n", octetos) + "0\r\n\r\n"
	antes := asignado()
	l := &lectura{r: bufio.NewReaderSize(strings.NewReader(cuerpo), 2*maxLinea)}
	leido, err := l.porTrozos(octetos)
	if err != nil || len(leido) != octetos {
		t.Fatalf("visto %d octetos, %v", len(leido), err)
	}
	if crecio := asignado() - antes; crecio > 8*octetos {
		t.Fatalf("%d KiB en trozos de un octeto asignaron %d KiB", octetos>>10, crecio>>10)
	}
}

func TestUnCuerpoQueGoteaSeCortaAlPlazoDelCuerpo(t *testing.T) {
	plazo := 200 * time.Millisecond
	c := conectar(t, arrancar(t, demo().ConPlazos(Plazos{SinAvance: plazo, Escritura: plazo, Inactividad: plazo, Cuerpo: 3 * plazo})))
	io.WriteString(c, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 100\r\n\r\n")
	empezo := time.Now()
	go func() {
		for range 100 {
			if _, err := io.WriteString(c, " "); err != nil {
				return
			}
			time.Sleep(plazo / 4)
		}
	}()
	v := respuesta(t, bufio.NewReader(c), true)
	if tardo := time.Since(empezo); v.estado != 408 || tardo > 6*plazo {
		t.Fatalf("visto %d a los %v", v.estado, tardo)
	}
}

func TestElTopeDeConexionesResponde503(t *testing.T) {
	direccion := arrancar(t, demo().Conexiones(2))
	for range 2 {
		c := conectar(t, direccion)
		io.WriteString(c, "GET / HTTP/1.1\r\nHost: x\r\n\r\n")
		if v := respuesta(t, bufio.NewReader(c), true); v.estado != 200 {
			t.Fatalf("visto %d", v.estado)
		}
	}
	if v := pedir(t, direccion, "GET / HTTP/1.1\r\nHost: x\r\n\r\n"); v.estado != 503 || v.cabeceras["connection"] != "close" {
		t.Fatalf("la tercera conexión recibe %+v", v)
	}
}

func TestLaAccionNoPoneCabecerasDeEncuadreNiBytesDeControl(t *testing.T) {
	direccion := arrancar(t, demo())
	for n := 1; n <= 5; n++ {
		v := pedir(t, direccion, "GET /encuadre/"+strconv.Itoa(n)+" HTTP/1.1\r\nHost: x\r\n\r\n")
		if v.estado != 500 || v.cabeceras["transfer-encoding"] != "" || v.cabeceras["x-a"] != "" {
			t.Fatalf("%d: visto %+v", n, v)
		}
	}
}

func TestUnEstadoFueraDeRangoDa500(t *testing.T) {
	direccion := arrancar(t, demo())
	for _, n := range []string{"99", "600", "1000", "101"} {
		if v := pedir(t, direccion, "GET /estado/"+n+" HTTP/1.1\r\nHost: x\r\n\r\n"); v.estado != 500 {
			t.Fatalf("%s: visto %d", n, v.estado)
		}
	}
	if v := pedir(t, direccion, "GET /estado/599 HTTP/1.1\r\nHost: x\r\n\r\n"); v.estado != 599 {
		t.Fatalf("599: visto %d", v.estado)
	}
}

func TestRUT_038_UnCaminoConBarrasDeMasNoEsquivaUnGuardia(t *testing.T) {
	direccion := arrancar(t, Servidor().Get("/*", func(p *Peticion) any {
		if strings.HasPrefix(p.Camino(), "/admin") {
			return Falla(403, "prohibido")
		}
		return "hola"
	}))
	casos := []struct {
		linea  string
		estado int
	}{
		{"GET /admin", 403},
		{"GET /admin/", 403},
		{"GET //admin", 400},
		{"GET /libre//admin", 400},
		{"GET admin", 400},
		{"GET http://x//admin", 400},
		{"GET /libre/", 200},
		{"GET /libre?a=//b", 200},
		{"OPTIONS *", 200},
	}
	for _, c := range casos {
		if v := pedir(t, direccion, c.linea+" HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n"); v.estado != c.estado {
			t.Errorf("%s: visto %d, se esperaba %d", c.linea, v.estado, c.estado)
		}
	}
}

func TestHTTP_033_UnaCabeceraConSaltoDeLineaEsUn500(t *testing.T) {
	direccion := arrancar(t, Servidor().Post("/c", func(p *Peticion) any {
		return Estado(200, "ok").Con("X-Valor", string(p.Cuerpo))
	}))
	for valor, estado := range map[string]int{"bien": 200, "a\r\nX-Robo: 1": 500, "a\nX-Robo: 1": 500, "a\rb": 500, "a\x00b": 500} {
		v := pedir(t, direccion, "POST /c HTTP/1.1\r\nHost: x\r\nContent-Length: "+strconv.Itoa(len(valor))+"\r\n\r\n"+valor)
		if v.estado != estado {
			t.Fatalf("%q: visto %d", valor, v.estado)
		}
	}
}
