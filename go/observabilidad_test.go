package cero

import (
	"encoding/json"
	"errors"
	"strings"
	"testing"
)

func TestOBS_001_A_007_Salud(t *testing.T) {
	bd := true
	salud := NuevaSalud(false).
		Comprobacion("bd", func() bool { return bd }).
		Comprobacion("cola", func() bool { return true })
	s := Servidor().
		Get("/salud/vida", salud.Vivo).
		Get("/salud/lista", salud.Listo)

	r := pedirCliente(s, "GET", "/salud/vida", "")
	igual(t, r.Estado, 200, "OBS-001 vivo")
	if !strings.Contains(string(r.Cuerpo), "activo_ms") {
		t.Fatalf("OBS-001 sin activo_ms: %s", r.Cuerpo)
	}

	r = pedirCliente(s, "GET", "/salud/lista", "")
	igual(t, r.Estado, 200, "OBS-002 listo")
	if !strings.Contains(string(r.Cuerpo), "bd") || !strings.Contains(string(r.Cuerpo), "cola") {
		t.Fatalf("OBS-002 no nombra comprobaciones: %s", r.Cuerpo)
	}

	bd = false
	igual(t, pedirCliente(s, "GET", "/salud/vida", "").Estado, 200, "OBS-003 vida sigue en 200")
	r = pedirCliente(s, "GET", "/salud/lista", "")
	igual(t, r.Estado, 503, "OBS-003 lista en 503")
	var det struct {
		Comprobaciones map[string]string `json:"comprobaciones"`
	}
	json.Unmarshal(r.Cuerpo, &det)
	igual(t, det.Comprobaciones["bd"], "mal", "OBS-004 bd mal")
	igual(t, det.Comprobaciones["cola"], "bien", "OBS-004 cola bien")

	lanza := NuevaSalud(false).Comprobacion("caida", func() bool { panic("boom-interno") })
	s2 := Servidor().Get("/salud/lista", lanza.Listo)
	igual(t, pedirCliente(s2, "GET", "/salud/lista", "").Estado, 503, "OBS-005 pánico da 503")

	pub := NuevaSalud(true).Comprobacion("bd-secreta", func() bool { panic("clave-secreta") })
	s3 := Servidor().Get("/salud/lista", pub.Listo)
	r = pedirCliente(s3, "GET", "/salud/lista", "")
	igual(t, r.Estado, 503, "OBS-006 público 503")
	if strings.Contains(string(r.Cuerpo), "bd-secreta") || strings.Contains(string(r.Cuerpo), "clave-secreta") {
		t.Fatalf("OBS-006 filtró detalles: %s", r.Cuerpo)
	}

	pubOk := NuevaSalud(true).Comprobacion("bd-secreta", func() bool { return true })
	s4 := Servidor().Get("/salud/lista", pubOk.Listo)
	r = pedirCliente(s4, "GET", "/salud/lista", "")
	igual(t, r.Estado, 200, "OBS-007 público 200")
	if strings.Contains(string(r.Cuerpo), "bd-secreta") {
		t.Fatalf("OBS-007 filtró nombres: %s", r.Cuerpo)
	}
}

func TestOBS_008_A_012_Registro(t *testing.T) {
	var lineas []string
	reg := NuevoRegistrador(NivelInfo, func(l string) { lineas = append(lineas, l) })
	reg.Escribir(NivelDepura, "app", nil, "silenciada")
	reg.Escribir(NivelInfo, "app", nil, "usuario {} edad {}", "ana", 30)
	reg.Escribir(NivelError, "app", errors.New("roto"), "fallo {}")
	igual(t, len(lineas), 2, "OBS-009 filtra DEPURA")
	if !strings.Contains(lineas[0], "INFO") || !strings.Contains(lineas[0], "app") || !strings.Contains(lineas[0], "usuario ana edad 30") {
		t.Fatalf("OBS-008: %s", lineas[0])
	}
	if !strings.Contains(lineas[1], "roto") || !strings.Contains(lineas[1], "{}") {
		t.Fatalf("OBS-010/011: %s", lineas[1])
	}
	igual(t, Interpolar("a={} b={}", 1), "a=1 b={}", "OBS-011 valores de menos")
	igual(t, Interpolar("a={}", 1, 2, 3), "a=1", "OBS-011 valores de más")

	var vacio []string
	NuevoRegistrador(NivelNada, func(l string) { vacio = append(vacio, l) }).Escribir(NivelError, "app", nil, "callado")
	igual(t, len(vacio), 0, "OBS-009 NADA calla todo")

	var acc []string
	s := Servidor().
		ConAcceso(NuevoAcceso(func(l string) { acc = append(acc, l) })).
		Get("/vista", func(*Peticion) any { return Estado(200, "ok").Con("X-Mala", "a\nb") })
	r := pedirCliente(s, "GET", "/vista", "")
	igual(t, r.Estado, 500, "estado final")
	if len(acc) != 1 || !strings.Contains(acc[0], " 500 ") {
		t.Fatalf("OBS-012 debía registrar 500: %v", acc)
	}
}

func TestOBS_013_A_023_MetricasYAcceso(t *testing.T) {
	m := NuevasMetricas("/salud", "/metricas")
	var acc []string
	a := NuevoAcceso(func(l string) { acc = append(acc, l) }, "/salud", "/metricas")
	s := Servidor().
		ConMetricas(m).
		ConAcceso(a).
		Get("/usuarios/{id}", func(*Peticion) any { return "ok" }).
		Get("/falla", func(*Peticion) any { panic("boom") }).
		Get("/salud/vida", NuevaSalud(false).Vivo).
		Get("/metricas", m.Exponer)

	pedirCliente(s, "GET", "/usuarios/1?activo=true", "")
	pedirCliente(s, "GET", "/usuarios/2", "")
	pedirCliente(s, "GET", "/nada", "")
	pedirCliente(s, "GET", "/falla", "")
	pedirCliente(s, "GET", "/salud/vida", "")

	expo := string(pedirCliente(s, "GET", "/metricas", "").Cuerpo)
	for _, esperado := range []string{
		`cero_requests_total{ruta="/usuarios/{id}"} 2`,
		`cero_requests_total{ruta="(sin ruta)"} 1`,
		`cero_request_errors_total{ruta="(sin ruta)"} 1`,
		`cero_all_requests_total 4`,
		`cero_all_request_errors_total 2`,
		`quantile="0.95"`,
	} {
		if !strings.Contains(expo, esperado) {
			t.Fatalf("falta %q en métricas:\n%s", esperado, expo)
		}
	}
	if strings.Contains(expo, "/usuarios/1") || strings.Contains(expo, "/salud") {
		t.Fatalf("OBS-014/017 filtró URL o ruta ignorada:\n%s", expo)
	}
	igual(t, len(acc), 4, "OBS-023 rutas ignoradas fuera del acceso")
	if !strings.Contains(acc[0], "GET /usuarios/1?activo=true") || !strings.Contains(acc[0], " - - [") {
		t.Fatalf("OBS-019/020/021 línea acceso: %s", acc[0])
	}
	if !strings.Contains(acc[3], " 500 ") {
		t.Fatalf("OBS-022 error en acceso: %s", acc[3])
	}
}
