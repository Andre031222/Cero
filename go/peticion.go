package cero

import (
	"bufio"
	"bytes"
	"encoding/json"
	"errors"
	"io"
	"net/url"
	"slices"
	"strconv"
	"strings"
)

const (
	maxLinea     = 8 << 10
	maxCabeceras = 100
)

var metodos = []string{"GET", "HEAD", "POST", "PUT", "DELETE", "OPTIONS", "PATCH", "TRACE"}

type Peticion struct {
	Metodo    string
	Destino   string
	Version   string
	Cuerpo    []byte
	Cliente   string
	cabeceras map[string]string
	repetidas map[string]bool
	variables map[string]string
}

func (p *Peticion) Cabecera(nombre string) string {
	return p.cabeceras[strings.ToLower(nombre)]
}

func (p *Peticion) Variable(nombre string) string {
	return p.variables[nombre]
}

func (p *Peticion) Camino() string {
	camino, _, _ := strings.Cut(p.Destino, "?")
	if resto, ok := sinEsquema(camino); ok {
		if i := strings.IndexByte(resto, '/'); i >= 0 {
			return resto[i:]
		}
		return "/"
	}
	return camino
}

func sinEsquema(destino string) (string, bool) {
	for _, esquema := range []string{"http://", "https://"} {
		if len(destino) >= len(esquema) && strings.EqualFold(destino[:len(esquema)], esquema) {
			return destino[len(esquema):], true
		}
	}
	return "", false
}

func (p *Peticion) Consulta(nombre string) string {
	_, consulta, _ := strings.Cut(p.Destino, "?")
	valores, _ := url.ParseQuery(consulta)
	return valores.Get(nombre)
}

type crudo []byte

var ErrJSON = Falla(400, "el cuerpo no es JSON válido")

func JSON[T any](p *Peticion) T {
	var v T
	d := json.NewDecoder(bytes.NewReader(p.Cuerpo))
	d.UseNumber()
	if d.Decode(&v) != nil || d.Decode(new(any)) != io.EOF {
		panic(ErrJSON)
	}
	if libre, ok := any(&v).(*any); ok {
		if _, texto := (*libre).(string); texto || *libre == nil {
			*libre = crudo(bytes.TrimSpace(p.Cuerpo))
		}
	}
	return v
}

type rechazo struct {
	estado int
	motivo string
}

func (r *rechazo) Error() string {
	return r.motivo
}

func mal(motivo string) error {
	return &rechazo{400, motivo}
}

type lectura struct {
	r         *bufio.Reader
	maxCuerpo int
	topeDe    func(*Peticion) int
	tope      int
	antes     func(*Peticion) error
}

func (l *lectura) peticion() (*Peticion, error) {
	inicial, err := l.linea()
	if err == nil && inicial == "" {
		inicial, err = l.linea()
	}
	if err != nil {
		return nil, err
	}
	p, err := partirInicial(inicial)
	if err != nil {
		return nil, err
	}
	if p.cabeceras, p.repetidas, err = l.cabeceras(); err != nil {
		return nil, err
	}
	host, hay := p.cabeceras["host"]
	if !hay && p.Version == "HTTP/1.1" {
		return nil, mal("HTTP/1.1 sin Host")
	}
	if strings.ContainsAny(host, " \t/\\?#@,") {
		return nil, mal("Host inválido")
	}
	l.tope = 0
	if l.topeDe != nil {
		l.tope = l.topeDe(p)
	}
	if p.Cuerpo, err = l.cuerpo(p); err != nil {
		return nil, err
	}
	return p, nil
}

func (l *lectura) linea() (string, error) {
	linea, err := l.cruda()
	return string(linea), err
}

func (l *lectura) cruda() ([]byte, error) {
	crudo, err := l.r.ReadSlice('\n')
	if errors.Is(err, bufio.ErrBufferFull) || len(crudo) > maxLinea+2 {
		return nil, &rechazo{431, "línea demasiado larga"}
	}
	if err != nil {
		return nil, err
	}
	if len(crudo) < 2 || crudo[len(crudo)-2] != '\r' {
		return nil, mal("la línea no termina en CRLF")
	}
	linea := crudo[:len(crudo)-2]
	if bytes.IndexByte(linea, '\r') >= 0 {
		return nil, mal("CR suelto dentro de la línea")
	}
	return linea, nil
}

