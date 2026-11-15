package cero

import (
	"bufio"
	"errors"
	"io"
	"log"
	"net"
	"os"
	"strconv"
	"strings"
	"time"
)

type Accion func(*Peticion) (Respuesta, error)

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

type Servidor struct {
	router     Router
	plazos     Plazos
	maxCuerpo  int
	conexiones int
	direccion  string
	malas      []string
	registro   *log.Logger
}

func Nuevo() *Servidor {
	return &Servidor{
		plazos:     PlazosPorDefecto(),
		maxCuerpo:  cuerpoPorDefecto,
		conexiones: conexionesPorDefecto,
		direccion:  "127.0.0.1",
		registro:   log.New(os.Stderr, "cero ", log.LstdFlags),
	}
}

func (s *Servidor) Ruta(metodo, patron string, accion Accion) *Servidor {
	if err := s.router.Agregar(metodo, patron, accion); err != nil {
		s.malas = append(s.malas, err.Error())
	}
	return s
}

func (s *Servidor) Get(patron string, accion Accion) *Servidor {
	return s.Ruta("GET", patron, accion)
}

func (s *Servidor) Post(patron string, accion Accion) *Servidor {
	return s.Ruta("POST", patron, accion)
}

func (s *Servidor) Put(patron string, accion Accion) *Servidor {
	return s.Ruta("PUT", patron, accion)
}

func (s *Servidor) Delete(patron string, accion Accion) *Servidor {
	return s.Ruta("DELETE", patron, accion)
}

func (s *Servidor) Patch(patron string, accion Accion) *Servidor {
	return s.Ruta("PATCH", patron, accion)
}

func (s *Servidor) Direccion(direccion string) *Servidor {
	s.direccion = direccion
	return s
}

func (s *Servidor) ConPlazos(p Plazos) *Servidor {
	s.plazos = p
	return s
}

func (s *Servidor) Conexiones(n int) *Servidor {
	s.conexiones = n
	return s
}

func (s *Servidor) CuerpoMaximo(octetos int) *Servidor {
	s.maxCuerpo = octetos
	return s
}

func (s *Servidor) validar() error {
	if len(s.malas) > 0 {
		return errors.New(strings.Join(s.malas, "; "))
	}
	p := s.plazos
	if p.SinAvance <= 0 || p.Escritura <= 0 || p.Inactividad <= 0 || p.Cuerpo <= 0 || s.maxCuerpo <= 0 || s.conexiones <= 0 {
		return errors.New("los plazos, el tope del cuerpo y el de conexiones tienen que ser mayores que cero")
	}
	return nil
}

func (s *Servidor) Escuchar(puerto int) error {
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

func (s *Servidor) Servir(oyente net.Listener) error {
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

func (s *Servidor) sinCupo(conexion net.Conn) {
	defer conexion.Close()
	conexion.SetWriteDeadline(time.Now().Add(50 * time.Millisecond))
	cabeza, _ := Estado(503, "demasiadas conexiones").cabeza(true)
	conexion.Write(append(cabeza, "demasiadas conexiones"...))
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

func (s *Servidor) atender(conexion net.Conn) {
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
			if p.Version == "HTTP/1.1" && strings.EqualFold(p.Cabeceras["expect"], "100-continue") {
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

func (s *Servidor) rechazar(conexion net.Conn, err error) {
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
	if tcp, ok := conexion.(*net.TCPConn); ok {
		tcp.CloseWrite()
		conexion.SetReadDeadline(time.Now().Add(min(s.plazos.SinAvance, time.Second)))
		io.CopyN(io.Discard, conexion, int64(s.maxCuerpo))
	}
}

func (s *Servidor) escribir(conexion net.Conn, r Respuesta, soloCabeza, cerrar bool) error {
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

func (s *Servidor) mandar(conexion net.Conn, datos []byte) error {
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

func (s *Servidor) Responder(p *Peticion) Respuesta {
	if len(s.malas) > 0 {
		return Estado(500, strings.Join(s.malas, "; "))
	}
	if p.Destino == "*" {
		if p.Metodo == "OPTIONS" {
			return Respuesta{Estado: 200}
		}
		return Estado(400, "el destino * solo vale para OPTIONS")
	}
	resolucion := s.router.Resolver(p.Metodo, p.Camino())
	if resolucion.Accion == nil {
		if len(resolucion.Permitidos) > 0 {
			return Estado(405, "método no admitido").Con("Allow", strings.Join(resolucion.Permitidos, ", "))
		}
		return Estado(404, "no encontrado")
	}
	p.Variables = resolucion.Variables
	return s.actuar(resolucion, p)
}

func (s *Servidor) actuar(resolucion Resolucion, p *Peticion) (r Respuesta) {
	patron := resolucion.Patron.String()
	defer func() {
		if v := recover(); v != nil {
			s.registro.Printf("%s %s falló: %v", p.Metodo, patron, v)
			r = interno(patron)
		}
	}()
	r, err := resolucion.Accion(p)
	if err == nil {
		return r
	}
	var fallo *Fallo
	if errors.As(err, &fallo) {
		return Estado(fallo.Estado, fallo.Mensaje)
	}
	s.registro.Printf("%s %s falló: %v", p.Metodo, patron, err)
	return interno(patron)
}

func interno(patron string) Respuesta {
	r := JSON(map[string]string{"error": "error interno", "ruta": patron})
	r.Estado = 500
	return r
}

func tieneToken(lista, token string) bool {
	for parte := range strings.SplitSeq(lista, ",") {
		if strings.EqualFold(strings.TrimSpace(parte), token) {
			return true
		}
	}
	return false
}
