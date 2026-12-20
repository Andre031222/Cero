package cero

import (
	"bufio"
	"bytes"
	"encoding/base64"
	"encoding/binary"
	"errors"
	"io"
	"net"
	"net/http"
	"slices"
	"strconv"
	"strings"
	"sync"
	"time"
)

var preambuloH2 = []byte("PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n")

const (
	h2Data         = 0
	h2Headers      = 1
	h2Priority     = 2
	h2RstStream    = 3
	h2Settings     = 4
	h2PushPromise  = 5
	h2Ping         = 6
	h2GoAway       = 7
	h2WindowUpdate = 8
	h2Continuation = 9

	h2FinFlujo     = 0x1
	h2Ack          = 0x1
	h2FinCabeceras = 0x4
	h2Relleno      = 0x8
	h2Prioridad    = 0x20

	h2Trama        = 16384
	h2Lista        = 16384
	h2Flujos       = 128
	h2Ventana      = 65535
	h2Bloque       = 65536
	h2Anulados     = 200
	h2Controles    = 1000
	h2Cortes       = 1000
	h2Vacias       = 100
	h2Maxima       = 0x7FFFFFFF
	h2Recuerdo     = 256
	h2EnVuelo      = 8 << 20
	h2MaxCabeceras = 100
)

var deConexionH2 = map[string]bool{
	"connection":        true,
	"keep-alive":        true,
	"proxy-connection":  true,
	"transfer-encoding": true,
	"upgrade":           true,
}

var pseudoH2 = map[string]bool{
	":method":    true,
	":scheme":    true,
	":path":      true,
	":authority": true,
}

type tramaH2 struct {
	tipo     byte
	banderas byte
	flujo    uint32
	carga    []byte
}

func armarTramaH2(tipo, banderas byte, flujo uint32, carga []byte) []byte {
	n := len(carga)
	out := make([]byte, 9+n)
	out[0] = byte(n >> 16)
	out[1] = byte(n >> 8)
	out[2] = byte(n)
	out[3] = tipo
	out[4] = banderas
	binary.BigEndian.PutUint32(out[5:9], flujo&h2Maxima)
	copy(out[9:], carga)
	return out
}

func leerTramaH2(r io.Reader) (tramaH2, error) {
	var cab [9]byte
	if _, err := io.ReadFull(r, cab[:]); err != nil {
		return tramaH2{}, err
	}
	largo := int(cab[0])<<16 | int(cab[1])<<8 | int(cab[2])
	if largo > h2Trama {
		return tramaH2{}, falloH2{h2ErrTamano, "trama mayor que el máximo anunciado"}
	}
	var carga []byte
	if largo > 0 {
		carga = make([]byte, largo)
		if _, err := io.ReadFull(r, carga); err != nil {
			return tramaH2{}, err
		}
	}
	return tramaH2{
		tipo:     cab[3],
		banderas: cab[4],
		flujo:    binary.BigEndian.Uint32(cab[5:9]) & h2Maxima,
		carga:    carga,
	}, nil
}

func ajustesServidorH2() []byte {
	var b [30]byte
	pares := [5][2]uint32{
		{2, 0},
		{3, h2Flujos},
		{4, h2Ventana},
		{5, h2Trama},
		{6, h2Lista},
	}
	for i, par := range pares {
		binary.BigEndian.PutUint16(b[i*6:i*6+2], uint16(par[0]))
		binary.BigEndian.PutUint32(b[i*6+2:i*6+6], par[1])
	}
	return b[:]
}

type flujoH2 struct {
	entrada      int
	ventana      int64
	remoto       bool
	cabeceras    bool
	malformado   bool
	hayPor       bool
	por          uint32
	peticion     *Peticion
	rechazo      *rechazo
	hayDeclarado bool
	declarado    uint64
	cuerpo       []byte
	respuesta    []byte
	desde        int
	debe         int
	atendiendo   bool
	limite       time.Time
}

type bloqueH2 struct {
	id        uint32
	flujo     *flujoH2
	fragmento []byte
	fin       bool
	trailers  bool
	hasta     time.Time
}

type hechaH2 struct {
	id     uint32
	tamano int
	bloque []byte
	cuerpo []byte
}

type leidaH2 struct {
	trama tramaH2
	err   error
}

