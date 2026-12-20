package cero

import (
	"container/list"
	"crypto/rand"
	"encoding/hex"
	"errors"
	"maps"
	"strings"
	"sync"
	"time"
)

const (
	cookieDeSesion       = "cero_sid"
	inactividadDeSesion  = 30 * time.Minute
	sesionesPorDefecto   = 100_000
	largoDeIdentificador = 64
)

var (
	ErrSesionInvalidada = errors.New("la sesión está invalidada")
	errSinSesiones      = errors.New("esta petición no tiene sesiones: un aviso no las usa")
)

type AlmacenDeSesiones interface {
	Crear(id string, datos map[string]string) error
	Abrir(id string) (datos map[string]string, hay bool, err error)
	Cambiar(id string, cambios map[string]*string) error
	Renombrar(viejo, nuevo string) (hay bool, err error)
	Borrar(id string) error
}

type Sesion struct {
	almacen    AlmacenDeSesiones
	id         string
	anterior   string
	nueva      bool
	invalidada bool
	datos      map[string]string
	cambios    map[string]*string
}

func (p *Peticion) Sesion() *Sesion {
	if s := p.sesionAbierta(); s != nil {
		return s
	}
	p.sesion = &Sesion{almacen: p.sesiones, id: identificador(), nueva: true, datos: map[string]string{}, cambios: map[string]*string{}}
	return p.sesion
}

func (p *Peticion) sesionAbierta() *Sesion {
	if p.sesiones == nil {
		panic(errSinSesiones)
	}
	if p.sesion != nil {
		return p.sesion
	}
	id := idDeCookie(p.Cabecera("cookie"))
	if id == "" {
		return nil
	}
	datos, hay, err := p.sesiones.Abrir(id)
	if err != nil {
		panic(err)
	}
	if hay {
		p.sesion = &Sesion{almacen: p.sesiones, id: id, datos: datos, cambios: map[string]*string{}}
	}
	return p.sesion
}

func (s *Sesion) viva() {
	if s.invalidada {
		panic(ErrSesionInvalidada)
	}
}

func (s *Sesion) Leer(clave string) string {
	s.viva()
	return s.datos[clave]
}

func (s *Sesion) Poner(clave, valor string) {
	s.viva()
	s.datos[clave] = valor
	s.cambios[clave] = &valor
}

func (s *Sesion) Quitar(clave string) {
	s.viva()
	delete(s.datos, clave)
	s.cambios[clave] = nil
}

func (s *Sesion) Rotar() {
	s.viva()
	if !s.nueva && s.anterior == "" {
		s.anterior = s.id
	}
	s.id = identificador()
	s.Quitar(claveCsrf)
}

func (s *Sesion) Invalidar() {
	if s.invalidada {
		return
	}
	s.invalidada = true
	if s.anterior != "" {
		s.id = s.anterior
	}
	if s.nueva {
		return
	}
	if err := s.almacen.Borrar(s.id); err != nil {
		panic(err)
	}
}

func (s *Sesion) guardar() (cookie bool, err error) {
	if s.invalidada {
		return false, nil
	}
	if s.nueva {
		if len(s.datos) == 0 {
			return false, nil
		}
		return true, s.almacen.Crear(s.id, s.datos)
	}
	if s.anterior != "" {
		hay, err := s.almacen.Renombrar(s.anterior, s.id)
		if err != nil || !hay {
			return false, err
		}
	}
	if len(s.cambios) > 0 {
		err = s.almacen.Cambiar(s.id, s.cambios)
	}
	return s.anterior != "", err
}

func (s *Aplicacion) cerrarSesion(p *Peticion, r Respuesta) Respuesta {
	if p.sesion == nil || r.Estado >= 500 {
		return r
	}
	cookie, err := p.sesion.guardar()
	if err != nil {
		s.registro.Printf("%s %s no pudo guardar la sesión: %v", p.Metodo, p.Camino(), err)
		return interno(p.Camino())
	}
	if cookie {
		return r.Con("Set-Cookie", galleta(p.sesion.id, p.Segura))
	}
	return r
}

