package cero

import (
	"errors"
	"strings"
	"testing"
)

var errDominio = errors.New("recurso bloqueado")

func TestRUT_014_RUT_015_VariablesConTipo(t *testing.T) {
	s := Servidor().
		Get("/n/{id}", func(p *Peticion) any { return map[string]int{"id": p.VariableEntero("id")} }).
		Get("/p/{precio}", func(p *Peticion) any { return map[string]float64{"precio": p.VariableNumero("precio")} }).
		Get("/b/{activo}", func(p *Peticion) any { return map[string]bool{"activo": p.VariableBool("activo")} })

	igual(t, pedirCliente(s, "GET", "/n/42", "").Estado, 200, "entero válido")
	igual(t, pedirCliente(s, "GET", "/n/abc", "").Estado, 400, "entero inválido da 400")
	igual(t, pedirCliente(s, "GET", "/p/3.5", "").Estado, 200, "número válido")
	igual(t, pedirCliente(s, "GET", "/p/mal", "").Estado, 400, "número inválido da 400")
	igual(t, pedirCliente(s, "GET", "/b/true", "").Estado, 200, "bool válido")
	igual(t, pedirCliente(s, "GET", "/b/talvez", "").Estado, 400, "bool inválido da 400")
}

func TestRUT_016_ConsultaConDefectoDistingueAusenteDeVacia(t *testing.T) {
	s := Servidor().Get("/buscar", func(p *Peticion) any {
		return "[" + p.ConsultaO("q", "todo") + "]"
	})
	igual(t, string(pedirCliente(s, "GET", "/buscar", "").Cuerpo), "[todo]", "ausente usa defecto")
	igual(t, string(pedirCliente(s, "GET", "/buscar?q=", "").Cuerpo), "[]", "vacía conserva cadena vacía")
	igual(t, string(pedirCliente(s, "GET", "/buscar?q=cero", "").Cuerpo), "[cero]", "presente")
}

func TestRUT_018_CabeceraAusenteSinFallo(t *testing.T) {
	s := Servidor().Get("/cab", func(p *Peticion) any {
		return "[" + p.Cabecera("x-opcional") + "]"
	})
	r := pedirCliente(s, "GET", "/cab", "")
	igual(t, r.Estado, 200, "estado")
	igual(t, string(r.Cuerpo), "[]", "sin valor")
}

func TestRUT_022_DescargaSaneaElNombre(t *testing.T) {
	s := Servidor().Get("/bajar", func(*Peticion) any {
		return Descarga([]byte("hola"), "../../etc/passwd\r\nSet-Cookie: x=1", "text/plain")
	})
	r := pedirCliente(s, "GET", "/bajar", "")
	igual(t, r.Estado, 200, "estado")
	igual(t, string(r.Cuerpo), "hola", "cuerpo íntegro")
	disp := cabeceraDe(r, "Content-Disposition")
	if !strings.HasPrefix(disp, `attachment; filename="`) || strings.Contains(disp, "\r") || strings.Contains(disp, "\n") || strings.Contains(disp, "..") {
		t.Fatalf("Content-Disposition inseguro: %q", disp)
	}
}

func TestRUT_027_ManejadorDeErrorDeclarado(t *testing.T) {
	s := Servidor().
		AlFallar(func(_ *Peticion, err error) Respuesta {
			if errors.Is(err, errDominio) {
				return Estado(423, "bloqueado por dominio")
			}
			return Estado(500, "otro fallo")
		}).
		Get("/dom", func(*Peticion) any { return errDominio }).
		Get("/pan", func(*Peticion) any { panic(errDominio) })
	r := pedirCliente(s, "GET", "/dom", "")
	igual(t, r.Estado, 423, "estado")
	igual(t, string(r.Cuerpo), "bloqueado por dominio", "cuerpo")
	igual(t, pedirCliente(s, "GET", "/pan", "").Estado, 423, "pánico con error también")
}

func TestRUT_028_RUT_029_MiddlewareEnOrdenYEn404(t *testing.T) {
	var orden []string
	s := Servidor().
		Usar(func(p *Peticion, sig func() Respuesta) Respuesta {
			orden = append(orden, "1-antes")
			r := sig().Con("X-Uno", "1")
			orden = append(orden, "1-despues")
			return r
		}).
		Usar(func(p *Peticion, sig func() Respuesta) Respuesta {
			orden = append(orden, "2-antes")
			r := sig().Con("X-Dos", "2")
			orden = append(orden, "2-despues")
			return r
		}).
		Get("/ok", func(*Peticion) any {
			orden = append(orden, "accion")
			return "ok"
		})
	pedirCliente(s, "GET", "/ok", "")
	igual(t, strings.Join(orden, ","), "1-antes,2-antes,accion,2-despues,1-despues", "orden")
	r := pedirCliente(s, "GET", "/no-existe", "")
	igual(t, r.Estado, 404, "404")
	igual(t, cabeceraDe(r, "X-Uno"), "1", "medio 1 en 404")
	igual(t, cabeceraDe(r, "X-Dos"), "2", "medio 2 en 404")
}

func TestRUT_030_RUT_031_PorDefectoNoAltera405(t *testing.T) {
	s := Servidor().
		Usar(func(_ *Peticion, sig func() Respuesta) Respuesta {
			return sig().Con("X-Medio", "ok")
		}).
		Get("/solo-get", func(*Peticion) any { return "get" }).
		PorDefecto(func(*Peticion) any { return Estado(200, "defecto") })

	r := pedirCliente(s, "GET", "/cualquier-cosa", "")
	igual(t, r.Estado, 200, "fallback estado")
	igual(t, string(r.Cuerpo), "defecto", "fallback cuerpo")
	igual(t, cabeceraDe(r, "X-Medio"), "ok", "middleware corre en fallback")

	r = pedirCliente(s, "POST", "/solo-get", "")
	igual(t, r.Estado, 405, "405 se conserva con fallback")
}