type conexionH2 struct {
	s           *Aplicacion
	conn        net.Conn
	cliente     string
	hpack       *decodificadorHpack
	flujos      map[uint32]*flujoH2
	cerrados    map[uint32]bool
	ordenCerr   []uint32
	ultimo      uint32
	bloque      *bloqueH2
	ventana     int64
	recepcion   int
	inicial     int64
	retenido    int
	guardado    int
	huerfanos   int
	anulados    int
	control     int
	cortes      int
	vacias      int
	ociosa      time.Time
	cerrando    bool
	apagando    bool
	salida      []byte
	hechas      chan hechaH2
	escribirMu  sync.Mutex
	mu          sync.Mutex
	pendiente   bool
	abiertas    *enCurso
	preambulo   bool
	imposible   bool
	sinPreamb   bool
	primeras    *Peticion
	ajustesInit []byte
}

func (s *Aplicacion) atenderH2(conn net.Conn, r *bufio.Reader, abiertas *enCurso, cliente string, primera *Peticion, ajustes []byte, yaPreambulo bool) {
	c := &conexionH2{
		s:           s,
		conn:        conn,
		cliente:     cliente,
		hpack:       nuevoDecodificadorHpack(4096, h2Lista),
		flujos:      map[uint32]*flujoH2{},
		cerrados:    map[uint32]bool{},
		ventana:     h2Ventana,
		recepcion:   h2Ventana,
		inicial:     h2Ventana,
		ociosa:      time.Now(),
		hechas:      make(chan hechaH2, h2Flujos),
		abiertas:    abiertas,
		preambulo:   !yaPreambulo,
		primeras:    primera,
		ajustesInit: ajustes,
	}
	if primera != nil {
		c.escribirCrudo([]byte("HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: h2c\r\n\r\n"))
	}
	conn.SetReadDeadline(time.Time{})
	c.escribirTrama(h2Settings, 0, 0, ajustesServidorH2())
	if err := c.aplicarAjustes(ajustes); err != nil {
		c.imposible = true
	}
	if c.preambulo && primera != nil {
		if err := c.leerPreambulo(r); err != nil {
			c.romper(h2ErrProtocolo)
			return
		}
		if c.imposible {
			c.romper(h2ErrProtocolo)
			return
		}
	}
	if primera != nil && !c.imposible {
		f := &flujoH2{
			entrada:   h2Ventana,
			ventana:   c.inicial,
			remoto:    true,
			cabeceras: true,
			peticion:  ascendidaH2(primera),
			cuerpo:    primera.Cuerpo,
		}
		c.guardado += len(f.cuerpo)
		c.flujos[1] = f
		c.ultimo = 1
		c.atenderFlujo(1, f)
	}
	tramas := make(chan leidaH2, 32)
	go func() {
		defer close(tramas)
		for {
			t, err := leerTramaH2(r)
			tramas <- leidaH2{t, err}
			if err != nil {
				return
			}
		}
	}()
	reloj := time.NewTicker(50 * time.Millisecond)
	defer reloj.Stop()
	for !c.cerrando {
		c.repartir()
		if c.abiertas != nil && c.abiertas.seDetiene() && !c.apagando {
			c.apagando = true
			var carga [8]byte
			binary.BigEndian.PutUint32(carga[0:4], c.ultimo)
			binary.BigEndian.PutUint32(carga[4:8], h2ErrNinguno)
			c.escribirTrama(h2GoAway, 0, 0, carga[:])
			if len(c.flujos) == 0 {
				c.cerrando = true
				break
			}
		}
		select {
		case item, ok := <-tramas:
			if !ok {
				c.despedir()
				return
			}
			if item.err != nil {
				var f falloH2
				if errors.As(item.err, &f) {
					c.romper(f.codigo)
				} else {
					c.despedir()
				}
				return
			}
			if err := c.procesar(item.trama); err != nil {
				var f falloH2
				if errors.As(err, &f) {
					c.romper(f.codigo)
				} else {
					c.romper(h2ErrProtocolo)
				}
				return
			}
		case h := <-c.hechas:
			c.guardado -= h.tamano
			if _, ok := c.flujos[h.id]; !ok {
				c.huerfanos--
				continue
			}
			if err := c.contestado(h); err != nil {
				var f falloH2
				if errors.As(err, &f) {
					c.romper(f.codigo)
				}
				return
			}
		case ahora := <-reloj.C:
			if c.bloque != nil && ahora.After(c.bloque.hasta) {
				c.romper(h2ErrCalma)
				return
			}
			enMarcha := false
			for id, f := range c.flujos {
				if !f.limite.IsZero() && ahora.After(f.limite) {
					if f.respuesta == nil {
						c.rehusar(id, 408)
					} else {
						c.cancelar(id, h2ErrCancelado)
					}
				} else if f.respuesta != nil || f.atendiendo {
					enMarcha = true
				}
			}
			if enMarcha {
				c.ociosa = ahora
			} else if ahora.After(c.ociosa.Add(c.s.plazos.Inactividad)) {
				c.romper(h2ErrNinguno)
				return
			}
		}
	}
	c.despedir()
}

