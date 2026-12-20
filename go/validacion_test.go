package cero

import (
	"encoding/json"
	"regexp"
	"strings"
	"testing"
)

func f64(v float64) *float64 { return &v }

func appValidacion() *Aplicacion {
	esquema := map[string]Campo{
		"nombre": {Tipo: "texto", Requerido: true, Minimo: f64(2), Maximo: f64(20)},
		"edad":   {Tipo: "entero", Requerido: true, Minimo: f64(0), Maximo: f64(120)},
		"correo": {Tipo: "texto", Requerido: false, Patron: regexp.MustCompile(`^[^@]+@[^@]+\.[^@]+$`)},
	}
	return Servidor().Post("/usuarios", Validado(esquema, func(_ *Peticion, datos map[string]any) any {
		return datos
	}))
}

func enviarJSON(s *Aplicacion, tipo, cuerpo string) Respuesta {
	return s.Responder(&Peticion{
		Metodo:    "POST",
		Destino:   "/usuarios",
		Version:   "HTTP/1.1",
		cabeceras: map[string]string{"content-type": tipo},
		Cuerpo:    []byte(cuerpo),
	})
}

func TestSEG_027_CuerpoValidoLlegaSinAlterar(t *testing.T) {
	s := appValidacion()
	r := enviarJSON(s, "application/json; charset=utf-8", `{"nombre":"Ana","edad":30}`)
	igual(t, r.Estado, 200, "estado")
	var salida map[string]any
	if err := json.Unmarshal(r.Cuerpo, &salida); err != nil {
		t.Fatal(err)
	}
	igual[any](t, salida["nombre"], "Ana", "nombre")
	igual[any](t, salida["edad"], float64(30), "edad")
}

func TestSEG_028_CuerpoInvalidoResponde422ConCampos(t *testing.T) {
	s := appValidacion()
	r := enviarJSON(s, "application/json", `{"nombre":" ","edad":150,"extra":1,"correo":"malo"}`)
	igual(t, r.Estado, 422, "estado")
	var salida struct {
		Error  string            `json:"error"`
		Campos map[string]string `json:"campos"`
	}
	if err := json.Unmarshal(r.Cuerpo, &salida); err != nil {
		t.Fatal(err)
	}
	igual(t, salida.Campos["nombre"], "es obligatorio", "nombre")
	if !strings.Contains(salida.Campos["edad"], "120") {
		t.Fatalf("edad sin motivo esperado: %q", salida.Campos["edad"])
	}
	igual(t, salida.Campos["extra"], "no se admite", "extra")
	igual(t, salida.Campos["correo"], "no tiene el formato esperado", "correo")

	r = enviarJSON(s, "text/plain", `{}`)
	igual(t, r.Estado, 415, "sin application/json")
	r = enviarJSON(s, "application/json", `[1,2,3]`)
	igual(t, r.Estado, 422, "no objeto")
	r = enviarJSON(s, "application/json", `{roto`)
	igual(t, r.Estado, 400, "json roto")
}
