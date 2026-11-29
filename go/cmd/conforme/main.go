package main

import (
	"bytes"
	"fmt"
	"os"
	"strconv"
	"time"

	cero "github.com/Andre031222/Cero/go"
)

func eco(p *cero.Peticion) any {
	return p.Cuerpo
}

func repetido(octetos int) cero.Accion {
	cuerpo := bytes.Repeat([]byte("x"), octetos)
	return func(*cero.Peticion) any { return cuerpo }
}

func main() {
	puerto := "8777"
	if len(os.Args) > 1 {
		puerto = os.Args[1]
	}
	os.Setenv("PUERTO", puerto)
	plazos := cero.PlazosPorDefecto()
	if len(os.Args) > 2 {
		ms, err := strconv.Atoi(os.Args[2])
		if err != nil {
			fmt.Fprintln(os.Stderr, "cero no arranca: el plazo va en milisegundos")
			os.Exit(2)
		}
		plazo := time.Duration(ms) * time.Millisecond
		plazos = cero.Plazos{SinAvance: plazo, Escritura: plazo, Inactividad: 2 * plazo, Cuerpo: 2 * plazo}
	}
	cero.Servidor().
		Get("/", func(*cero.Peticion) any { return "cero, conforme\n" }).
		Get("/eco", eco).
		Post("/eco", eco).
		Get("/grande", repetido(1<<20)).
		Get("/descarga", repetido(32<<20)).
		ConPlazos(plazos).
		Escuchar()
}