func (c *conexionH2) leerPreambulo(r *bufio.Reader) error {
	buf := make([]byte, len(preambuloH2))
	c.conn.SetReadDeadline(time.Now().Add(c.s.plazos.SinAvance))
	if _, err := io.ReadFull(r, buf); err != nil {
		return err
	}
	c.conn.SetReadDeadline(time.Time{})
	if !bytes.Equal(buf, preambuloH2) {
		return falloH2{h2ErrProtocolo, "preámbulo inválido"}
	}
	return nil
}

func (c *conexionH2) escribirCrudo(b []byte) error {
	c.escribirMu.Lock()
	defer c.escribirMu.Unlock()
	c.conn.SetWriteDeadline(time.Now().Add(c.s.plazos.Escritura))
	_, err := c.conn.Write(b)
	return err
}

func (c *conexionH2) escribirTrama(tipo, banderas byte, flujo uint32, carga []byte) error {
	return c.escribirCrudo(armarTramaH2(tipo, banderas, flujo, carga))
}

func (c *conexionH2) romper(codigo uint32) {
	var carga [8]byte
	binary.BigEndian.PutUint32(carga[0:4], c.ultimo)
	binary.BigEndian.PutUint32(carga[4:8], codigo)
	c.escribirTrama(h2GoAway, 0, 0, carga[:])
	c.despedir()
}

func (c *conexionH2) despedir() {
	for id := range c.flujos {
		c.olvidar(id, true)
	}
	c.cerrando = true
	c.bloque = nil
}

func (c *conexionH2) sinTrabajo() error {
	c.control++
	if c.control > h2Controles {
		return falloH2{h2ErrCalma, "demasiadas tramas de control sin abrir un flujo"}
	}
	return nil
}

func (c *conexionH2) vacia() error {
	c.vacias++
	if c.vacias > h2Vacias {
		return falloH2{h2ErrCalma, "demasiadas tramas vacías"}
	}
	return nil
}

func (c *conexionH2) procesar(t tramaH2) error {
	if c.bloque != nil && (t.tipo != h2Continuation || t.flujo != c.bloque.id) {
		return falloH2{h2ErrProtocolo, "trama por medio de un bloque de cabeceras"}
	}
	if t.tipo == h2Data || t.tipo == h2Headers || t.tipo == h2Continuation {
		c.ociosa = time.Now()
	}
	switch t.tipo {
	case h2Data:
		return c.datos(t.banderas, t.flujo, t.carga)
	case h2Headers:
		return c.cabeceras(t.banderas, t.flujo, t.carga)
	case h2Priority:
		return c.prioridad(t.flujo, t.carga)
	case h2RstStream:
		return c.anulado(t.flujo, t.carga)
	case h2Settings:
		return c.ajustes(t.banderas, t.flujo, t.carga)
	case h2PushPromise:
		return falloH2{h2ErrProtocolo, "PUSH_PROMISE de un cliente"}
	case h2Ping:
		return c.ping(t.banderas, t.flujo, t.carga)
	case h2GoAway:
		if t.flujo != 0 {
			return falloH2{h2ErrProtocolo, "GOAWAY sobre un flujo"}
		}
		return nil
	case h2WindowUpdate:
		return c.credito(t.flujo, t.carga)
	case h2Continuation:
		return c.continuacion(t.banderas, t.carga)
	default:
		return c.sinTrabajo()
	}
}

func (c *conexionH2) ajustes(banderas byte, flujo uint32, carga []byte) error {
	if flujo != 0 {
		return falloH2{h2ErrProtocolo, "SETTINGS sobre un flujo"}
	}
	if banderas&h2Ack != 0 {
		if len(carga) != 0 {
			return falloH2{h2ErrTamano, "SETTINGS con ACK y carga"}
		}
		return nil
	}
	if len(carga)%6 != 0 {
		return falloH2{h2ErrTamano, "SETTINGS que no es múltiplo de seis"}
	}
	if err := c.sinTrabajo(); err != nil {
		return err
	}
	if err := c.aplicarAjustes(carga); err != nil {
		return err
	}
	return c.escribirTrama(h2Settings, h2Ack, 0, nil)
}

