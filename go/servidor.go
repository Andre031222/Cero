package cero

import (
	"bufio"
	"context"
	"errors"
	"fmt"
	"io"
	"log"
	"net"
	"os"
	"os/signal"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"
)

type Accion func(*Peticion) any

type Medio func(p *Peticion, siguiente func() Respuesta) Respuesta

type ManejadorDeError func(*Peticion, error) Respuesta

type Plazos struct {
	SinAvance   time.Duration
	Escritura   time.Duration
	Inactividad time.Duration
	Cuerpo      time.Duration
}

func PlazosPorDefecto() Plazos {
	return Plazos{SinAvance: 30 * time.Second, Escritura: 60 * time.Second, Inactividad: 120 * time.Second, Cuerpo: 60 * time.Second}
}

const (
	cuerpoPorDefecto     = 10 << 20
	conexionesPorDefecto = 256
	apagadoPorDefecto    = 10 * time.Second
	avancePorPlazo       = 1 << 20
	ultimaLectura        = 50 * time.Millisecond
)

type Aplicacion struct {
	rutas      enrutador
	plazos     Plazos
	maxCuerpo  int
	conexiones int
	apagado    time.Duration
	direccion  string
	malas      []string
	conAvisos  bool
	almacen    Almacen
	sesiones   AlmacenDeSesiones
	medios     []Medio
	conCsrf    bool
	exentas    [][]string
	limitador  *limitador
	cors       *cors
	cabeceras  CabecerasDeSeguridad
	defecto    Accion
	alFallar   ManejadorDeError
	metricas   *Metricas
	acceso     *Acceso
	registro   *log.Logger
}

func Servidor() *Aplicacion {
	return &Aplicacion{
		plazos:     PlazosPorDefecto(),
		maxCuerpo:  cuerpoPorDefecto,
		conexiones: conexionesPorDefecto,
		apagado:    apagadoPorDefecto,
		direccion:  "127.0.0.1",
		sesiones:   SesionesEnMemoria(inactividadDeSesion, sesionesPorDefecto),
		cabeceras:  CabecerasPorDefecto(),
		registro:   log.New(os.Stderr, "cero ", log.LstdFlags),
	}
}

func (s *Aplicacion) registrar(metodo, patron string, accion Accion) *Aplicacion {
	if err := s.rutas.agregar(metodo, patron, accion); err != nil {
		s.malas = append(s.malas, err.Error())
	}
	return s
}

func (s *Aplicacion) Get(patron string, accion Accion) *Aplicacion {
	return s.registrar("GET", patron, accion)
}

func (s *Aplicacion) Post(patron string, accion Accion) *Aplicacion {
	return s.registrar("POST", patron, accion)
}

func (s *Aplicacion) Put(patron string, accion Accion) *Aplicacion {
	return s.registrar("PUT", patron, accion)
}

func (s *Aplicacion) Delete(patron string, accion Accion) *Aplicacion {
	return s.registrar("DELETE", patron, accion)
}

func (s *Aplicacion) Patch(patron string, accion Accion) *Aplicacion {
	return s.registrar("PATCH", patron, accion)
}

func (s *Aplicacion) Direccion(direccion string) *Aplicacion {
	s.direccion = direccion
	return s
}

func (s *Aplicacion) ConPlazos(p Plazos) *Aplicacion {
	s.plazos = p
	return s
}

func (s *Aplicacion) Conexiones(n int) *Aplicacion {
	s.conexiones = n
	return s
}

func (s *Aplicacion) CuerpoMaximo(octetos int) *Aplicacion {
	s.maxCuerpo = octetos
	return s
}

func (s *Aplicacion) Apagado(margen time.Duration) *Aplicacion {
	s.apagado = margen
	return s
}

func (s *Aplicacion) SesionesEn(almacen AlmacenDeSesiones) *Aplicacion {
	s.sesiones = almacen
	return s
}

func (s *Aplicacion) Usar(medio Medio) *Aplicacion {
	s.medios = append(s.medios, medio)
	return s
}