func partirInicial(linea string) (*Peticion, error) {
	partes := strings.Split(linea, " ")
	if len(partes) != 3 || partes[0] == "" || partes[1] == "" || partes[2] == "" {
		return nil, mal("la línea inicial no tiene tres partes")
	}
	metodo, destino, version := partes[0], partes[1], partes[2]
	if !esToken(metodo) {
		return nil, mal("el método no es un token")
	}
	if !slices.Contains(metodos, metodo) {
		return nil, &rechazo{501, "método no implementado"}
	}
	switch {
	case version == "HTTP/1.1" || version == "HTTP/1.0":
	case len(version) == 8 && strings.HasPrefix(version, "HTTP/") && esDigito(version[5]) && version[6] == '.' && esDigito(version[7]):
		return nil, &rechazo{505, "versión no soportada"}
	default:
		return nil, mal("la versión no tiene la forma HTTP/x.y")
	}
	for i := range len(destino) {
		if destino[i] <= ' ' || destino[i] == 0x7f {
			return nil, mal("destino con bytes de control")
		}
	}
	_, absoluto := sinEsquema(destino)
	if !strings.HasPrefix(destino, "/") && !absoluto && !(destino == "*" && metodo == "OPTIONS") {
		return nil, mal("destino que no es origin-form, absolute-form ni asterisk-form")
	}
	return &Peticion{Metodo: metodo, Destino: destino, Version: version}, nil
}

func (l *lectura) cabeceras() (map[string]string, map[string]bool, error) {
	cabeceras := map[string]string{}
	repetidas := map[string]bool{}
	for vistas := 0; ; vistas++ {
		linea, err := l.linea()
		if err != nil {
			return nil, nil, err
		}
		if linea == "" {
			return cabeceras, repetidas, nil
		}
		if vistas >= maxCabeceras {
			return nil, nil, &rechazo{431, "demasiadas cabeceras"}
		}
		clave, valor, err := campo(linea)
		if err != nil {
			return nil, nil, err
		}
		previo, repetida := cabeceras[clave]
		if repetida {
			repetidas[clave] = true
		}
		switch {
		case !repetida:
			cabeceras[clave] = valor
		case clave == "host":
			return nil, nil, mal("Host repetido")
		case clave == "content-length":
			if previo != valor {
				return nil, nil, mal("Content-Length repetido con otro valor")
			}
		case clave == "cookie":
			cabeceras[clave] = previo + "; " + valor
		default:
			cabeceras[clave] = previo + ", " + valor
		}
	}
}

func campo(linea string) (string, string, error) {
	if linea[0] == ' ' || linea[0] == '\t' {
		return "", "", mal("cabecera plegada")
	}
	nombre, valor, ok := strings.Cut(linea, ":")
	if !ok || !esToken(nombre) {
		return "", "", mal("nombre de cabecera fuera del token")
	}
	if !valorLimpio(valor) {
		return "", "", mal("byte de control en el valor")
	}
	return strings.ToLower(nombre), strings.Trim(valor, " \t"), nil
}

func valorLimpio[T string | []byte](valor T) bool {
	for i := range len(valor) {
		if c := valor[i]; c < ' ' && c != '\t' || c == 0x7f {
			return false
		}
	}
	return true
}

func (l *lectura) cuerpo(p *Peticion) ([]byte, error) {
	te, conTE := p.cabeceras["transfer-encoding"]
	cl, conCL := p.cabeceras["content-length"]
	if conTE && conCL {
		return nil, mal("Content-Length y Transfer-Encoding juntos")
	}
	if conTE {
		var codificaciones []string
		for c := range strings.SplitSeq(strings.ToLower(te), ",") {
			if c = strings.Trim(c, " \t"); c != "" {
				codificaciones = append(codificaciones, c)
			}
		}
		if len(codificaciones) == 0 || codificaciones[len(codificaciones)-1] != "chunked" || slices.Index(codificaciones, "chunked") != len(codificaciones)-1 {
			return nil, mal("chunked tiene que ser la última codificación, y una sola vez")
		}
		if len(codificaciones) > 1 {
			return nil, &rechazo{501, "codificación de transferencia no implementada"}
		}
		if err := l.seguir(p); err != nil {
			return nil, err
		}
		return l.porTrozos()
	}
	if !conCL {
		return nil, nil
	}
	largo, err := decimal(cl)
	if err != nil {
		return nil, err
	}
	if largo > uint64(l.limite()) {
		return nil, &rechazo{413, "el cuerpo pasa del tope"}
	}
	if largo == 0 {
		return nil, nil
	}
	if err := l.seguir(p); err != nil {
		return nil, err
	}
	var cuerpo bytes.Buffer
	if err := l.copiar(&cuerpo, largo); err != nil {
		return nil, err
	}
	return cuerpo.Bytes(), nil
}