func (c *conexionH2) aplicarAjustes(carga []byte) error {
	for i := 0; i < len(carga); i += 6 {
		id := binary.BigEndian.Uint16(carga[i : i+2])
		val := binary.BigEndian.Uint32(carga[i+2 : i+6])
		switch id {
		case 2:
			if val > 1 {
				return falloH2{h2ErrProtocolo, "ENABLE_PUSH que no es 0 ni 1"}
			}
		case 4:
			if val > h2Maxima {
				return falloH2{h2ErrControlDeFlujo, "ventana inicial imposible"}
			}
			delta := int64(val) - c.inicial
			for _, f := range c.flujos {
				if f.ventana+delta > h2Maxima {
					return falloH2{h2ErrControlDeFlujo, "la ventana inicial desborda la de un flujo"}
				}
			}
			for _, f := range c.flujos {
				f.ventana += delta
			}
			c.inicial = int64(val)
		case 5:
			if val < h2Trama || val > 0xFFFFFF {
				return falloH2{h2ErrProtocolo, "MAX_FRAME_SIZE fuera de rango"}
			}
		}
	}
	return nil
}

func (c *conexionH2) ping(banderas byte, flujo uint32, carga []byte) error {
	if flujo != 0 {
		return falloH2{h2ErrProtocolo, "PING sobre un flujo"}
	}
	if len(carga) != 8 {
		return falloH2{h2ErrTamano, "PING que no mide ocho"}
	}
	if banderas&h2Ack != 0 {
		return nil
	}
	if err := c.sinTrabajo(); err != nil {
		return err
	}
	return c.escribirTrama(h2Ping, h2Ack, 0, carga)
}

func (c *conexionH2) credito(id uint32, carga []byte) error {
	if len(carga) != 4 {
		return falloH2{h2ErrTamano, "WINDOW_UPDATE que no mide cuatro"}
	}
	inc := int64(binary.BigEndian.Uint32(carga) & h2Maxima)
	if id == 0 && inc == 0 {
		return falloH2{h2ErrProtocolo, "incremento cero sobre la conexión"}
	}
	if id > c.ultimo || (id != 0 && id%2 == 0) {
		return falloH2{h2ErrProtocolo, "WINDOW_UPDATE sobre un flujo que no ha existido"}
	}
	if err := c.sinTrabajo(); err != nil {
		return err
	}
	if id == 0 {
		if c.ventana+inc > h2Maxima {
			return falloH2{h2ErrControlDeFlujo, "la ventana de la conexión pasa de 2^31-1"}
		}
		c.ventana += inc
		return nil
	}
	if inc == 0 {
		return c.cortar(id, h2ErrProtocolo)
	}
	f, ok := c.flujos[id]
	if !ok {
		return nil
	}
	if f.ventana+inc > h2Maxima {
		return c.cortar(id, h2ErrControlDeFlujo)
	}
	f.ventana += inc
	return nil
}

func (c *conexionH2) prioridad(id uint32, carga []byte) error {
	if id == 0 {
		return falloH2{h2ErrProtocolo, "PRIORITY sobre la conexión"}
	}
	if len(carga) != 5 {
		return falloH2{h2ErrTamano, "PRIORITY que no mide cinco"}
	}
	if err := c.sinTrabajo(); err != nil {
		return err
	}
	dep := binary.BigEndian.Uint32(carga[:4]) & h2Maxima
	if dep == id {
		return c.cortar(id, h2ErrProtocolo)
	}
	return nil
}

func (c *conexionH2) anulado(id uint32, carga []byte) error {
	if id == 0 {
		return falloH2{h2ErrProtocolo, "RST_STREAM sobre la conexión"}
	}
	if len(carga) != 4 {
		return falloH2{h2ErrTamano, "RST_STREAM que no mide cuatro"}
	}
	if id > c.ultimo || id%2 == 0 {
		return falloH2{h2ErrProtocolo, "RST_STREAM de un flujo que no ha existido"}
	}
	if _, ok := c.flujos[id]; ok {
		c.olvidar(id, false)
	}
	c.anulados++
	if c.anulados > h2Anulados {
		return falloH2{h2ErrCalma, "demasiados flujos anulados"}
	}
	return nil
}

func recortarCargaH2(tipo, banderas byte, carga []byte) ([]byte, error) {
	desde := 0
	relleno := 0
	if banderas&h2Relleno != 0 {
		if len(carga) == 0 {
			return nil, falloH2{h2ErrProtocolo, "relleno declarado y carga vacía"}
		}
		relleno = int(carga[0])
		desde = 1
	}
	if tipo == h2Headers && banderas&h2Prioridad != 0 {
		desde += 5
	}
	if desde+relleno > len(carga) {
		return nil, falloH2{h2ErrProtocolo, "relleno mayor que la carga"}
	}
	return carga[desde : len(carga)-relleno], nil
}

