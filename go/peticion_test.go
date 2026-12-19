package cero

import (
	"bufio"
	"errors"
	"strings"
	"testing"
)

func fijo(octetos int) func(*Peticion) int {
	return func(*Peticion) int { return octetos }
}

func leer(texto string) (*Peticion, error) {
	l := &lectura{r: bufio.NewReaderSize(strings.NewReader(texto), 2*maxLinea), tope: fijo(64)}
	return l.peticion()
}

func rechazada(t *testing.T, texto string, estado int) {
	t.Helper()
	_, err := leer(texto)
	var r *rechazo
	if !errors.As(err, &r) || r.estado != estado {
		t.Fatalf("%q: esperado %d, visto %v", texto, estado, err)
	}
}

func aceptada(t *testing.T, texto string) *Peticion {
	t.Helper()
	p, err := leer(texto)
	if err != nil {
		t.Fatalf("%q: %v", texto, err)
	}
	return p
}

func TestHTTP_001_OriginForm(t *testing.T) {
	p := aceptada(t, "GET /a/b?x=1 HTTP/1.1\r\nHost: x\r\n\r\n")
	if p.Camino() != "/a/b" || p.Consulta("x") != "1" {
		t.Fatalf("camino %q, consulta %q", p.Camino(), p.Consulta("x"))
	}
}

func TestHTTP_002_AbsoluteForm(t *testing.T) {
	if c := aceptada(t, "GET http://x/eco?y=2 HTTP/1.1\r\nHost: x\r\n\r\n").Camino(); c != "/eco" {
		t.Fatalf("visto %q", c)
	}
	if c := aceptada(t, "GET HTTPS://x/eco HTTP/1.1\r\nHost: x\r\n\r\n").Camino(); c != "/eco" {
		t.Fatalf("el esquema distingue mayúsculas: %q", c)
	}
	if c := aceptada(t, "GET http://x HTTP/1.1\r\nHost: x\r\n\r\n").Camino(); c != "/" {
		t.Fatalf("visto %q", c)
	}
}

func TestHTTP_003_AsteriskFormSoloParaOptions(t *testing.T) {
	aceptada(t, "OPTIONS * HTTP/1.1\r\nHost: x\r\n\r\n")
	rechazada(t, "GET * HTTP/1.1\r\nHost: x\r\n\r\n", 400)
}

func TestHTTP_004_LineaSinVersion(t *testing.T) {
	rechazada(t, "GET /eco\r\nHost: x\r\n\r\n", 400)
	rechazada(t, "GET  /eco HTTP/1.1\r\nHost: x\r\n\r\n", 400)
}

func TestHTTP_005_VersionQueNoExiste(t *testing.T) {
	rechazada(t, "GET /eco HTTP/9.9\r\nHost: x\r\n\r\n", 505)
	rechazada(t, "GET /eco HTTQ/1.1\r\nHost: x\r\n\r\n", 400)
}

func TestHTTP_006_MetodoDesconocidoNoSeImplementa(t *testing.T) {
	rechazada(t, "INVENTADO /eco HTTP/1.1\r\nHost: x\r\n\r\n", 501)
	rechazada(t, "G@T /eco HTTP/1.1\r\nHost: x\r\n\r\n", 400)
}

func TestHTTP_007_MetodoSensibleAMayusculas(t *testing.T) {
	rechazada(t, "get /eco HTTP/1.1\r\nHost: x\r\n\r\n", 501)
}

func TestHTTP_008_EspacioAntesDeLosDosPuntos(t *testing.T) {
	rechazada(t, "GET / HTTP/1.1\r\nHost : x\r\n\r\n", 400)
	rechazada(t, "GET / HTTP/1.1\r\nHost\t: x\r\n\r\n", 400)
}

func TestHTTP_009_CabeceraPlegada(t *testing.T) {
	rechazada(t, "GET / HTTP/1.1\r\nHost: x\r\nX-A: uno\r\n dos\r\n\r\n", 400)
	rechazada(t, "GET / HTTP/1.1\r\nHost: x\r\nX-A: uno\r\n\tdos\r\n\r\n", 400)
}

