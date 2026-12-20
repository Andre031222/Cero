package cero

import (
	"fmt"
	"math"
	"reflect"
	"slices"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"
)

const (
	sinRuta           = "(sin ruta)"
	muestrasLatencia  = 1024
)

type Nivel int

const (
	NivelTraza Nivel = iota
	NivelDepura
	NivelInfo
	NivelAviso
	NivelError
	NivelNada
)

var nombresNivel = [...]string{"TRAZA", "DEPURA", "INFO", "AVISO", "ERROR", "NADA"}

func Interpolar(plantilla string, valores ...any) string {
	partes := strings.Split(plantilla, "{}")
	var b strings.Builder
	b.WriteString(partes[0])
	for i, parte := range partes[1:] {
		if i < len(valores) {
			b.WriteString(fmt.Sprint(valores[i]))
		} else {
			b.WriteString("{}")
		}
		b.WriteString(parte)
	}
	return b.String()
}

func escaparControl(s string) string {
	var b strings.Builder
	b.Grow(len(s))
	for i := 0; i < len(s); i++ {
		c := s[i]
		if c < 0x20 || c == 0x7f {
			fmt.Fprintf(&b, `\x%02x`, c)
		} else {
			b.WriteByte(c)
		}
	}
	return b.String()
}

type Registrador struct {
	cerrojo sync.Mutex
	minimo  Nivel
	salida  func(string)
}

func NuevoRegistrador(minimo Nivel, salida func(string)) *Registrador {
	return &Registrador{minimo: minimo, salida: salida}
}

func (r *Registrador) Escribir(nivel Nivel, origen string, fallo error, plantilla string, valores ...any) {
	if nivel < r.minimo || nivel >= NivelNada {
		return
	}
	linea := time.Now().UTC().Format(time.RFC3339Nano) + " " + nombresNivel[nivel] + " " + origen + " " + Interpolar(plantilla, valores...)
	if fallo != nil {
		linea += " | " + reflect.TypeOf(fallo).String() + ": " + fallo.Error()
	}
	limpia := escaparControl(linea)
	r.cerrojo.Lock()
	defer r.cerrojo.Unlock()
	if r.salida != nil {
		r.salida(limpia)
	}
}

type comprobacionSalud struct {
	nombre string
	fn     func() bool
}

type Salud struct {
	publico        bool
	comprobaciones []comprobacionSalud
	arranque       time.Time
}

func NuevaSalud(publico bool) *Salud {
	return &Salud{publico: publico, arranque: time.Now()}
}

func (s *Salud) Comprobacion(nombre string, fn func() bool) *Salud {
	s.comprobaciones = append(s.comprobaciones, comprobacionSalud{nombre: nombre, fn: fn})
	return s
}

func (s *Salud) Vivo(*Peticion) any {
	return Estado(200, map[string]any{
		"estado":    "vivo",
		"activo_ms": time.Since(s.arranque).Milliseconds(),
	})
}

func (s *Salud) Listo(*Peticion) any {
	detalle := map[string]string{}
	listo := true
	for _, c := range s.comprobaciones {
		estado := probarComprobacion(c.fn)
		detalle[c.nombre] = estado
		if estado != "bien" {
			listo = false
		}
	}
	codigo := 200
	textoEstado := "listo"
	if !listo {
		codigo = 503
		textoEstado = "no listo"
	}
	cuerpo := map[string]any{"estado": textoEstado}
	if !s.publico {
		cuerpo["comprobaciones"] = detalle
	}
	return Estado(codigo, cuerpo)
}

func probarComprobacion(fn func() bool) (estado string) {
	defer func() {
		if v := recover(); v != nil {
			estado = fmt.Sprintf("mal: %v", v)
		}
	}()
	if fn() {
		return "bien"
	}
	return "mal"
}

func prefijosIgnorados(caminos []string) ([][]string, string) {
	var prefijos [][]string
	for _, c := range caminos {
		partes := trozos(c)
		if len(partes) == 0 {
			return nil, "ignorar la raíz ignoraría todas las rutas"
		}
		prefijos = append(prefijos, partes)
	}
	return prefijos, ""
}

func rutaIgnorada(prefijos [][]string, camino string) bool {
	partes := trozos(camino)
	for _, prefijo := range prefijos {
		if len(partes) >= len(prefijo) && slices.Equal(partes[:len(prefijo)], prefijo) {
			return true
		}
	}
	return false
}

type serieMetricas struct {
	peticiones int64
	errores    int64
	sumaMs     float64
	recientes  []float64
}

type Metricas struct {
	cerrojo   sync.Mutex
	ignoradas [][]string
	series    map[string]*serieMetricas
	arranque  time.Time
}

func NuevasMetricas(ignoradas ...string) *Metricas {
	prefijos, err := prefijosIgnorados(ignoradas)
	if err != "" {
		panic(err)
	}
	return &Metricas{ignoradas: prefijos, series: map[string]*serieMetricas{}, arranque: time.Now()}
}

