package main

import (
	"bytes"
	"fmt"
	"os"
	"strconv"
	"time"

	cero "github.com/Andre031222/Cero/go"
)

func eco(p *cero.Peticion) (cero.Respuesta, error) {
	r := cero.Texto("")
	r.Cuerpo = p.Cuerpo
	return r, nil
}

func repetido(octetos int) cero.Accion {
	cuerpo := bytes.Repeat([]byte("x"), octetos)
	return func(*cero.Peticion) (cero.Respuesta, error) {
		r := cero.Texto("")
		r.Cuerpo = cuerpo
		return r, nil
	}
}

func main() {
	puerto := 8777
	if len(os.Args) > 1 {
		puerto, _ = strconv.Atoi(os.Args[1])
	}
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
	err := cero.Nuevo().
		Get("/", func(*cero.Peticion) (cero.Respuesta, error) { return cero.Texto("cero, conforme\n"), nil }).
		Get("/eco", eco).
		Post("/eco", eco).
		Get("/grande", repetido(1<<20)).
		Get("/descarga", repetido(32<<20)).
		ConPlazos(plazos).
		Escuchar(puerto)
	fmt.Fprintln(os.Stderr, "cero no arranca:", err)
	os.Exit(2)
}