func (s *Aplicacion) PorDefecto(accion Accion) *Aplicacion {
	s.defecto = accion
	return s
}

func (s *Aplicacion) AlFallar(manejador ManejadorDeError) *Aplicacion {
	s.alFallar = manejador
	return s
}

func (s *Aplicacion) ConMetricas(m *Metricas) *Aplicacion {
	s.metricas = m
	return s
}

func (s *Aplicacion) ConAcceso(a *Acceso) *Aplicacion {
	s.acceso = a
	return s
}

func (s *Aplicacion) Cabeceras(c CabecerasDeSeguridad) *Aplicacion {
	s.cabeceras = c
	return s
}

func (s *Aplicacion) Cors(o OpcionesCors) *Aplicacion {
	c, err := nuevoCors(o)
	if err != "" {
		s.malas = append(s.malas, err)
		return s
	}
	s.cors = c
	return s
}

func (s *Aplicacion) Limite(cupo int, ventana time.Duration) *Aplicacion {
	if cupo <= 0 || ventana <= 0 {
		s.malas = append(s.malas, "el cupo y la ventana del límite tienen que ser mayores que cero")
		return s
	}
	s.limitador = nuevoLimitador(cupo, ventana, clientesPorDefecto)
	return s
}

func (s *Aplicacion) validar() error {
	if len(s.malas) > 0 {
		return errors.New(strings.Join(s.malas, "; "))
	}
	p := s.plazos
	if p.SinAvance <= 0 || p.Escritura <= 0 || p.Inactividad <= 0 || p.Cuerpo <= 0 || s.apagado <= 0 || s.maxCuerpo <= 0 || s.conexiones <= 0 {
		return errors.New("los plazos, el margen de apagado, el tope del cuerpo y el de conexiones tienen que ser mayores que cero")
	}
	return nil
}

func (s *Aplicacion) Escuchar() {
	puerto, err := puertoPedido()
	if err == nil {
		err = s.escuchar(puerto)
	}
	if err != nil {
		s.registro.Printf("no arranca: %v", err)
		os.Exit(1)
	}
}

func puertoPedido() (int, error) {
	texto, puesto := os.LookupEnv("PUERTO")
	if !puesto {
		return 8080, nil
	}
	puerto, err := decimal(texto)
	if err != nil || puerto < 1 || puerto > 65535 {
		return 0, fmt.Errorf("PUERTO=%q no es un puerto entre 1 y 65535, solo con dígitos", texto)
	}
	return int(puerto), nil
}

func (s *Aplicacion) escuchar(puerto int) error {
	if err := s.validar(); err != nil {
		return err
	}
	parada, soltar := signal.NotifyContext(context.Background(), syscall.SIGTERM)
	defer soltar()
	oyente, err := net.Listen("tcp", net.JoinHostPort(s.direccion, strconv.Itoa(puerto)))
	if err != nil {
		return err
	}
	context.AfterFunc(parada, func() { oyente.Close() })
	s.registro.Printf("escucha en %s", oyente.Addr())
	return s.Servir(oyente)
}

func (s *Aplicacion) Servir(oyente net.Listener) error {
	defer oyente.Close()
	if err := s.validar(); err != nil {
		return err
	}
	cupo := make(chan struct{}, s.conexiones)
	abiertas := &enCurso{ociosas: map[net.Conn]struct{}{}}
	for {
		conexion, err := oyente.Accept()
		if errors.Is(err, net.ErrClosed) {
			abiertas.terminar(s.apagado)
			return nil
		}
		if err != nil {
			time.Sleep(10 * time.Millisecond)
			continue
		}
		select {
		case cupo <- struct{}{}:
			abiertas.Go(func() {
				defer func() { <-cupo }()
				s.atender(conexion, abiertas)
			})
		default:
			abiertas.Go(func() { s.sinCupo(conexion) })
		}
	}
}