func (c *conexionH2) cabeceras(banderas byte, id uint32, carga []byte) error {
	if id == 0 {
		return falloH2{h2ErrProtocolo, "HEADERS sobre el flujo 0"}
	}
	if id%2 == 0 {
		return falloH2{h2ErrProtocolo, "HEADERS sobre un flujo par"}
	}
	frag, err := recortarCargaH2(h2Headers, banderas, carga)
	if err != nil {
		return err
	}
	fin := banderas&h2FinFlujo != 0
	f := c.flujos[id]
	trailers := f != nil && !f.remoto && f.cabeceras
	if trailers && !fin {
		return falloH2{h2ErrProtocolo, "segundo bloque de cabeceras sin fin de flujo"}
	}
	if f != nil && f.remoto {
		f.malformado = true
		f.hayPor = true
		f.por = h2ErrFlujoCerrado
	}
	if f == nil {
		f, err = c.abrir(id, banderas, carga)
		if err != nil {
			return err
		}
	}
	if len(frag) == 0 && banderas&h2FinCabeceras == 0 {
		if err := c.vacia(); err != nil {
			return err
		}
	}
	b := &bloqueH2{
		id:        id,
		flujo:     f,
		fragmento: append([]byte(nil), frag...),
		fin:       fin,
		trailers:  trailers,
		hasta:     time.Now().Add(c.s.plazos.SinAvance),
	}
	if banderas&h2FinCabeceras != 0 {
		return c.terminarBloque(b)
	}
	c.bloque = b
	return nil
}

func (c *conexionH2) abrir(id uint32, banderas byte, carga []byte) (*flujoH2, error) {
	if nuestro, cerrado := c.cerrados[id]; cerrado {
		if !nuestro {
			return nil, falloH2{h2ErrFlujoCerrado, "cabeceras sobre un flujo cerrado"}
		}
		return &flujoH2{malformado: true, hayPor: false}, nil
	}
	if id <= c.ultimo {
		return nil, falloH2{h2ErrProtocolo, "identificador de flujo que no avanza"}
	}
	f := &flujoH2{entrada: h2Ventana, ventana: c.inicial}
	if c.apagando || len(c.flujos)+c.huerfanos >= h2Flujos {
		f.malformado = true
		f.hayPor = true
		f.por = h2ErrRechazado
	} else {
		c.control = 0
	}
	if banderas&h2Prioridad != 0 {
		desde := 0
		if banderas&h2Relleno != 0 {
			desde = 1
		}
		if len(carga) >= desde+4 && (binary.BigEndian.Uint32(carga[desde:desde+4])&h2Maxima) == id {
			f.malformado = true
			f.hayPor = true
			f.por = h2ErrProtocolo
		}
	}
	c.ultimo = id
	c.flujos[id] = f
	return f, nil
}

func (c *conexionH2) continuacion(banderas byte, carga []byte) error {
	b := c.bloque
	if b == nil {
		return falloH2{h2ErrProtocolo, "CONTINUATION sin HEADERS delante"}
	}
	b.fragmento = append(b.fragmento, carga...)
	if len(b.fragmento) > h2Bloque {
		return falloH2{h2ErrCalma, "bloque de cabeceras sin fin"}
	}
	if banderas&h2FinCabeceras == 0 {
		if len(carga) == 0 {
			return c.vacia()
		}
		return nil
	}
	c.bloque = nil
	return c.terminarBloque(b)
}

func (c *conexionH2) terminarBloque(b *bloqueH2) error {
	campos, err := c.hpack.decodificar(b.fragmento)
	if err != nil {
		return err
	}
	id, f := b.id, b.flujo
	if cur, ok := c.flujos[id]; !ok || cur != f {
		return nil
	}
	if f.malformado {
		if f.hayPor {
			return c.cortar(id, f.por)
		}
		return nil
	}
	if b.trailers {
		for _, p := range campos {
			if !esNombreH2(p.nombre) || deConexionH2[p.nombre] {
				return c.cortar(id, h2ErrProtocolo)
			}
		}
		return c.completo(id, f)
	}
	declarado, hayDec, ok := validarCamposH2(campos)
	if !ok {
		return c.cortar(id, h2ErrProtocolo)
	}
	f.cabeceras = true
	f.hayDeclarado = hayDec
	f.declarado = declarado
	p, rech := peticionDeH2(campos, c.cliente)
	f.peticion = p
	f.rechazo = rech
	if b.fin {
		return c.completo(id, f)
	}
	if hayDec && p != nil && declarado > uint64(c.s.topeDe(p)) {
		c.rehusar(id, 413)
		return nil
	}
	f.limite = time.Now().Add(c.s.plazos.Cuerpo)
	return nil
}