func TestHTTP_010_NombreFueraDelToken(t *testing.T) {
	rechazada(t, "GET / HTTP/1.1\r\nHost: x\r\nX@raro: v\r\n\r\n", 400)
	rechazada(t, "GET / HTTP/1.1\r\nHost: x\r\n: v\r\n\r\n", 400)
}

func TestHTTP_011_ValorConByteNulo(t *testing.T) {
	rechazada(t, "GET / HTTP/1.1\r\nHost: x\r\nX-A: a\x00b\r\n\r\n", 400)
	rechazada(t, "GET / HTTP/1.1\r\nHost: x\r\nX-A: a\rb\r\n\r\n", 400)
	rechazada(t, "GET / HTTP/1.1\nHost: x\n\n", 400)
}

func TestHTTP_012_EspacioAlrededorDelValor(t *testing.T) {
	if h := aceptada(t, "GET / HTTP/1.1\r\nHost: \t  x   \r\n\r\n").Cabecera("Host"); h != "x" {
		t.Fatalf("visto %q", h)
	}
}

func TestHTTP_013_SinHost(t *testing.T) {
	rechazada(t, "GET / HTTP/1.1\r\n\r\n", 400)
}

func TestHTTP_014_HostDuplicado(t *testing.T) {
	rechazada(t, "GET / HTTP/1.1\r\nHost: a\r\nHost: b\r\n\r\n", 400)
	rechazada(t, "GET / HTTP/1.1\r\nHost: a\r\nhost: a\r\n\r\n", 400)
}

func TestHTTP_015_HTTP10SinHost(t *testing.T) {
	aceptada(t, "GET / HTTP/1.0\r\n\r\n")
}

func TestHTTP_016_ContentLengthYTransferEncoding(t *testing.T) {
	rechazada(t, "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 1\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n", 400)
}

func TestHTTP_017_ContentLengthDistintos(t *testing.T) {
	rechazada(t, "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 1\r\nContent-Length: 2\r\n\r\na", 400)
	if p := aceptada(t, "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 1\r\nContent-Length: 1\r\n\r\na"); string(p.Cuerpo) != "a" {
		t.Fatalf("visto %q", p.Cuerpo)
	}
}

func TestHTTP_018_ContentLengthNegativo(t *testing.T) {
	rechazada(t, "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: -1\r\n\r\n", 400)
	rechazada(t, "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: +1\r\n\r\na", 400)
}

func TestHTTP_019_ContentLengthQueNoEsNumero(t *testing.T) {
	for _, malo := range []string{"ocho", "1 2", "0x10", "1,1", "99999999999999999999"} {
		rechazada(t, "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: "+malo+"\r\n\r\n", 400)
	}
}

func TestHTTP_020_ChunkedTieneQueSerLaUltima(t *testing.T) {
	rechazada(t, "POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked, gzip\r\n\r\n0\r\n\r\n", 400)
	rechazada(t, "POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked, chunked\r\n\r\n0\r\n\r\n", 400)
	rechazada(t, "POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: gzip, chunked\r\n\r\n0\r\n\r\n", 501)
}

func TestHTTP_021_TrozoNoHexadecimal(t *testing.T) {
	for _, malo := range []string{"zz", "", "+5", "-1", " 5"} {
		rechazada(t, "POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n"+malo+"\r\nhola \r\n0\r\n\r\n", 400)
	}
}

func TestHTTP_022_ChunkedBienFormado(t *testing.T) {
	p := aceptada(t, "POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: Chunked\r\n\r\n5;x=y\r\nhola \r\n4\r\nqué\r\n0\r\nX-Fin: 1\r\n\r\n")
	if string(p.Cuerpo) != "hola qué" {
		t.Fatalf("visto %q", p.Cuerpo)
	}
	rechazada(t, "POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n5\r\nhola!!\r\n0\r\n\r\n", 400)
}

