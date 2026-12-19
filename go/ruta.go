package cero

import (
	"fmt"
	"slices"
	"strings"
)

type clase int

const (
	literal clase = iota
	variable
	comodin
)

type segmento struct {
	clase clase
	texto string
}

type molde struct {
	crudo     string
	segmentos []segmento
}

func nuevoMolde(crudo string) (*molde, error) {
	if !strings.HasPrefix(crudo, "/") {
		return nil, fmt.Errorf("el patrón tiene que empezar por /: %q", crudo)
	}
	partes := trocear(crudo)
	p := &molde{crudo: crudo}
	vistas := map[string]bool{}
	for i, parte := range partes {
		switch {
		case parte == "*":
			if i != len(partes)-1 {
				return nil, fmt.Errorf("el comodín solo puede ir al final: %q", crudo)
			}
			p.segmentos = append(p.segmentos, segmento{comodin, "*"})
		case strings.HasPrefix(parte, "{") && strings.HasSuffix(parte, "}"):
			nombre := parte[1 : len(parte)-1]
			if nombre == "" || strings.ContainsAny(nombre, "{}*") {
				return nil, fmt.Errorf("variable mal formada: %q", crudo)
			}
			if vistas[nombre] {
				return nil, fmt.Errorf("variable repetida %q: %q", nombre, crudo)
			}
			vistas[nombre] = true
			p.segmentos = append(p.segmentos, segmento{variable, nombre})
		case strings.ContainsAny(parte, "{}*"):
			return nil, fmt.Errorf("variable sin cerrar o comodín suelto: %q", crudo)
		default:
			p.segmentos = append(p.segmentos, segmento{literal, parte})
		}
	}
	return p, nil
}

func (p *molde) String() string {
	return p.crudo
}

func (p *molde) casar(camino string) (map[string]string, bool) {
	partes := trocear(camino)
	variables := map[string]string{}
	for i, s := range p.segmentos {
		if s.clase == comodin {
			if i >= len(partes) {
				return nil, false
			}
			variables["*"] = strings.Join(partes[i:], "/")
			return variables, true
		}
		if i >= len(partes) {
			return nil, false
		}
		if s.clase == literal && partes[i] != s.texto {
			return nil, false
		}
		if s.clase == variable {
			variables[s.texto] = partes[i]
		}
	}
	return variables, len(partes) == len(p.segmentos)
}

func (p *molde) forma() string {
	var b strings.Builder
	for _, s := range p.segmentos {
		b.WriteByte('/')
		switch s.clase {
		case literal:
			b.WriteString(s.texto)
		case variable:
			b.WriteString("{}")
		default:
			b.WriteString("*")
		}
	}
	return b.String()
}

func masConcreto(a, b *molde) bool {
	for i := range min(len(a.segmentos), len(b.segmentos)) {
		if a.segmentos[i].clase != b.segmentos[i].clase {
			return a.segmentos[i].clase < b.segmentos[i].clase
		}
	}
	return len(a.segmentos) > len(b.segmentos)
}

func trocear(camino string) []string {
	return slices.DeleteFunc(strings.Split(camino, "/"), func(s string) bool { return s == "" })
}

type ruta struct {
	metodo string
	molde  *molde
	accion Accion
	aviso  bool
}

type enrutador struct {
	rutas []ruta
}

type resolucion struct {
	accion     Accion
	aviso      bool
	molde      *molde
	variables  map[string]string
	permitidos []string
}

func (r *enrutador) agregar(metodo, patron string, accion Accion) error {
	p, err := nuevoMolde(patron)
	if err != nil {
		return err
	}
	for _, otra := range r.rutas {
		if otra.metodo == metodo && otra.molde.forma() == p.forma() {
			return fmt.Errorf("ruta repetida: %s %s", metodo, patron)
		}
	}
	r.rutas = append(r.rutas, ruta{metodo: metodo, molde: p, accion: accion})
	return nil
}

func (r *enrutador) resolver(metodo, camino string) resolucion {
	var elegida *ruta
	var variables map[string]string
	verbos := map[string]bool{}
	for _, buscado := range verbosPara(metodo) {
		for i := range r.rutas {
			candidata := &r.rutas[i]
			v, casa := candidata.molde.casar(camino)
			if !casa {
				continue
			}
			verbos[candidata.metodo] = true
			if candidata.metodo == buscado && (elegida == nil || masConcreto(candidata.molde, elegida.molde)) {
				elegida, variables = candidata, v
			}
		}
		if elegida != nil {
			return resolucion{accion: elegida.accion, aviso: elegida.aviso, molde: elegida.molde, variables: variables}
		}
	}
	if verbos["GET"] {
		verbos["HEAD"] = true
	}
	permitidos := make([]string, 0, len(verbos))
	for v := range verbos {
		permitidos = append(permitidos, v)
	}
	slices.Sort(permitidos)
	return resolucion{permitidos: permitidos}
}

func verbosPara(metodo string) []string {
	if metodo == "HEAD" {
		return []string{"HEAD", "GET"}
	}
	return []string{metodo}
}