func (c *conexionH2) datos(banderas byte, id uint32, carga []byte) error {
	if id == 0 {
		return falloH2{h2ErrProtocolo, "DATA sobre el flujo 0"}
	}
	if len(carga) > c.recepcion {
		return falloH2{h2ErrControlDeFlujo, "el cliente se pasó de la ventana de la conexión"}
	}
	c.recepcion = c.reponer(0, c.recepcion-len(carga))
	fin := banderas&h2FinFlujo != 0
	datos, err := recortarCargaH2(h2Data, banderas, carga)
	if err != nil {
		return err
	}
	if len(carga) == 0 && !fin {
		if err := c.vacia(); err != nil {
			return err
		}
	}
	f, ok := c.flujos[id]
	if !ok {
		if id > c.ultimo {
			return falloH2{h2ErrProtocolo, "DATA sobre un flujo que no ha existido"}
		}
		if !c.cerrados[id] {
			return c.cortar(id, h2ErrFlujoCerrado)
		}
		return nil
	}
	if f.remoto {
		return c.cortar(id, h2ErrFlujoCerrado)
	}
	if len(carga) > f.entrada {
		return falloH2{h2ErrControlDeFlujo, "el cliente se pasó de la ventana del flujo"}
	}
	f.entrada -= len(carga)
	total := uint64(len(f.cuerpo) + len(datos))
	if f.hayDeclarado && total > f.declarado {
		return c.cortar(id, h2ErrProtocolo)
	}
	tope := uint64(c.s.maxCuerpo)
	if f.peticion != nil {
		tope = uint64(c.s.topeDe(f.peticion))
	}
	if total > tope {
		c.rehusar(id, 413)
		return nil
	}
	if c.guardado+len(datos) > h2EnVuelo {
		c.rehusar(id, 503)
		return nil
	}
	f.cuerpo = append(f.cuerpo, datos...)
	c.guardado += len(datos)
	if fin {
		return c.completo(id, f)
	}
	f.entrada = c.reponer(id, f.entrada)
	return nil
}

func (c *conexionH2) reponer(id uint32, ventana int) int {
	if ventana >= h2Ventana/2 {
		return ventana
	}
	var carga [4]byte
	binary.BigEndian.PutUint32(carga[:], uint32(h2Ventana-ventana))
	c.escribirTrama(h2WindowUpdate, 0, id, carga[:])
	return h2Ventana
}

func (c *conexionH2) completo(id uint32, f *flujoH2) error {
	f.remoto = true
	f.limite = time.Time{}
	if f.hayDeclarado && uint64(len(f.cuerpo)) != f.declarado {
		return c.cortar(id, h2ErrProtocolo)
	}
	if f.rechazo != nil {
		c.rehusar(id, f.rechazo.estado)
		return nil
	}
	f.peticion.Cuerpo = f.cuerpo
	c.atenderFlujo(id, f)
	return nil
}

func (c *conexionH2) atenderFlujo(id uint32, f *flujoH2) {
	f.atendiendo = true
	p := f.peticion
	go func() {
		r := c.s.Responder(p)
		bloque, cuerpo := prepararH2(r, p.Metodo == "HEAD")
		c.hechas <- hechaH2{id: id, tamano: len(p.Cuerpo), bloque: bloque, cuerpo: cuerpo}
	}()
}

func (c *conexionH2) contestado(h hechaH2) error {
	f, ok := c.flujos[h.id]
	if !ok {
		return nil
	}
	f.atendiendo = false
	f.cuerpo = nil
	if len(h.cuerpo) > 0 && c.retenido > 0 && c.retenido+len(h.cuerpo) > h2EnVuelo {
		return falloH2{h2ErrCalma, "las respuestas en vuelo pasan del presupuesto de la conexión"}
	}
	c.enviarCabeceras(h.id, h.bloque, len(h.cuerpo) == 0)
	if len(h.cuerpo) == 0 {
		c.olvidar(h.id, false)
		return nil
	}
	f.respuesta = h.cuerpo
	f.desde = 0
	f.debe = min(len(h.cuerpo), avancePorPlazo)
	f.limite = time.Now().Add(c.s.plazos.Escritura)
	c.retenido += len(h.cuerpo)
	return nil
}

func (c *conexionH2) enviarCabeceras(id uint32, bloque []byte, fin bool) {
	if len(bloque) == 0 {
		var b byte = h2FinCabeceras
		if fin {
			b |= h2FinFlujo
		}
		c.escribirTrama(h2Headers, b, id, nil)
		return
	}
	for i := 0; i < len(bloque); i += h2Trama {
		finIdx := min(i+h2Trama, len(bloque))
		tipo := byte(h2Headers)
		if i > 0 {
			tipo = h2Continuation
		}
		var b byte
		if fin && i == 0 {
			b |= h2FinFlujo
		}
		if finIdx == len(bloque) {
			b |= h2FinCabeceras
		}
		c.escribirTrama(tipo, b, id, bloque[i:finIdx])
	}
}

