package cero

import (
	"net/url"
	"strconv"
	"strings"
)

func (p *Peticion) VariableEntero(nombre string) int {
	v, err := strconv.Atoi(p.Variable(nombre))
	if err != nil {
		panic(Falla(400, "la variable "+nombre+" debe ser un entero"))
	}
	return v
}

func (p *Peticion) VariableNumero(nombre string) float64 {
	v, err := strconv.ParseFloat(p.Variable(nombre), 64)
	if err != nil {
		panic(Falla(400, "la variable "+nombre+" debe ser un número"))
	}
	return v
}

func (p *Peticion) VariableBool(nombre string) bool {
	switch strings.ToLower(p.Variable(nombre)) {
	case "true", "1", "si", "sí":
		return true
	case "false", "0", "no":
		return false
	default:
		panic(Falla(400, "la variable "+nombre+" debe ser booleana"))
	}
}

func (p *Peticion) ConsultaO(nombre, defecto string) string {
	_, consulta, _ := strings.Cut(p.Destino, "?")
	valores, _ := url.ParseQuery(consulta)
	lista, existe := valores[nombre]
	if !existe || len(lista) == 0 {
		return defecto
	}
	return lista[0]
}

func Descarga(datos []byte, nombre, tipo string) Respuesta {
	if tipo == "" {
		tipo = tipoOctetos
	}
	return Respuesta{
		Estado: 200,
		Tipo:   tipo,
		Cuerpo: datos,
		Cabeceras: [][2]string{
			{"Content-Disposition", `attachment; filename="` + SanearNombre(nombre) + `"`},
		},
	}
}
