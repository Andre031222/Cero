package main

import (
	"bytes"
	"errors"
	"fmt"
	"math"
	"os"
	"strconv"
	"strings"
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

type pedido struct {
	Monto           float64 `json:"monto"`
	Espera          float64 `json:"espera"`
	Falla           bool    `json:"falla"`
	Irrepresentable bool    `json:"irrepresentable"`
	Relleno         int     `json:"relleno"`
}

func cobrar(p *cero.Peticion) any {
	d := cero.JSON[pedido](p)
	n := cobros.Add(1)
	time.Sleep(time.Duration(d.Espera) * time.Millisecond)
	if d.Falla {
		return errors.New("el cobro falla a propósito")
	}
	if d.Irrepresentable {
		return map[string]float64{"cobro": math.NaN()}
	}
	r := map[string]any{"cobro": n, "monto": d.Monto}
	if d.Relleno > 0 {
		r["relleno"] = strings.Repeat("a", d.Relleno)
	}
	return r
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
	app := cero.Servidor().
		Get("/", func(*cero.Peticion) any { return "cero, conforme\n" }).
		Get("/eco", eco).
		Post("/eco", eco).
		Post("/cabecera", func(p *cero.Peticion) any { return cero.Estado(200, "ok").Con("X-Valor", string(p.Cuerpo)) }).
		Get("/grande", repetido(1<<20)).
		Get("/descarga", repetido(32<<20)).
		Aviso("/pagos/aviso", "cero-conformidad-pagos-no-es-un-secreto", recibir).
		Post("/pagos/cobro", cobrar).
		Get("/pagos/cuenta", cuenta).
		Post("/pagos/protegido", cobrar).
		Usar(func(p *cero.Peticion, siguiente func() cero.Respuesta) cero.Respuesta {
			if p.Camino() == "/pagos/protegido" {
				p.TokenCsrf()
			}
			return siguiente()
		}).
		Csrf("/eco", "/cabecera", "/pagos/cobro").
		Idempotente().
		ConPlazos(plazos)
	if texto, puesto := os.LookupEnv("CERO_CUPO"); puesto {
		cupo, err := strconv.Atoi(texto)
		if err != nil || cupo <= 0 {
			fmt.Fprintln(os.Stderr, "cero no arranca: CERO_CUPO tiene que ser un entero positivo")
			os.Exit(2)
		}
		app.Limite(cupo, time.Minute)
	}
	if origenes := os.Getenv("CERO_CORS"); origenes != "" {
		var lista []string
		for o := range strings.SplitSeq(origenes, ",") {
			if t := strings.TrimSpace(o); t != "" {
				lista = append(lista, t)
			}
		}
		app.Cors(cero.OpcionesCors{Origenes: lista})
	}
	app.Escuchar()
}