func (c *conexionH2) rehusar(id uint32, estado int) {
	f, ok := c.flujos[id]
	if !ok {
		return
	}
	r := conCabeceras(Estado(estado, ""), c.s.cabeceras.para(false))
	c.enviarCabeceras(id, codificarHpack(camposH2(r)), true)
	if f.remoto {
		c.olvidar(id, false)
	} else {
		c.cancelar(id, h2ErrNinguno)
	}
}

func (c *conexionH2) cortar(id uint32, codigo uint32) error {
	c.cancelar(id, codigo)
	c.cortes++
	if c.cortes > h2Cortes {
		return falloH2{h2ErrCalma, "demasiados flujos cortados"}
	}
	return nil
}

func (c *conexionH2) cancelar(id uint32, codigo uint32) {
	var carga [4]byte
	binary.BigEndian.PutUint32(carga[:], codigo)
	c.escribirTrama(h2RstStream, 0, id, carga[:])
	c.olvidar(id, true)
}

func (c *conexionH2) olvidar(id uint32, nuestro bool) {
	if f, ok := c.flujos[id]; ok {
		delete(c.flujos, id)
		if f.respuesta != nil {
			c.retenido -= len(f.respuesta) - f.desde
		}
		if f.atendiendo {
			c.huerfanos++
		} else {
			c.guardado -= len(f.cuerpo)
		}
	}
	if _, ya := c.cerrados[id]; !ya {
		c.ordenCerr = append(c.ordenCerr, id)
		if len(c.ordenCerr) > h2Recuerdo {
			delete(c.cerrados, c.ordenCerr[0])
			c.ordenCerr = c.ordenCerr[1:]
		}
	}
	c.cerrados[id] = nuestro
}

func (c *conexionH2) repartir() {
	for c.ventana > 0 {
		movido := false
		for id, f := range c.flujos {
			if f.respuesta == nil || f.ventana <= 0 {
				continue
			}
			resta := len(f.respuesta) - f.desde
			n := int(min(int64(resta), min(f.ventana, min(c.ventana, h2Trama))))
			fin := n == resta
			var banderas byte
			if fin {
				banderas = h2FinFlujo
			}
			c.escribirTrama(h2Data, banderas, id, f.respuesta[f.desde:f.desde+n])
			f.desde += n
			f.ventana -= int64(n)
			c.ventana -= int64(n)
			c.retenido -= n
			c.control = 0
			movido = true
			if fin {
				c.olvidar(id, false)
			} else {
				f.debe -= n
				if f.debe <= 0 {
					f.debe = min(resta-n, avancePorPlazo)
					f.limite = time.Now().Add(c.s.plazos.Escritura)
				}
			}
			if c.ventana <= 0 {
				break
			}
		}
		if !movido {
			break
		}
	}
}

func prepararH2(r Respuesta, sinCuerpo bool) ([]byte, []byte) {
	sin := sinCuerpo || r.sinCuerpo()
	bloque := codificarHpack(camposH2(r))
	if sin {
		return bloque, nil
	}
	return bloque, r.Cuerpo
}

func camposH2(r Respuesta) []parHpack {
	out := []parHpack{
		{":status", strconv.Itoa(r.Estado)},
		{"date", time.Now().UTC().Format(http.TimeFormat)},
	}
	for _, par := range r.Cabeceras {
		nombre := strings.ToLower(par[0])
		if !deConexionH2[nombre] && nombre != "content-length" {
			out = append(out, parHpack{nombre, par[1]})
		}
	}
	if !r.sinCuerpo() {
		out = append(out, parHpack{"content-length", strconv.Itoa(len(r.Cuerpo))})
	}
	return out
}

func esNombreH2(s string) bool {
	if s == "" || !esToken(s) {
		return false
	}
	for i := range len(s) {
		if s[i] >= 'A' && s[i] <= 'Z' {
			return false
		}
	}
	return true
}