func (l *lectura) copiar(cuerpo *bytes.Buffer, octetos uint64) error {
	for octetos > 0 {
		if l.r.Buffered() == 0 {
			if _, err := l.r.Peek(1); err != nil {
				if err == io.EOF {
					return io.ErrUnexpectedEOF
				}
				return err
			}
		}
		trozo, _ := l.r.Peek(int(min(octetos, uint64(l.r.Buffered()))))
		cuerpo.Write(trozo)
		l.r.Discard(len(trozo))
		octetos -= uint64(len(trozo))
	}
	return nil
}

func (l *lectura) limite() int {
	if l.tope > 0 {
		return min(l.tope, l.maxCuerpo)
	}
	return l.maxCuerpo
}

func (l *lectura) seguir(p *Peticion) error {
	if l.antes == nil {
		return nil
	}
	return l.antes(p)
}

func (l *lectura) porTrozos() ([]byte, error) {
	var cuerpo bytes.Buffer
	for {
		linea, err := l.cruda()
		if err != nil {
			return nil, err
		}
		if i := bytes.IndexByte(linea, ';'); i >= 0 {
			if !valorLimpio(linea[i:]) {
				return nil, mal("byte de control en la extensión del trozo")
			}
			linea = linea[:i]
		}
		n, ok := hexadecimal(bytes.TrimRight(linea, " \t"))
		if !ok {
			return nil, mal("tamaño de trozo inválido")
		}
		if n > uint64(l.limite()-cuerpo.Len()) {
			return nil, &rechazo{413, "el cuerpo pasa del tope"}
		}
		if n == 0 {
			return cuerpo.Bytes(), l.remolques()
		}
		if err := l.copiar(&cuerpo, n); err != nil {
			return nil, err
		}
		if fin, err := l.cruda(); err != nil || len(fin) > 0 {
			return nil, mal("falta el CRLF tras el trozo")
		}
	}
}

func (l *lectura) remolques() error {
	for vistos := 0; ; vistos++ {
		linea, err := l.linea()
		if err != nil {
			return err
		}
		if linea == "" {
			return nil
		}
		if vistos >= maxCabeceras {
			return &rechazo{431, "demasiados remolques"}
		}
		if _, _, err := campo(linea); err != nil {
			return err
		}
	}
}

func decimal(texto string) (uint64, error) {
	if texto == "" || len(texto) > 19 {
		return 0, mal("Content-Length inválido")
	}
	for i := range len(texto) {
		if !esDigito(texto[i]) {
			return 0, mal("Content-Length inválido")
		}
	}
	return strconv.ParseUint(texto, 10, 64)
}

func hexadecimal(texto []byte) (uint64, bool) {
	if len(texto) == 0 || len(texto) > 16 {
		return 0, false
	}
	var n uint64
	for _, c := range texto {
		switch {
		case esDigito(c):
			n = n<<4 | uint64(c-'0')
		case c >= 'a' && c <= 'f':
			n = n<<4 | uint64(c-'a'+10)
		case c >= 'A' && c <= 'F':
			n = n<<4 | uint64(c-'A'+10)
		default:
			return 0, false
		}
	}
	return n, true
}

func esDigito(c byte) bool {
	return c >= '0' && c <= '9'
}

func esToken(s string) bool {
	if s == "" {
		return false
	}
	for i := range len(s) {
		c := s[i]
		if !(c >= 'a' && c <= 'z' || c >= 'A' && c <= 'Z' || esDigito(c) || strings.IndexByte("!#$%&'*+-.^_`|~", c) >= 0) {
			return false
		}
	}
	return true
}
