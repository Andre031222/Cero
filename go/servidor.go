package cero

import (
	"bufio"
	"errors"
	"fmt"
	"io"
	"log"
	"net"
	"os"
	"strconv"
	"strings"
	"time"
)

type Accion func(*Peticion) any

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
	trozoDeEscritura     = 16 << 10
)

type Aplicacion struct {
	rutas      enrutador
	plazos     Plazos
	maxCuerpo  int
	conexiones int
	direccion  string
	malas      []string
	registro   *log.Logger
}

func Servidor() *Aplicacion {
	return &Aplicacion{
		plazos:     PlazosPorDefecto(),
		maxCuerpo:  cuerpoPorDefecto,
		conexiones: conexionesPorDefecto,
		direccion:  "127.0.0.1",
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

func (s *Aplicacion) validar() error {
	if len(s.malas) > 0 {
		return errors.New(strings.Join(s.malas, "; "))
	}
	p := s.plazos
	if p.SinAvance <= 0 || p.Escritura <= 0 || p.Inactividad <= 0 || p.Cuerpo <= 0 || s.maxCuerpo <= 0 || s.conexiones <= 0 {
		return errors.New("los plazos, el tope del cuerpo y el de conexiones tienen que ser mayores que cero")
	}
	return nil
}

func (s *Aplicacion) Escuchar() {
	if err := s.escucharPUERTO(os.Getenv("PUERTO")); err != nil {
		s.registro.Printf("no arranca: %v", err)
		os.Exit(1)
	}
}

func (s *Aplicacion) escucharPUERTO(texto string) error {
	if texto == "" {
		return s.escuchar(8080)
	}
	puerto, err := strconv.Atoi(texto)
	if err != nil || puerto < 1 || puerto > 65535 {
		return fmt.Errorf("PUERTO=%q no es un puerto entre 1 y 65535", texto)
	}
	return s.escuchar(puerto)
}

func (s *Aplicacion) escuchar(puerto int) error {
	if err := s.validar(); err != nil {
		return err
	}
	oyente, err := net.Listen("tcp", net.JoinHostPort(s.direccion, strconv.Itoa(puerto)))
	if err != nil {
		return err
	}
	s.registro.Printf("escucha en %s", oyente.Addr())
	return s.Servir(oyente)
}

func (s *Aplicacion) Servir(oyente net.Listener) error {
	defer oyente.Close()
	if err := s.validar(); err != nil {
		return err
	}
	cupo := make(chan struct{}, s.conexiones)
	for {
		conexion, err := oyente.Accept()
		if errors.Is(err, net.ErrClosed) {
			return nil
		}
		if err != nil {
			time.Sleep(10 * time.Millisecond)
			continue
		}
		select {
		case cupo <- struct{}{}:
			go func() {
				defer func() { <-cupo }()
				s.atender(conexion)
			}()
		default:
			go s.sinCupo(conexion)
		}
	}
}

func (s *Aplicacion) sinCupo(conexion net.Conn) {
	defer conexion.Close()
	conexion.SetWriteDeadline(time.Now().Add(50 * time.Millisecond))
	cabeza, _ := Estado(503, "demasiadas conexiones").cabeza(true)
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
	limite := l.hasta
	if progreso := time.Now().Add(l.plazo); l.plazo > 0 && progreso.Before(limite) {
		limite = progreso
	}
	l.conexion.SetReadDeadline(limite)
	return l.conexion.Read(b)
}

func (s *Aplicacion) atender(conexion net.Conn) {
	defer conexion.Close()
	defer func() {
		if v := recover(); v != nil {
			s.registro.Printf("la conexión falló: %v", v)
		}
	}()
	cliente, _, _ := net.SplitHostPort(conexion.RemoteAddr().String())
	l := &lector{conexion: conexion}
	lectura := &lectura{
		r:         bufio.NewReaderSize(l, 2*maxLinea),
		maxCuerpo: s.maxCuerpo,
		antes: func(p *Peticion) error {
			l.esperar(s.plazos.SinAvance, s.plazos.Cuerpo)
			if p.Version == "HTTP/1.1" && strings.EqualFold(p.cabeceras["expect"], "100-continue") {
				return s.mandar(conexion, []byte("HTTP/1.1 100 Continue\r\n\r\n"))
			}
			return nil
		},
	}
	for {
		l.esperar(0, s.plazos.Inactividad)
		if _, err := lectura.r.Peek(1); err != nil {
			return
		}
		l.esperar(0, s.plazos.SinAvance)
		p, err := lectura.peticion()
		if err != nil {
			s.rechazar(conexion, err)
			return
		}
		p.Cliente = cliente
		cerrar := p.Version == "HTTP/1.0" || tieneToken(p.Cabecera("connection"), "close")
		if s.escribir(conexion, s.Responder(p), p.Metodo == "HEAD", cerrar) != nil || cerrar {
			return
		}
	}
}

func (s *Aplicacion) rechazar(conexion net.Conn, err error) {
	var r *rechazo
	var red net.Error
	switch {
	case errors.As(err, &r):
		s.escribir(conexion, Estado(r.estado, r.motivo), false, true)
	case errors.As(err, &red) && red.Timeout():
		s.escribir(conexion, Estado(408, "la petición no llegó a tiempo"), false, true)
	default:
		return
	}
	descartar(conexion, min(s.plazos.SinAvance, time.Second), s.maxCuerpo)
}

func (s *Aplicacion) escribir(conexion net.Conn, r Respuesta, soloCabeza, cerrar bool) error {
	cabeza, valida := r.cabeza(cerrar)
	if !valida {
		s.registro.Printf("respuesta inválida: estado %d o cabeceras con bytes de control", r.Estado)
		r = interno("")
		cabeza, _ = r.cabeza(cerrar)
	}
	if soloCabeza || r.sinCuerpo() {
		return s.mandar(conexion, cabeza)
	}
	if len(r.Cuerpo) < trozoDeEscritura {
		return s.mandar(conexion, append(cabeza, r.Cuerpo...))
	}
	if err := s.mandar(conexion, cabeza); err != nil {
		return err
	}
	return s.mandar(conexion, r.Cuerpo)
}

func (s *Aplicacion) mandar(conexion net.Conn, datos []byte) error {
	for len(datos) > 0 {
		trozo := datos[:min(len(datos), trozoDeEscritura)]
		conexion.SetWriteDeadline(time.Now().Add(s.plazos.Escritura))
		if _, err := conexion.Write(trozo); err != nil {
			return err
		}
		datos = datos[len(trozo):]
	}
	return nil
}

func (s *Aplicacion) Responder(p *Peticion) Respuesta {
	if len(s.malas) > 0 {
		return Estado(500, strings.Join(s.malas, "; "))
	}
	if p.Destino == "*" {
		if p.Metodo == "OPTIONS" {
			return Respuesta{Estado: 200}
		}
		return Estado(400, "el destino * solo vale para OPTIONS")
	}
	resolucion := s.rutas.resolver(p.Metodo, p.Camino())
	if resolucion.accion == nil {
		if len(resolucion.permitidos) > 0 {
			return Estado(405, "método no admitido").Con("Allow", strings.Join(resolucion.permitidos, ", "))
		}
		return Estado(404, "no encontrado")
	}
	p.variables = resolucion.variables
	return s.actuar(resolucion, p)
}

func (s *Aplicacion) actuar(resolucion resolucion, p *Peticion) (r Respuesta) {
	patron := resolucion.molde.String()
	defer func() {
		if v := recover(); v != nil {
			r = s.fallar(p, patron, v)
		}
	}()
	v := resolucion.accion(p)
	if err, ok := v.(error); ok {
		return s.fallar(p, patron, err)
	}
	return comoRespuesta(v)
}

func (s *Aplicacion) fallar(p *Peticion, patron string, v any) Respuesta {
	var f *fallo
	if err, ok := v.(error); ok && errors.As(err, &f) {
		return Estado(f.estado, f.mensaje)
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
