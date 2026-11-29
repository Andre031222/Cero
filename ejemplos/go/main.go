package main

import cero "github.com/Andre031222/Cero/go"

func main() {
	cero.Servidor().
		Get("/", func(*cero.Peticion) any { return map[string]string{"hola": "mundo"} }).
		Get("/saludo/{nombre}", func(p *cero.Peticion) any {
			return map[string]string{"saludo": "hola, " + p.Variable("nombre")}
		}).
		Post("/eco", func(p *cero.Peticion) any { return cero.JSON[any](p) }).
		Escuchar()
}