func (m *Metricas) Anotar(patron, camino string, estado int, ms float64) {
	if rutaIgnorada(m.ignoradas, camino) {
		return
	}
	if patron == "" {
		patron = sinRuta
	}
	m.cerrojo.Lock()
	defer m.cerrojo.Unlock()
	s := m.series[patron]
	if s == nil {
		s = &serieMetricas{}
		m.series[patron] = s
	}
	s.peticiones++
	if estado >= 400 {
		s.errores++
	}
	s.sumaMs += ms
	if len(s.recientes) >= muestrasLatencia {
		s.recientes = s.recientes[1:]
	}
	s.recientes = append(s.recientes, ms)
}

func cuantil(ordenadas []float64, p float64) float64 {
	if len(ordenadas) == 0 {
		return 0
	}
	idx := int(math.Ceil(p*float64(len(ordenadas)))) - 1
	return ordenadas[max(idx, 0)]
}

func escaparEtiqueta(s string) string {
	s = strings.ReplaceAll(s, `\`, `\\`)
	s = strings.ReplaceAll(s, `"`, `\"`)
	return strings.ReplaceAll(s, "\n", `\n`)
}

func (m *Metricas) Exponer(*Peticion) any {
	m.cerrojo.Lock()
	rutas := make([]string, 0, len(m.series))
	copias := make(map[string]serieMetricas, len(m.series))
	for ruta, s := range m.series {
		rutas = append(rutas, ruta)
		rec := slices.Clone(s.recientes)
		sort.Float64s(rec)
		copias[ruta] = serieMetricas{peticiones: s.peticiones, errores: s.errores, sumaMs: s.sumaMs, recientes: rec}
	}
	m.cerrojo.Unlock()
	sort.Strings(rutas)

	var b strings.Builder
	var totalP, totalE int64
	for _, r := range rutas {
		s := copias[r]
		totalP += s.peticiones
		totalE += s.errores
	}
	b.WriteString("# HELP cero_requests_total Peticiones atendidas, por patrón de ruta\n# TYPE cero_requests_total counter\n")
	for _, r := range rutas {
		fmt.Fprintf(&b, "cero_requests_total{ruta=%q} %d\n", escaparEtiqueta(r), copias[r].peticiones)
	}
	b.WriteString("# HELP cero_request_errors_total Respuestas 4xx o 5xx, por patrón de ruta\n# TYPE cero_request_errors_total counter\n")
	for _, r := range rutas {
		fmt.Fprintf(&b, "cero_request_errors_total{ruta=%q} %d\n", escaparEtiqueta(r), copias[r].errores)
	}
	fmt.Fprintf(&b, "# HELP cero_all_requests_total Peticiones atendidas en total\n# TYPE cero_all_requests_total counter\ncero_all_requests_total %d\n", totalP)
	fmt.Fprintf(&b, "# HELP cero_all_request_errors_total Respuestas 4xx o 5xx en total\n# TYPE cero_all_request_errors_total counter\ncero_all_request_errors_total %d\n", totalE)
	b.WriteString("# HELP cero_request_duration_ms Latencia en milisegundos\n# TYPE cero_request_duration_ms summary\n")
	for _, r := range rutas {
		s := copias[r]
		et := escaparEtiqueta(r)
		for _, q := range []struct {
			nombre string
			valor  float64
		}{{"0.5", 0.5}, {"0.95", 0.95}, {"0.99", 0.99}} {
			fmt.Fprintf(&b, "cero_request_duration_ms{ruta=%q,quantile=%q} %.3f\n", et, q.nombre, cuantil(s.recientes, q.valor))
		}
		fmt.Fprintf(&b, "cero_request_duration_ms_sum{ruta=%q} %.3f\n", et, s.sumaMs)
		fmt.Fprintf(&b, "cero_request_duration_ms_count{ruta=%q} %d\n", et, s.peticiones)
	}
	fmt.Fprintf(&b, "# HELP cero_uptime_ms Milisegundos desde el arranque\n# TYPE cero_uptime_ms gauge\ncero_uptime_ms %d\n", time.Since(m.arranque).Milliseconds())
	return Estado(200, b.String()).Con("Content-Type", "text/plain; version=0.0.4; charset=utf-8")
}

type Acceso struct {
	cerrojo   sync.Mutex
	ignoradas [][]string
	salida    func(string)
}

func NuevoAcceso(salida func(string), ignoradas ...string) *Acceso {
	prefijos, err := prefijosIgnorados(ignoradas)
	if err != "" {
		panic(err)
	}
	return &Acceso{ignoradas: prefijos, salida: salida}
}

func (a *Acceso) Anotar(p *Peticion, estado, enviados int) {
	if rutaIgnorada(a.ignoradas, p.Camino()) {
		return
	}
	cliente := p.Cliente
	if cliente == "" {
		cliente = "-"
	}
	usuario := p.Usuario
	if usuario == "" {
		usuario = "-"
	}
	tam := "-"
	if enviados > 0 {
		tam = strconv.Itoa(enviados)
	}
	linea := escaparControl(fmt.Sprintf(`%s - %s [%s] "%s %s %s" %d %s`,
		cliente, usuario, time.Now().UTC().Format("02/Jan/2006:15:04:05 +0000"),
		p.Metodo, p.Destino, p.Version, estado, tam))
	a.cerrojo.Lock()
	defer a.cerrojo.Unlock()
	if a.salida != nil {
		a.salida(linea)
	}
}