type enCurso struct {
	sync.WaitGroup
	cerrojo sync.Mutex
	ociosas map[net.Conn]struct{}
	parando bool
}

func (e *enCurso) terminar(margen time.Duration) {
	e.cerrojo.Lock()
	e.parando = true
	for conexion := range e.ociosas {
		conexion.SetReadDeadline(time.Now().Add(ultimaLectura))
	}
	e.cerrojo.Unlock()
	acabadas := make(chan struct{})
	go func() {
		e.Wait()
		close(acabadas)
	}()
	select {
	case <-acabadas:
	case <-time.After(margen):
	}
}

func (e *enCurso) seDetiene() bool {
	e.cerrojo.Lock()
	defer e.cerrojo.Unlock()
	return e.parando
}

func (e *enCurso) esperarPeticion(conexion net.Conn, r *bufio.Reader, inactividad time.Duration) error {
	if r.Buffered() > 0 {
		return nil
	}
	e.cerrojo.Lock()
	if e.parando {
		inactividad = min(inactividad, ultimaLectura)
	}
	conexion.SetReadDeadline(time.Now().Add(inactividad))
	e.ociosas[conexion] = struct{}{}
	e.cerrojo.Unlock()
	_, err := r.Peek(1)
	e.cerrojo.Lock()
	delete(e.ociosas, conexion)
	e.cerrojo.Unlock()
	return err
}

func (s *Aplicacion) sinCupo(conexion net.Conn) {
	defer conexion.Close()
	conexion.SetWriteDeadline(time.Now().Add(50 * time.Millisecond))
	cabeza, _ := conCabeceras(Estado(503, "demasiadas conexiones"), s.cabeceras.para(false)).cabeza(true)
	conexion.Write(append(cabeza, "demasiadas conexiones"...))
	descartar(conexion, 250*time.Millisecond, 64<<10)
}

func descartar(conexion net.Conn, plazo time.Duration, octetos int) {
	if tcp, ok := conexion.(*net.TCPConn); ok {
		tcp.CloseWrite()
		conexion.SetReadDeadline(time.Now().Add(plazo))
		io.CopyN(io.Discard, conexion, int64(octetos))
	}
}

type lector struct {
	conexion net.Conn
	plazo    time.Duration
	hasta    time.Time
}

func (l *lector) esperar(plazo, total time.Duration) {
	l.plazo = plazo
	l.hasta = time.Now().Add(total)
}

func (l *lector) Read(b []byte) (int, error) {
	if l.hasta.IsZero() {
		return l.conexion.Read(b)
	}
	limite := l.hasta
	if progreso := time.Now().Add(l.plazo); l.plazo > 0 && progreso.Before(limite) {
		limite = progreso
	}
	l.conexion.SetReadDeadline(limite)
	return l.conexion.Read(b)
}

func (s *Aplicacion) atender(conexion net.Conn, abiertas *enCurso) {
	defer conexion.Close()
	defer func() {
		if v := recover(); v != nil {
			s.registro.Printf("la conexión falló: %v", v)
		}
	}()
	cliente, _, _ := net.SplitHostPort(conexion.RemoteAddr().String())
	l := &lector{conexion: conexion}
	lectura := &lectura{
		r:    bufio.NewReaderSize(l, 2*maxLinea),
		tope: s.topeDe,
		antes: func(p *Peticion) error {
			l.esperar(s.plazos.SinAvance, s.plazos.Cuerpo)
			if p.Version == "HTTP/1.1" && strings.EqualFold(p.cabeceras["expect"], "100-continue") {
				return s.mandar(conexion, []byte("HTTP/1.1 100 Continue\r\n\r\n"), nil)
			}
			return nil
		},
	}
	for primeraVez := true; ; primeraVez = false {
		l.hasta = time.Time{}
		if abiertas.esperarPeticion(conexion, lectura.r, s.plazos.Inactividad) != nil {
			return
		}
		l.esperar(0, s.plazos.SinAvance)
		if primeraVez && esPreambuloH2(lectura.r) {
			l.hasta = time.Time{}
			s.atenderH2(conexion, lectura.r, abiertas, cliente, nil, nil, true)
			return
		}
		p, err := lectura.peticion()
		if err != nil {
			s.rechazar(conexion, err)
			return
		}
		p.Cliente = cliente
		if ajustes, ok := ascensoH2(p); ok {
			l.hasta = time.Time{}
			s.atenderH2(conexion, lectura.r, abiertas, cliente, p, ajustes, false)
			return
		}
		r := s.Responder(p)
		cerrar := p.Version == "HTTP/1.0" || tieneToken(p.Cabecera("connection"), "close") || lectura.r.Buffered() == 0 && abiertas.seDetiene()
		if s.escribir(conexion, r, p.Metodo == "HEAD", cerrar) != nil || cerrar {
			return
		}
	}
}

