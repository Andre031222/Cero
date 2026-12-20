package cero

import (
	"container/list"
	"math"
	"net/netip"
	"slices"
	"strconv"
	"strings"
	"sync"
	"time"
)

const clientesPorDefecto = 100_000

type cuentaLimite struct {
	clave  string
	usadas int
	desde  time.Time
}

type limitador struct {
	cerrojo sync.Mutex
	cupo    int
	ventana time.Duration
	maximo  int
	orden   *list.List
	cuentas map[string]*list.Element
	ahora   func() time.Time
}

func nuevoLimitador(cupo int, ventana time.Duration, maximo int) *limitador {
	return &limitador{
		cupo:    cupo,
		ventana: ventana,
		maximo:  maximo,
		orden:   list.New(),
		cuentas: map[string]*list.Element{},
		ahora:   time.Now,
	}
}

func (l *limitador) pedir(cliente string) (bool, [][2]string) {
	clave := claveDeCliente(cliente)
	ahora := l.ahora()
	l.cerrojo.Lock()
	for frente := l.orden.Front(); frente != nil; {
		c := frente.Value.(*cuentaLimite)
		if ahora.Sub(c.desde) <= l.ventana {
			break
		}
		siguiente := frente.Next()
		delete(l.cuentas, c.clave)
		l.orden.Remove(frente)
		frente = siguiente
	}
	elem, ok := l.cuentas[clave]
	if !ok {
		for len(l.cuentas) >= l.maximo && l.orden.Front() != nil {
			vieja := l.orden.Front()
			delete(l.cuentas, vieja.Value.(*cuentaLimite).clave)
			l.orden.Remove(vieja)
		}
		elem = l.orden.PushBack(&cuentaLimite{clave: clave, desde: ahora})
		l.cuentas[clave] = elem
	}
	c := elem.Value.(*cuentaLimite)
	c.usadas++
	usadas, desde := c.usadas, c.desde
	l.cerrojo.Unlock()

	extra := [][2]string{
		{"X-RateLimit-Limit", strconv.Itoa(l.cupo)},
		{"X-RateLimit-Remaining", strconv.Itoa(max(l.cupo-usadas, 0))},
	}
	if usadas <= l.cupo {
		return true, extra
	}
	espera := max(int(math.Ceil((l.ventana - ahora.Sub(desde)).Seconds())), 1)
	return false, append(extra, [2]string{"Retry-After", strconv.Itoa(espera)})
}

func (l *limitador) claves() int {
	l.cerrojo.Lock()
	defer l.cerrojo.Unlock()
	return len(l.cuentas)
}

func claveDeCliente(cliente string) string {
	dir, err := netip.ParseAddr(cliente)
	if err != nil {
		return cliente
	}
	dir = dir.WithZone("")
	if dir.Is4In6() {
		return dir.Unmap().String()
	}
	if dir.Is6() {
		return netip.PrefixFrom(dir, 64).Masked().String()
	}
	return dir.String()
}

func conCabeceras(r Respuesta, extra [][2]string) Respuesta {
	lista := slices.Clone(r.Cabeceras)
	cambiado := false
	for _, par := range extra {
		puesta := -1
		for i, c := range lista {
			if strings.EqualFold(c[0], par[0]) {
				puesta = i
				break
			}
		}
		if puesta < 0 {
			lista = append(lista, par)
			cambiado = true
		} else if strings.EqualFold(par[0], "vary") {
			lista[puesta][1] = lista[puesta][1] + ", " + par[1]
			cambiado = true
		}
	}
	if !cambiado {
		return r
	}
	r.Cabeceras = lista
	return r
}