func galleta(id string, segura bool) string {
	valor := cookieDeSesion + "=" + id + "; Path=/; HttpOnly; SameSite=Lax"
	if segura {
		valor += "; Secure"
	}
	return valor
}

func identificador() string {
	b := make([]byte, largoDeIdentificador/2)
	rand.Read(b)
	return hex.EncodeToString(b)
}

func idDeCookie(cabecera string) string {
	for par := range strings.SplitSeq(cabecera, ";") {
		nombre, id, _ := strings.Cut(strings.TrimSpace(par), "=")
		if nombre != cookieDeSesion {
			continue
		}
		if len(id) == largoDeIdentificador && strings.Trim(id, "0123456789abcdef") == "" {
			return id
		}
		return ""
	}
	return ""
}

type sesionesEnMemoria struct {
	cerrojo     sync.Mutex
	inactividad time.Duration
	maximo      int
	filas       map[string]*list.Element
	porUso      *list.List
}

type filaDeSesion struct {
	id     string
	datos  map[string]string
	tocada time.Time
}

func SesionesEnMemoria(inactividad time.Duration, maximo int) AlmacenDeSesiones {
	return &sesionesEnMemoria{inactividad: inactividad, maximo: maximo, filas: map[string]*list.Element{}, porUso: list.New()}
}

func (a *sesionesEnMemoria) quitar(e *list.Element) {
	delete(a.filas, e.Value.(*filaDeSesion).id)
	a.porUso.Remove(e)
}

func (a *sesionesEnMemoria) fila(id string) *filaDeSesion {
	for e := a.porUso.Front(); e != nil && time.Since(e.Value.(*filaDeSesion).tocada) > a.inactividad; e = a.porUso.Front() {
		a.quitar(e)
	}
	if e := a.filas[id]; e != nil {
		return e.Value.(*filaDeSesion)
	}
	return nil
}

func (a *sesionesEnMemoria) Crear(id string, datos map[string]string) error {
	a.cerrojo.Lock()
	defer a.cerrojo.Unlock()
	if a.fila(id) != nil {
		return errors.New("el identificador de sesión ya existe")
	}
	if a.porUso.Len() >= a.maximo {
		a.quitar(a.porUso.Front())
	}
	a.filas[id] = a.porUso.PushBack(&filaDeSesion{id, maps.Clone(datos), time.Now()})
	return nil
}

func (a *sesionesEnMemoria) Abrir(id string) (map[string]string, bool, error) {
	a.cerrojo.Lock()
	defer a.cerrojo.Unlock()
	f := a.fila(id)
	if f == nil {
		return nil, false, nil
	}
	f.tocada = time.Now()
	a.porUso.MoveToBack(a.filas[id])
	return maps.Clone(f.datos), true, nil
}

func (a *sesionesEnMemoria) Cambiar(id string, cambios map[string]*string) error {
	a.cerrojo.Lock()
	defer a.cerrojo.Unlock()
	f := a.fila(id)
	if f == nil {
		return nil
	}
	for clave, valor := range cambios {
		if valor == nil {
			delete(f.datos, clave)
		} else {
			f.datos[clave] = *valor
		}
	}
	return nil
}

func (a *sesionesEnMemoria) Renombrar(viejo, nuevo string) (bool, error) {
	a.cerrojo.Lock()
	defer a.cerrojo.Unlock()
	f := a.fila(viejo)
	if f == nil {
		return false, nil
	}
	a.filas[nuevo] = a.filas[viejo]
	delete(a.filas, viejo)
	f.id = nuevo
	return true, nil
}

func (a *sesionesEnMemoria) Borrar(id string) error {
	a.cerrojo.Lock()
	defer a.cerrojo.Unlock()
	if e := a.filas[id]; e != nil {
		a.quitar(e)
	}
	return nil
}