func (s *Aplicacion) rechazar(conexion net.Conn, err error) {
	var r *rechazo
	var red net.Error
	switch {
	case errors.As(err, &r):
		s.escribir(conexion, conCabeceras(Estado(r.estado, r.motivo), s.cabeceras.para(false)), false, true)
	case errors.As(err, &red) && red.Timeout():
		s.escribir(conexion, conCabeceras(Estado(408, "la petición no llegó a tiempo"), s.cabeceras.para(false)), false, true)
	default:
		return
	}
	descartar(conexion, min(s.plazos.SinAvance, time.Second), s.maxCuerpo)
}

func (s *Aplicacion) escribir(conexion net.Conn, r Respuesta, soloCabeza, cerrar bool) error {
	cabeza, valida := r.cabeza(cerrar)
	if !valida {
		s.registro.Printf("respuesta inválida: estado %d o cabeceras con bytes de control", r.Estado)
		r = conCabeceras(interno(""), s.cabeceras.para(false))
		cabeza, _ = r.cabeza(cerrar)
	}
	if soloCabeza || r.sinCuerpo() {
		return s.mandar(conexion, cabeza, nil)
	}
	return s.mandar(conexion, cabeza, r.Cuerpo)
}

func (s *Aplicacion) mandar(conexion net.Conn, cabeza, cuerpo []byte) error {
	for len(cabeza)+len(cuerpo) > 0 {
		n := min(len(cuerpo), max(0, avancePorPlazo-len(cabeza)))
		tramo := net.Buffers{cabeza, cuerpo[:n]}
		conexion.SetWriteDeadline(time.Now().Add(s.plazos.Escritura))
		if _, err := tramo.WriteTo(conexion); err != nil {
			if tcp, ok := conexion.(*net.TCPConn); ok {
				tcp.SetLinger(0)
			}
			return err
		}
		cabeza, cuerpo = nil, cuerpo[n:]
	}
	return nil
}

func (s *Aplicacion) Responder(p *Peticion) Respuesta {
	inicio := time.Now()
	p.patron = ""
	if len(s.malas) > 0 {
		return conCabeceras(Estado(500, strings.Join(s.malas, "; ")), s.cabeceras.para(p.Segura))
	}
	var extra [][2]string
	var corte *Respuesta
	if s.limitador != nil {
		admitida, lim := s.limitador.pedir(p.Cliente)
		extra = append(extra, lim...)
		if !admitida {
			r := Estado(429, "demasiadas peticiones")
			corte = &r
		}
	}
	if s.cors != nil {
		estado, cab := s.cors.decidir(
			p.Metodo,
			p.Cabecera("origin"),
			p.Cabecera("access-control-request-method"),
			p.Cabecera("access-control-request-headers"),
		)
		extra = append(extra, cab...)
		if corte == nil && estado != 0 {
			r := Respuesta{Estado: estado}
			corte = &r
		}
	}
	var r Respuesta
	if corte != nil {
		r = *corte
	} else {
		r = s.responder(p)
	}
	r = conCabeceras(conCabeceras(r, extra), s.cabeceras.para(p.Segura))
	if s.metricas != nil {
		s.metricas.Anotar(p.patron, p.Camino(), r.Estado, float64(time.Since(inicio).Microseconds())/1000.0)
	}
	if s.acceso != nil {
		s.acceso.Anotar(p, r.Estado, len(r.Cuerpo))
	}
	return r
}

