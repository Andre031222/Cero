package main

import (
	"log"
	"os"
	"strconv"

	cero "github.com/Andre031222/Cero/go"
)

func main() {
	puerto, err := strconv.Atoi(os.Getenv("PUERTO"))
	if err != nil {
		puerto = 8080
	}
	log.Fatal(cero.Nuevo().
		Get("/", func(*cero.Peticion) (cero.Respuesta, error) {
			return cero.JSON(map[string]string{"hola": "mundo"}), nil
		}).
		Get("/saludo/{nombre}", func(p *cero.Peticion) (cero.Respuesta, error) {
			return cero.JSON(map[string]string{"saludo": "hola, " + p.Variable("nombre")}), nil
		}).
		Post("/eco", func(p *cero.Peticion) (cero.Respuesta, error) {
			v, err := p.JSON()
			return cero.JSON(v), err
		}).
		Direccion("127.0.0.1").
		Escuchar(puerto))
}
