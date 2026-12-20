package cero

import (
	"slices"
	"strconv"
	"strings"
)

type OpcionesCors struct {
	Origenes     []string
	Credenciales bool
	Metodos      []string
	Cabeceras    []string
	MaxAge       int
}

type cors struct {
	origenes     map[string]struct{}
	todos        bool
	credenciales bool
	metodos      []string
	cabeceras    []string
	maxAge       int
}

func nuevoCors(o OpcionesCors) (*cors, string) {
	c := &cors{
		origenes:     map[string]struct{}{},
		credenciales: o.Credenciales,
		metodos:      o.Metodos,
		cabeceras:    o.Cabeceras,
		maxAge:       o.MaxAge,
	}
	for _, origen := range o.Origenes {
		if origen == "*" {
			c.todos = true
		}
		c.origenes[origen] = struct{}{}
	}
	if c.credenciales && c.todos {
		return nil, "CORS con credenciales necesita una lista de orígenes, no el comodín"
	}
	if len(c.metodos) == 0 {
		c.metodos = []string{"GET", "HEAD", "POST", "PUT", "PATCH", "DELETE"}
	}
	if len(c.cabeceras) == 0 {
		c.cabeceras = []string{"Content-Type", "X-CSRF-Token"}
	}
	if c.maxAge == 0 {
		c.maxAge = 600
	}
	return c, ""
}

func (c *cors) admite(metodo, pedidas string) bool {
	if !slices.Contains(c.metodos, metodo) {
		return false
	}
	for parte := range strings.SplitSeq(pedidas, ",") {
		nombre := strings.TrimSpace(parte)
		if nombre == "" {
			continue
		}
		ok := false
		for _, permitida := range c.cabeceras {
			if strings.EqualFold(permitida, nombre) {
				ok = true
				break
			}
		}
		if !ok {
			return false
		}
	}
	return true
}

func (c *cors) decidir(verbo, origen, metodoPedido, cabecerasPedidas string) (int, [][2]string) {
	extra := [][2]string{{"Vary", "Origin"}}
	preflight := verbo == "OPTIONS" && origen != "" && metodoPedido != ""
	if origen == "" {
		return 0, extra
	}
	_, listado := c.origenes[origen]
	if !c.todos && !listado {
		if preflight {
			return 403, extra
		}
		return 0, extra
	}
	if preflight && !c.admite(metodoPedido, cabecerasPedidas) {
		return 403, extra
	}
	permitido := origen
	if c.todos {
		permitido = "*"
	}
	extra = append(extra, [2]string{"Access-Control-Allow-Origin", permitido})
	if c.credenciales {
		extra = append(extra, [2]string{"Access-Control-Allow-Credentials", "true"})
	}
	if !preflight {
		return 0, extra
	}
	extra = append(extra,
		[2]string{"Access-Control-Allow-Methods", strings.Join(c.metodos, ", ")},
		[2]string{"Access-Control-Allow-Headers", strings.Join(c.cabeceras, ", ")},
		[2]string{"Access-Control-Max-Age", strconv.Itoa(c.maxAge)},
	)
	return 204, extra
}