func (s *Aplicacion) responder(p *Peticion) Respuesta {
	if p.Destino == "*" {
		if p.Metodo == "OPTIONS" {
			return Respuesta{Estado: 200}
		}
		return Estado(400, "el destino * solo vale para OPTIONS")
	}
	camino := p.Camino()
	if !strings.HasPrefix(camino, "/") || strings.Contains(camino, "//") {
		return Estado(400, "camino mal formado")
	}
	p.sesiones, p.sesion = s.sesiones, nil
	return s.cerrarSesion(p, s.aSalvo(p, camino, func() Respuesta { return s.encadenar(0, p, camino) }))
}

func (s *Aplicacion) encadenar(i int, p *Peticion, camino string) Respuesta {
	if i < len(s.medios) {
		return s.medios[i](p, func() Respuesta { return s.encadenar(i+1, p, camino) })
	}
	return s.despachar(p, camino)
}

func (s *Aplicacion) despachar(p *Peticion, camino string) Respuesta {
	resolucion := s.rutas.resolver(p.Metodo, camino)
	if resolucion.accion == nil {
		if len(resolucion.permitidos) > 0 {
			return Estado(405, "método no admitido").Con("Allow", strings.Join(resolucion.permitidos, ", "))
		}
		if s.defecto != nil {
			return s.aSalvo(p, camino, func() Respuesta {
				v := s.defecto(p)
				if err, ok := v.(error); ok {
					return s.fallar(p, camino, err)
				}
				return comoRespuesta(v)
			})
		}
		return Estado(404, "no encontrado")
	}
	p.variables = resolucion.variables
	p.patron = resolucion.molde.String()
	if resolucion.aviso {
		p.sesiones, p.sesion = nil, nil
	} else if s.conCsrf && !s.csrfAdmite(p) {
		return Estado(403, "token CSRF ausente o inválido")
	}
	if s.almacen != nil && (p.Metodo == "POST" || p.Metodo == "PATCH") && !resolucion.aviso {
		return s.idempotente(resolucion, p)
	}
	return s.actuar(resolucion, p)
}

func (s *Aplicacion) actuar(resolucion resolucion, p *Peticion) Respuesta {
	patron := resolucion.molde.String()
	return s.aSalvo(p, patron, func() Respuesta {
		v := resolucion.accion(p)
		if err, ok := v.(error); ok {
			return s.fallar(p, patron, err)
		}
		return comoRespuesta(v)
	})
}

func (s *Aplicacion) aSalvo(p *Peticion, patron string, hacer func() Respuesta) (r Respuesta) {
	defer func() {
		if v := recover(); v != nil {
			r = s.fallar(p, patron, v)
		}
		if _, vale := r.cabeza(false); !vale {
			s.registro.Printf("%s %s dio una respuesta inválida: estado %d o cabeceras que no se pueden mandar", p.Metodo, patron, r.Estado)
			r = interno(patron)
		}
	}()
	return hacer()
}

func (s *Aplicacion) fallar(p *Peticion, patron string, v any) Respuesta {
	var f *fallo
	if err, ok := v.(error); ok {
		if errors.As(err, &f) {
			return Estado(f.estado, f.mensaje)
		}
		if s.alFallar != nil {
			return s.alFallar(p, err)
		}
	}
	s.registro.Printf("%s %s falló: %v", p.Metodo, patron, v)
	return interno(patron)
}

func interno(patron string) Respuesta {
	return Estado(500, map[string]string{"error": "error interno", "ruta": patron})
}

func tieneToken(lista, token string) bool {
	for parte := range strings.SplitSeq(lista, ",") {
		if strings.EqualFold(strings.TrimSpace(parte), token) {
			return true
		}
	}
	return false
}
