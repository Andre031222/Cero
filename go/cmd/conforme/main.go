package main

import (
	"bytes"
	"fmt"
	"os"
	"strconv"
	"sync/atomic"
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

var avisos, cobros atomic.Int64

type evento struct {
	ID     string  `json:"id"`
	Tipo   string  `json:"tipo"`
	Espera float64 `json:"espera"`
}

func recibir(p *cero.Peticion) any {
	e := cero.JSON[evento](p)
	time.Sleep(time.Duration(e.Espera) * time.Millisecond)
	if e.Tipo == "falla" {
		return fmt.Errorf("el aviso %s falla a propósito", e.ID)
	}
	avisos.Add(1)
	return map[string]string{"id": e.ID}
}

func cuenta(*cero.Peticion) any {
	return map[string]int64{"avisos": avisos.Load(), "cobros": cobros.Load()}
}

func main() {
	if len(os.Args) > 1 {
		os.Setenv("PUERTO", os.Args[1])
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
	cero.Servidor().
		Get("/", func(*cero.Peticion) any { return "cero, conforme\n" }).
		Get("/eco", eco).
		Post("/eco", eco).
		Get("/grande", repetido(1<<20)).
		Get("/descarga", repetido(32<<20)).
		Aviso("/pagos/aviso", "cero-conformidad-pagos-no-es-un-secreto", recibir).
		Get("/pagos/cuenta", cuenta).
		ConPlazos(plazos).
		Escuchar()
}
