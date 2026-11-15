package cero

import (
	"bufio"
	"bytes"
	"errors"
	"io"
	"log"
	"net"
	"strconv"
	"strings"
	"testing"
	"time"
)

func arrancar(t *testing.T, s *Servidor) string {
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

func demo() *Servidor {
	return Nuevo().
		Get("/", func(*Peticion) (Respuesta, error) { return JSON(map[string]string{"hola": "mundo"}), nil }).
		Get("/saludo/{nombre}", func(p *Peticion) (Respuesta, error) { return Texto("hola, " + p.Variable("nombre")), nil }).
		Post("/eco", func(p *Peticion) (Respuesta, error) {
			v, err := p.JSON()
			return JSON(v), err
		}).
		Get("/falla/{n}", func(*Peticion) (Respuesta, error) { return Respuesta{}, errors.New("SECRETO-7f3") }).
		Get("/panico", func(*Peticion) (Respuesta, error) { panic("SECRETO-9a1") }).
		Get("/prohibido", func(*Peticion) (Respuesta, error) { return Respuesta{}, Falla(403, "no puedes") }).
		Get("/inyecta", func(*Peticion) (Respuesta, error) { return Texto("x").Con("X-A", "a\r\nSet-Cookie: b"), nil }).
		Get("/grande", func(*Peticion) (Respuesta, error) { return Texto(strings.Repeat("x", 8<<20)), nil })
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
	if v := pedir(t, direccion, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 2\r\n\r\nno"); v.estado != 400 {
		t.Fatalf("visto %d", v.estado)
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

func TestHTTP_024_LaConexionOciosaSeCierra(t *testing.T) {
	plazo := 200 * time.Millisecond
	c := conectar(t, arrancar(t, demo().ConPlazos(Plazos{SinAvance: plazo, Escritura: plazo, Inactividad: 2 * plazo})))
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

func TestHTTP_024_UnaPeticionQueNoTerminaRecibe408(t *testing.T) {
	plazo := 200 * time.Millisecond
	c := conectar(t, arrancar(t, demo().ConPlazos(Plazos{SinAvance: plazo, Escritura: plazo, Inactividad: 2 * plazo})))
	io.WriteString(c, "GET / HTTP/1.1\r\nHost:")
	if v := respuesta(t, bufio.NewReader(c), true); v.estado != 408 {
		t.Fatalf("visto %d", v.estado)
	}
}

func TestHTTP_025_PlazosYTopesInvalidosNoArrancan(t *testing.T) {
	malos := []*Servidor{
		Nuevo().ConPlazos(Plazos{SinAvance: 0, Escritura: time.Second, Inactividad: time.Second}),
		Nuevo().ConPlazos(Plazos{SinAvance: time.Second, Escritura: -time.Second, Inactividad: time.Second}),
		Nuevo().ConPlazos(Plazos{SinAvance: time.Second, Escritura: time.Second}),
		Nuevo().CuerpoMaximo(0),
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
	s := Nuevo().Get("/saludo/{nombre", accion("x"))
	if err := s.Escuchar(0); err == nil || !strings.Contains(err.Error(), "/saludo/{nombre") {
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
	if err := demo().Escuchar(puerto); err == nil {
		t.Fatal("arrancó en un puerto ocupado")
	}
}

func TestResponderSinSocket(t *testing.T) {
	r := demo().Responder(&Peticion{Metodo: "GET", Destino: "/saludo/sin-red"})
	if r.Estado != 200 || !bytes.Equal(r.Cuerpo, []byte("hola, sin-red")) {
		t.Fatalf("visto %+v", r)
	}
}
