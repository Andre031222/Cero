package cero

import (
	"maps"
	"slices"
	"testing"
)

func accion(nombre string) Accion {
	return func(*Peticion) (Respuesta, error) { return Texto(nombre), nil }
}

func nombreDe(t *testing.T, r Resolucion) string {
	t.Helper()
	if r.Accion == nil {
		t.Fatalf("no resolvió: %+v", r)
	}
	respuesta, _ := r.Accion(nil)
	return string(respuesta.Cuerpo)
}

func patron(t *testing.T, crudo string) *Patron {
	t.Helper()
	p, err := NuevoPatron(crudo)
	if err != nil {
		t.Fatal(err)
	}
	return p
}

func casa(t *testing.T, crudo, camino string) map[string]string {
	t.Helper()
	v, ok := patron(t, crudo).Casar(camino)
	if !ok {
		return nil
	}
	return v
}

func usuarios(t *testing.T) *Router {
	r := &Router{}
	for _, ruta := range [][3]string{
		{"GET", "/usuarios", "lista"},
		{"GET", "/usuarios/nuevo", "form"},
		{"GET", "/usuarios/{id}", "uno"},
		{"GET", "/usuarios/{id}/posts/{slug}", "post"},
		{"POST", "/usuarios", "creado"},
		{"DELETE", "/usuarios/{id}", "borrado"},
	} {
		if err := r.Agregar(ruta[0], ruta[1], accion(ruta[2])); err != nil {
			t.Fatal(err)
		}
	}
	return r
}

func TestRUT_001_MismoNumeroDeSegmentos(t *testing.T) {
	if casa(t, "/", "/") == nil || casa(t, "/", "/a") != nil {
		t.Fatal("la raíz casa solo la raíz")
	}
	if casa(t, "/usuarios/{id}", "/usuarios/7") == nil {
		t.Fatal("no casa con los mismos segmentos")
	}
	if casa(t, "/usuarios/{id}", "/usuarios/7/x") != nil || casa(t, "/usuarios/{id}", "/usuarios") != nil {
		t.Fatal("casa con más o con menos segmentos")
	}
	if casa(t, "/usuarios/{id}", "/clientes/7") != nil {
		t.Fatal("casa con otro literal")
	}
}

func TestRUT_002_VariablePorSuNombre(t *testing.T) {
	if v := casa(t, "/usuarios/{id}", "/usuarios/7"); v["id"] != "7" {
		t.Fatalf("visto %v", v)
	}
	r := usuarios(t).Resolver("GET", "/usuarios/42/posts/hola")
	if !maps.Equal(r.Variables, map[string]string{"id": "42", "slug": "hola"}) {
		t.Fatalf("visto %v", r.Variables)
	}
}

func TestRUT_003_VariasVariables(t *testing.T) {
	v := casa(t, "/a/{x}/b/{y}", "/a/1/b/2")
	if v["x"] != "1" || v["y"] != "2" {
		t.Fatalf("visto %v", v)
	}
}

func TestRUT_004_BarraFinal(t *testing.T) {
	if !maps.Equal(casa(t, "/a/{n}", "/a/7"), casa(t, "/a/{n}", "/a/7/")) || casa(t, "/a/{n}", "/a/7/")["n"] != "7" {
		t.Fatal("la barra final cambia el resultado")
	}
	if casa(t, "/a/{n}/", "/a/7")["n"] != "7" {
		t.Fatal("la barra final del patrón cambia el resultado")
	}
}

func TestRUT_005_ComodinFinal(t *testing.T) {
	if v := casa(t, "/estaticos/*", "/estaticos/css/a.css"); v["*"] != "css/a.css" {
		t.Fatalf("visto %v", v)
	}
	if v := casa(t, "/estaticos/*", "/estaticos/a.css"); v["*"] != "a.css" {
		t.Fatalf("visto %v", v)
	}
	if casa(t, "/estaticos/*", "/estaticos") != nil {
		t.Fatal("el comodín casa cero segmentos")
	}
}

func TestRUT_006_ComodinEnMedioFallaAlConstruir(t *testing.T) {
	if _, err := NuevoPatron("/a/*/b"); err == nil {
		t.Fatal("aceptó un comodín en medio")
	}
}

func TestRUT_007_PatronMalFormadoFallaAlConstruir(t *testing.T) {
	for _, malo := range []string{"/a/{id", "/a/id}", "/a/{}", "/a/{i{d}", "sin-barra", "/a/{x}/{x}", "/a/b*"} {
		if _, err := NuevoPatron(malo); err == nil {
			t.Errorf("aceptó %q", malo)
		}
	}
}

func TestRUT_008_LiteralGanaAVariable(t *testing.T) {
	r := usuarios(t)
	if n := nombreDe(t, r.Resolver("GET", "/usuarios/nuevo")); n != "form" {
		t.Fatalf("visto %s", n)
	}
	if n := nombreDe(t, r.Resolver("GET", "/usuarios/otro")); n != "uno" {
		t.Fatalf("visto %s", n)
	}
}

func TestRUT_008_ElOrdenDeRegistroNoImporta(t *testing.T) {
	r := &Router{}
	r.Agregar("GET", "/usuarios/{id}", accion("uno"))
	r.Agregar("GET", "/usuarios/nuevo", accion("form"))
	r.Agregar("GET", "/{x}/*", accion("comodin"))
	if n := nombreDe(t, r.Resolver("GET", "/usuarios/nuevo")); n != "form" {
		t.Fatalf("visto %s", n)
	}
}

func TestRUT_008_ElLiteralDeOtroVerboNoTapaLaVariable(t *testing.T) {
	r := &Router{}
	r.Agregar("GET", "/usuarios/{id}", accion("uno"))
	r.Agregar("DELETE", "/usuarios/nuevo", accion("borrar"))
	if n := nombreDe(t, r.Resolver("GET", "/usuarios/nuevo")); n != "uno" {
		t.Fatalf("visto %s", n)
	}
}

func TestRUT_009_NoHayDistintoDeVerboNoAdmitido(t *testing.T) {
	r := usuarios(t)
	if nada := r.Resolver("GET", "/nada"); nada.Accion != nil || len(nada.Permitidos) != 0 {
		t.Fatalf("/nada: %+v", nada)
	}
	if put := r.Resolver("PUT", "/usuarios/1"); put.Accion != nil || len(put.Permitidos) == 0 {
		t.Fatalf("PUT: %+v", put)
	}
}

func TestRUT_010_EnumeraLosVerbos(t *testing.T) {
	if v := usuarios(t).Resolver("PUT", "/usuarios/1").Permitidos; !slices.Equal(v, []string{"DELETE", "GET", "HEAD"}) {
		t.Fatalf("visto %v", v)
	}
}

func TestRUT_011_HeadContraGet(t *testing.T) {
	if n := nombreDe(t, usuarios(t).Resolver("HEAD", "/usuarios")); n != "lista" {
		t.Fatalf("visto %s", n)
	}
	r := &Router{}
	r.Agregar("GET", "/a", accion("get"))
	r.Agregar("HEAD", "/a", accion("head"))
	if n := nombreDe(t, r.Resolver("HEAD", "/a")); n != "head" {
		t.Fatalf("un HEAD declarado pierde contra GET: %s", n)
	}
}

func TestRutaRepetidaSeRechaza(t *testing.T) {
	r := &Router{}
	r.Agregar("GET", "/a/{x}", accion("1"))
	if r.Agregar("GET", "/a/{y}/", accion("2")) == nil {
		t.Fatal("aceptó la misma ruta dos veces")
	}
}