func TestHTTP_023_LineaDesmedida(t *testing.T) {
	rechazada(t, "GET /"+strings.Repeat("a", 20000)+" HTTP/1.1\r\nHost: x\r\n\r\n", 431)
	rechazada(t, "GET / HTTP/1.1\r\nHost: x\r\nX-A: "+strings.Repeat("a", maxLinea)+"\r\n\r\n", 431)
	rechazada(t, "GET / HTTP/1.1\r\nHost: x\r\n"+strings.Repeat("X-A: a\r\n", maxCabeceras)+"\r\n", 431)
}

func TestHTTP_026_TopeDelCuerpo(t *testing.T) {
	rechazada(t, "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 65\r\n\r\n", 413)
	rechazada(t, "POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n40\r\n"+strings.Repeat("a", 64)+"\r\n1\r\n", 413)
	if p := aceptada(t, "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 64\r\n\r\n"+strings.Repeat("a", 64)); len(p.Cuerpo) != 64 {
		t.Fatalf("visto %d octetos", len(p.Cuerpo))
	}
}

func TestCuerpoMasCortoQueContentLength(t *testing.T) {
	if _, err := leer("POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 5\r\n\r\nab"); err == nil {
		t.Fatal("aceptó un cuerpo que miente")
	}
}

func leerJSON[T any](cuerpo string) (v T, f *fallo) {
	defer func() { f, _ = recover().(*fallo) }()
	return JSON[T](&Peticion{Cuerpo: []byte(cuerpo)}), nil
}

func TestJSON(t *testing.T) {
	if v, f := leerJSON[any](`{"a":[1,2.50]}`); f != nil || string(comoRespuesta(v).Cuerpo) != `{"a":[1,2.50]}` {
		t.Fatalf("visto %v, %v", v, f)
	}
	type punto struct{ X, Y int }
	if v, f := leerJSON[punto](`{"X":1,"Y":2}`); f != nil || v != (punto{1, 2}) {
		t.Fatalf("visto %v, %v", v, f)
	}
	for _, malo := range []string{"", "no es json", `{"a":1} {}`, `{"a":`} {
		if _, f := leerJSON[any](malo); f == nil || f.estado != 400 {
			t.Errorf("%q: visto %v", malo, f)
		}
	}
}

func TestUnaLineaVaciaAntesDeLaPeticionSeIgnora(t *testing.T) {
	aceptada(t, "\r\nGET / HTTP/1.1\r\nHost: x\r\n\r\n")
	rechazada(t, "\r\n\r\nGET / HTTP/1.1\r\nHost: x\r\n\r\n", 400)
}

func TestLosRemolquesSeValidanComoCabeceras(t *testing.T) {
	trozos := "POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n1\r\na\r\n0\r\n"
	for _, malo := range []string{"X-A: a\r\n b\r\n", "X-A: a\x01b\r\n", "X A: a\r\n", "sin dos puntos\r\n"} {
		rechazada(t, trozos+malo+"\r\n", 400)
	}
	aceptada(t, trozos+"X-A: a\tb\r\n\r\n")
}

func TestHostInvalido(t *testing.T) {
	for _, malo := range []string{"a b", "a/b", "a@b", "a,b"} {
		rechazada(t, "GET / HTTP/1.1\r\nHost: "+malo+"\r\n\r\n", 400)
	}
	aceptada(t, "GET / HTTP/1.1\r\nHost: [::1]:8080\r\n\r\n")
}

func TestTransferEncodingConElementosVacios(t *testing.T) {
	if p := aceptada(t, "POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: , chunked,\r\n\r\n1\r\na\r\n0\r\n\r\n"); string(p.Cuerpo) != "a" {
		t.Fatalf("visto %q", p.Cuerpo)
	}
	rechazada(t, "POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: ,\r\n\r\n", 400)
}

func TestExtensionDeTrozoConByteNulo(t *testing.T) {
	rechazada(t, "POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n1;a=\x00\r\na\r\n0\r\n\r\n", 400)
}
