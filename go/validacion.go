package cero

import (
	"encoding/json"
	"fmt"
	"math"
	"mime"
	"regexp"
	"strings"
)

type Campo struct {
	Tipo      string
	Requerido bool
	Minimo    *float64
	Maximo    *float64
	Patron    *regexp.Regexp
}

func (c Campo) motivo(valor any) string {
	tipo := c.Tipo
	if tipo == "" {
		tipo = "texto"
	}
	if valor == nil {
		if c.Requerido {
			return "es obligatorio"
		}
		return ""
	}
	if s, ok := valor.(string); ok && tipo == "texto" && strings.TrimSpace(s) == "" {
		if c.Requerido {
			return "es obligatorio"
		}
		return ""
	}
	var medida float64
	var unidad string
	switch tipo {
	case "texto":
		s, ok := valor.(string)
		if !ok {
			return "debe ser texto"
		}
		medida = float64(len([]rune(s)))
		unidad = " caracteres"
		if c.Patron != nil && !c.Patron.MatchString(s) {
			return "no tiene el formato esperado"
		}
	case "entero":
		n, ok := comoNumero(valor)
		if !ok || math.Trunc(n) != n {
			return "debe ser un entero"
		}
		medida = n
	case "numero":
		n, ok := comoNumero(valor)
		if !ok {
			return "debe ser un número"
		}
		medida = n
	case "bool":
		if _, ok := valor.(bool); !ok {
			return "debe ser verdadero o falso"
		}
		return ""
	case "lista":
		if _, ok := valor.([]any); !ok {
			return "debe ser una lista"
		}
		return ""
	case "objeto":
		if _, ok := valor.(map[string]any); !ok {
			return "debe ser un objeto"
		}
		return ""
	default:
		return "tipo no reconocido"
	}
	if c.Minimo != nil && medida < *c.Minimo {
		if unidad != "" {
			return fmt.Sprintf("debe tener al menos %g%s", *c.Minimo, unidad)
		}
		return fmt.Sprintf("debe ser al menos %g", *c.Minimo)
	}
	if c.Maximo != nil && medida > *c.Maximo {
		if unidad != "" {
			return fmt.Sprintf("debe tener como mucho %g%s", *c.Maximo, unidad)
		}
		return fmt.Sprintf("debe ser como mucho %g", *c.Maximo)
	}
	return ""
}

func comoNumero(valor any) (float64, bool) {
	switch v := valor.(type) {
	case json.Number:
		n, err := v.Float64()
		return n, err == nil && !math.IsNaN(n) && !math.IsInf(n, 0)
	case float64:
		return v, !math.IsNaN(v) && !math.IsInf(v, 0)
	case int:
		return float64(v), true
	default:
		return 0, false
	}
}

func Validado(esquema map[string]Campo, accion func(*Peticion, map[string]any) any) Accion {
	return func(p *Peticion) any {
		tipo, _, _ := mime.ParseMediaType(p.Cabecera("content-type"))
		if tipo != "application/json" {
			return Estado(415, "el cuerpo debe ser application/json")
		}
		crudo := JSON[any](p)
		datos, ok := crudo.(map[string]any)
		if !ok {
			return Estado(422, map[string]any{"error": "el cuerpo debe ser un objeto JSON", "campos": map[string]string{}})
		}
		campos := map[string]string{}
		for nombre, regla := range esquema {
			if motivo := regla.motivo(datos[nombre]); motivo != "" {
				campos[nombre] = motivo
			}
		}
		for nombre := range datos {
			if _, definido := esquema[nombre]; !definido {
				campos[nombre] = "no se admite"
			}
		}
		if len(campos) > 0 {
			return Estado(422, map[string]any{"error": "el cuerpo no es válido", "campos": campos})
		}
		return accion(p, datos)
	}
}
