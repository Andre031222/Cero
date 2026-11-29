package cero

import (
	"encoding/json"
	"fmt"
	"slices"
	"strconv"
	"strings"
)

const (
	tipoTexto   = "text/plain; charset=utf-8"
	tipoJSON    = "application/json"
	tipoOctetos = "application/octet-stream"
)

var deEncuadre = []string{"content-length", "transfer-encoding", "connection"}

type Respuesta struct {
	Estado    int
	Tipo      string
	Cuerpo    []byte
	Cabeceras [][2]string
}

func Estado(estado int, cuerpo any) Respuesta {
	r := comoRespuesta(cuerpo)
	r.Estado = estado
	return r
}

func comoRespuesta(v any) Respuesta {
	switch v := v.(type) {
	case nil:
		return Respuesta{Estado: 204}
	case Respuesta:
		return v
	case *Respuesta:
		if v == nil {
			return Respuesta{Estado: 204}
		}
		return *v
	case crudo:
		return Respuesta{Estado: 200, Tipo: tipoJSON, Cuerpo: v}
	case error:
		return Respuesta{Estado: 500, Tipo: tipoTexto, Cuerpo: []byte(v.Error())}
	case string:
		return Respuesta{Estado: 200, Tipo: tipoTexto, Cuerpo: []byte(v)}
	case []byte:
		return Respuesta{Estado: 200, Tipo: tipoOctetos, Cuerpo: v}
	}
	cuerpo, err := json.Marshal(v)
	if err != nil {
		return Respuesta{Estado: 500, Tipo: tipoTexto, Cuerpo: []byte("la respuesta no se pudo serializar a JSON")}
	}
	return Respuesta{Estado: 200, Tipo: tipoJSON, Cuerpo: cuerpo}
}

func (r Respuesta) Con(nombre, valor string) Respuesta {
	if strings.EqualFold(nombre, "content-type") {
		r.Tipo = valor
		return r
	}
	r.Cabeceras = append(append([][2]string{}, r.Cabeceras...), [2]string{nombre, valor})
	return r
}

type fallo struct {
	estado  int
	mensaje string
}

func (f *fallo) Error() string {
	return fmt.Sprintf("%d %s", f.estado, f.mensaje)
}

func Falla(estado int, mensaje string) error {
	return &fallo{estado, mensaje}
}

func (r Respuesta) cabeza(cerrar bool) ([]byte, bool) {
	if r.Estado < 200 || r.Estado > 599 || !valorLimpio(r.Tipo) {
		return nil, false
	}
	var b strings.Builder
	b.WriteString("HTTP/1.1 ")
	b.WriteString(strconv.Itoa(r.Estado))
	b.WriteByte(' ')
	b.WriteString(razon(r.Estado))
	b.WriteString("\r\n")
	if !r.sinCuerpo() {
		b.WriteString("Content-Length: ")
		b.WriteString(strconv.Itoa(len(r.Cuerpo)))
		b.WriteString("\r\n")
		if r.Tipo != "" {
			b.WriteString("Content-Type: ")
			b.WriteString(r.Tipo)
			b.WriteString("\r\n")
		}
	}
	for _, c := range r.Cabeceras {
		if !esToken(c[0]) || !valorLimpio(c[1]) || slices.Contains(deEncuadre, strings.ToLower(c[0])) {
			return nil, false
		}
		b.WriteString(c[0])
		b.WriteString(": ")
		b.WriteString(c[1])
		b.WriteString("\r\n")
	}
	if cerrar {
		b.WriteString("Connection: close\r\n")
	}
	b.WriteString("\r\n")
	return []byte(b.String()), true
}

func (r Respuesta) sinCuerpo() bool {
	return r.Estado == 204 || r.Estado == 304
}

func razon(estado int) string {
	switch estado {
	case 100:
		return "Continue"
	case 200:
		return "OK"
	case 201:
		return "Created"
	case 204:
		return "No Content"
	case 302:
		return "Found"
	case 304:
		return "Not Modified"
	case 400:
		return "Bad Request"
	case 401:
		return "Unauthorized"
	case 403:
		return "Forbidden"
	case 404:
		return "Not Found"
	case 405:
		return "Method Not Allowed"
	case 408:
		return "Request Timeout"
	case 413:
		return "Content Too Large"
	case 422:
		return "Unprocessable Content"
	case 429:
		return "Too Many Requests"
	case 431:
		return "Request Header Fields Too Large"
	case 500:
		return "Internal Server Error"
	case 501:
		return "Not Implemented"
	case 503:
		return "Service Unavailable"
	case 505:
		return "HTTP Version Not Supported"
	}
	return ""
}
