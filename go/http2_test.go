package cero

import (
	"encoding/binary"
	"io"
	"net"
	"strings"
	"testing"
	"time"
)

func TestHpackIdaYVuelta(t *testing.T) {
	original := []parHpack{
		{":method", "GET"},
		{":scheme", "http"},
		{":path", "/hola"},
		{":authority", "ejemplo.local"},
		{"x-prueba", "valor con espacios"},
	}
	bloque := codificarHpack(original)
	dec := nuevoDecodificadorHpack(4096, h2Lista)
	salida, err := dec.decodificar(bloque)
	if err != nil {
		t.Fatalf("decodificar falló: %v", err)
	}
	if len(salida) != len(original) {
		t.Fatalf("cantidad distinta: %d vs %d", len(salida), len(original))
	}
	for i := range original {
		if salida[i] != original[i] {
			t.Fatalf("par %d distinto: %+v vs %+v", i, salida[i], original[i])
		}
	}
}

func TestH2ConocimientoPrevioYUpgrade(t *testing.T) {
	s := Servidor().Get("/saludo", func(p *Peticion) any {
		return Estado(200, "hola "+p.Version)
	})
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer ln.Close()
	go s.Servir(ln)

	conn, err := net.DialTimeout("tcp", ln.Addr().String(), 2*time.Second)
	if err != nil {
		t.Fatal(err)
	}
	defer conn.Close()
	conn.SetDeadline(time.Now().Add(3 * time.Second))
	conn.Write(preambuloH2)
	conn.Write(armarTramaH2(h2Settings, 0, 0, nil))
	bloque := codificarHpack([]parHpack{
		{":method", "GET"},
		{":scheme", "http"},
		{":path", "/saludo"},
	})
	conn.Write(armarTramaH2(h2Headers, h2FinCabeceras|h2FinFlujo, 1, bloque))

	var cuerpo []byte
	var estado string
	dec := nuevoDecodificadorHpack(4096, h2Lista)
	for {
		tr, err := leerTramaH2(conn)
		if err != nil {
			t.Fatalf("leyendo trama: %v", err)
		}
		if tr.tipo == h2Headers && tr.flujo == 1 {
			campos, err := dec.decodificar(tr.carga)
			if err != nil {
				t.Fatal(err)
			}
			for _, c := range campos {
				if c.nombre == ":status" {
					estado = c.valor
				}
			}
			if tr.banderas&h2FinFlujo != 0 {
				break
			}
		}
		if tr.tipo == h2Data && tr.flujo == 1 {
			cuerpo = append(cuerpo, tr.carga...)
			if tr.banderas&h2FinFlujo != 0 {
				break
			}
		}
	}
	if estado != "200" || string(cuerpo) != "hola HTTP/2" {
		t.Fatalf("respuesta inesperada: %s %q", estado, string(cuerpo))
	}

	up, err := net.DialTimeout("tcp", ln.Addr().String(), 2*time.Second)
	if err != nil {
		t.Fatal(err)
	}
	defer up.Close()
	up.SetDeadline(time.Now().Add(3 * time.Second))
	up.Write([]byte("GET /saludo HTTP/1.1\r\nHost: x\r\nConnection: Upgrade, HTTP2-Settings\r\nUpgrade: h2c\r\nHTTP2-Settings: AAMAAABkAAQAAP__\r\n\r\n"))
	up.Write(preambuloH2)
	up.Write(armarTramaH2(h2Settings, 0, 0, nil))
	buf := make([]byte, 4096)
	n, _ := up.Read(buf)
	if !strings.Contains(string(buf[:n]), "101 Switching Protocols") {
		t.Fatalf("esperaba 101, recibí %q", string(buf[:n]))
	}
}

func TestH2PingYRstInvalido(t *testing.T) {
	s := Servidor().Get("/", func(p *Peticion) any { return "ok" })
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer ln.Close()
	go s.Servir(ln)

	conn, err := net.DialTimeout("tcp", ln.Addr().String(), 2*time.Second)
	if err != nil {
		t.Fatal(err)
	}
	defer conn.Close()
	conn.SetDeadline(time.Now().Add(3 * time.Second))
	conn.Write(preambuloH2)
	conn.Write(armarTramaH2(h2Settings, 0, 0, nil))
	conn.Write(armarTramaH2(h2Ping, 0, 0, []byte("12345678")))
	var pingOk bool
	for range 5 {
		tr, err := leerTramaH2(conn)
		if err != nil {
			t.Fatal(err)
		}
		if tr.tipo == h2Ping && tr.banderas&h2Ack != 0 && string(tr.carga) == "12345678" {
			pingOk = true
			break
		}
	}
	if !pingOk {
		t.Fatal("no se recibió PING ACK")
	}
	conn.Write(armarTramaH2(h2Settings, 0, 1, nil))
	for {
		tr, err := leerTramaH2(conn)
		if err == io.EOF {
			t.Fatal("cerró sin GOAWAY")
		}
		if err != nil {
			t.Fatal(err)
		}
		if tr.tipo == h2GoAway {
			if code := binary.BigEndian.Uint32(tr.carga[4:8]); code != h2ErrProtocolo {
				t.Fatalf("esperaba PROTOCOL_ERROR, recibí %d", code)
			}
			return
		}
	}
}