func validarCamposH2(campos []parHpack) (uint64, bool, bool) {
	pseudo := map[string]string{}
	normal := false
	var largos []string
	hosts := 0
	for _, p := range campos {
		if !valorLimpio(p.valor) || strings.HasPrefix(p.valor, " ") || strings.HasSuffix(p.valor, " ") || strings.HasPrefix(p.valor, "\t") || strings.HasSuffix(p.valor, "\t") {
			return 0, false, false
		}
		if strings.HasPrefix(p.nombre, ":") {
			if normal || pseudo[p.nombre] != "" || !pseudoH2[p.nombre] {
				return 0, false, false
			}
			pseudo[p.nombre] = p.valor
			continue
		}
		normal = true
		if !esNombreH2(p.nombre) || deConexionH2[p.nombre] {
			return 0, false, false
		}
		if p.nombre == "te" && strings.Trim(p.valor, " \t") != "trailers" {
			return 0, false, false
		}
		if p.nombre == "content-length" {
			largos = append(largos, p.valor)
		}
		if p.nombre == "host" {
			hosts++
		}
	}
	if pseudo[":method"] == "" || pseudo[":scheme"] == "" || pseudo[":path"] == "" || hosts > 1 {
		return 0, false, false
	}
	if len(largos) == 0 {
		return 0, false, true
	}
	var primero uint64
	for i, l := range largos {
		n, err := decimal(l)
		if err != nil {
			return 0, false, false
		}
		if i == 0 {
			primero = n
		} else if n != primero {
			return 0, false, false
		}
	}
	return primero, true, true
}

func peticionDeH2(campos []parHpack, cliente string) (*Peticion, *rechazo) {
	pseudo := map[string]string{}
	cabeceras := map[string]string{}
	var galletas []string
	var host string
	for _, p := range campos {
		if strings.HasPrefix(p.nombre, ":") {
			pseudo[p.nombre] = p.valor
		} else if p.nombre == "cookie" {
			galletas = append(galletas, p.valor)
		} else if p.nombre == "host" {
			host = p.valor
		} else if prev, ok := cabeceras[p.nombre]; ok {
			cabeceras[p.nombre] = prev + ", " + p.valor
		} else {
			cabeceras[p.nombre] = p.valor
		}
	}
	if len(galletas) > 0 {
		cabeceras["cookie"] = strings.Join(galletas, "; ")
	}
	if auth := pseudo[":authority"]; auth != "" {
		host = auth
	}
	if host != "" {
		cabeceras["host"] = host
	}
	verbo := pseudo[":method"]
	destino := pseudo[":path"]
	if !esToken(verbo) {
		return nil, &rechazo{400, "método mal formado"}
	}
	if !slices.Contains(metodos, verbo) {
		return nil, &rechazo{501, "método no implementado"}
	}
	if destino == "*" && verbo != "OPTIONS" {
		return nil, &rechazo{400, "destino * solo vale para OPTIONS"}
	}
	if destino != "*" && !strings.HasPrefix(destino, "/") {
		sin, ok := sinEsquema(destino)
		if !ok {
			return nil, &rechazo{400, "destino mal formado"}
		}
		destino = sin
	}
	return &Peticion{
		Metodo:    verbo,
		Destino:   destino,
		Version:   "HTTP/2",
		Cliente:   cliente,
		cabeceras: cabeceras,
	}, nil
}

func esPreambuloH2(r *bufio.Reader) bool {
	for n := 1; n <= len(preambuloH2); n++ {
		inicio, err := r.Peek(n)
		if err != nil {
			return false
		}
		if inicio[n-1] != preambuloH2[n-1] {
			return false
		}
	}
	r.Discard(len(preambuloH2))
	return true
}

func ascensoH2(p *Peticion) ([]byte, bool) {
	if p.Version != "HTTP/1.1" || len(p.Cuerpo) > h2Ventana {
		return nil, false
	}
	if !strings.EqualFold(p.Cabecera("upgrade"), "h2c") {
		return nil, false
	}
	if !tieneToken(p.Cabecera("connection"), "upgrade") || !tieneToken(p.Cabecera("connection"), "http2-settings") {
		return nil, false
	}
	ajuste := p.Cabecera("http2-settings")
	if ajuste == "" || len(ajuste)%4 == 1 {
		return nil, false
	}
	crudo, err := base64.RawURLEncoding.DecodeString(strings.TrimRight(ajuste, "="))
	if err != nil || len(crudo)%6 != 0 {
		return nil, false
	}
	return crudo, true
}

func ascendidaH2(p *Peticion) *Peticion {
	cab := map[string]string{}
	for k, v := range p.cabeceras {
		if !deConexionH2[k] && k != "http2-settings" {
			cab[k] = v
		}
	}
	return &Peticion{
		Metodo:    p.Metodo,
		Destino:   p.Destino,
		Version:   "HTTP/2",
		Cliente:   p.Cliente,
		Cuerpo:    p.Cuerpo,
		cabeceras: cab,
	}
}
