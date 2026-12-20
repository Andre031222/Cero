package cero

import (
	"fmt"
	"sort"
	"strings"
)

const (
	h2ErrNinguno         = 0x0
	h2ErrProtocolo       = 0x1
	h2ErrInterno         = 0x2
	h2ErrControlDeFlujo  = 0x3
	h2ErrFlujoCerrado    = 0x5
	h2ErrTamano          = 0x6
	h2ErrRechazado       = 0x7
	h2ErrCancelado       = 0x8
	h2ErrCompresion      = 0x9
	h2ErrCalma           = 0xB
	h2MaxCampos          = 256
	h2HuffmanEOS         = 256
)

type falloH2 struct {
	codigo uint32
	motivo string
}

func (f falloH2) Error() string { return f.motivo }

type parHpack struct {
	nombre string
	valor  string
}

var estaticaHpack = []parHpack{
	{":authority", ""}, {":method", "GET"}, {":method", "POST"}, {":path", "/"},
	{":path", "/index.html"}, {":scheme", "http"}, {":scheme", "https"}, {":status", "200"},
	{":status", "204"}, {":status", "206"}, {":status", "304"}, {":status", "400"},
	{":status", "404"}, {":status", "500"}, {"accept-charset", ""},
	{"accept-encoding", "gzip, deflate"}, {"accept-language", ""}, {"accept-ranges", ""},
	{"accept", ""}, {"access-control-allow-origin", ""}, {"age", ""}, {"allow", ""},
	{"authorization", ""}, {"cache-control", ""}, {"content-disposition", ""},
	{"content-encoding", ""}, {"content-language", ""}, {"content-length", ""},
	{"content-location", ""}, {"content-range", ""}, {"content-type", ""}, {"cookie", ""},
	{"date", ""}, {"etag", ""}, {"expect", ""}, {"expires", ""}, {"from", ""}, {"host", ""},
	{"if-match", ""}, {"if-modified-since", ""}, {"if-none-match", ""}, {"if-range", ""},
	{"if-unmodified-since", ""}, {"last-modified", ""}, {"link", ""}, {"location", ""},
	{"max-forwards", ""}, {"proxy-authenticate", ""}, {"proxy-authorization", ""}, {"range", ""},
	{"referer", ""}, {"refresh", ""}, {"retry-after", ""}, {"server", ""}, {"set-cookie", ""},
	{"strict-transport-security", ""}, {"transfer-encoding", ""}, {"user-agent", ""},
	{"vary", ""}, {"via", ""}, {"www-authenticate", ""},
}

var largosHuffman = [257]int{
	13, 23, 28, 28, 28, 28, 28, 28, 28, 24, 30, 28, 28, 30, 28, 28, 28, 28, 28, 28, 28, 28, 30, 28,
	28, 28, 28, 28, 28, 28, 28, 28, 6, 10, 10, 12, 13, 6, 8, 11, 10, 10, 8, 11, 8, 6, 6, 6, 5, 5, 5,
	6, 6, 6, 6, 6, 6, 6, 7, 8, 15, 6, 12, 10, 13, 6, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7,
	7, 7, 7, 7, 7, 7, 8, 7, 8, 13, 19, 13, 14, 6, 15, 5, 6, 5, 6, 5, 6, 6, 6, 5, 7, 7, 6, 6, 6, 5,
	6, 7, 6, 5, 5, 6, 7, 7, 7, 7, 7, 15, 11, 14, 13, 28, 20, 22, 20, 20, 22, 22, 22, 23, 22, 23, 23,
	23, 23, 23, 24, 23, 24, 24, 22, 23, 24, 23, 23, 23, 23, 21, 22, 23, 22, 23, 23, 24, 22, 21, 20,
	22, 22, 23, 23, 21, 23, 22, 22, 24, 21, 22, 23, 23, 21, 21, 22, 21, 23, 22, 23, 23, 20, 22, 22,
	22, 23, 22, 22, 23, 26, 26, 20, 19, 22, 23, 22, 25, 26, 26, 26, 27, 27, 26, 24, 25, 19, 21, 26,
	27, 27, 26, 27, 24, 21, 21, 26, 26, 28, 27, 27, 27, 20, 24, 20, 21, 22, 21, 21, 23, 22, 22, 25,
	25, 24, 24, 26, 23, 26, 27, 26, 26, 27, 27, 27, 27, 27, 28, 27, 27, 27, 27, 27, 26, 30,
}

var (
	codigosHuffman  [257]uint32
	destinosHuffman []int
	salidasHuffman  [][]byte
	finalesHuffman  map[int]bool
	exactosHpack    map[parHpack]int
	nombresHpack    map[string]int
)

func init() {
	orden := make([]int, len(largosHuffman))
	minLargo := largosHuffman[0]
	for i := range orden {
		orden[i] = i
		if largosHuffman[i] < minLargo {
			minLargo = largosHuffman[i]
		}
	}
	sort.Slice(orden, func(i, j int) bool {
		a, b := orden[i], orden[j]
		if largosHuffman[a] != largosHuffman[b] {
			return largosHuffman[a] < largosHuffman[b]
		}
		return a < b
	})
	codigo := uint32(0)
	anterior := minLargo
	primero := true
	for _, s := range orden {
		if primero {
			codigo = 0
			primero = false
		} else {
			codigo = (codigo + 1) << (largosHuffman[s] - anterior)
		}
		anterior = largosHuffman[s]
		codigosHuffman[s] = codigo
	}

	arbol := [][2]int{{0, 0}}
	for s := range 257 {
		c := codigosHuffman[s]
		l := largosHuffman[s]
		nodo := 0
		for b := l - 1; b > 0; b-- {
			bit := (c >> b) & 1
			if arbol[nodo][bit] == 0 {
				arbol[nodo][bit] = len(arbol)
				arbol = append(arbol, [2]int{0, 0})
			}
			nodo = arbol[nodo][bit]
		}
		arbol[nodo][c&1] = -s - 1
	}

	finalesHuffman = map[int]bool{0: true}
	nodo := 0
	for range 7 {
		nodo = arbol[nodo][1]
		finalesHuffman[nodo] = true
	}

	destinosHuffman = make([]int, len(arbol)*16)
	salidasHuffman = make([][]byte, len(arbol)*16)
	for desde := range len(arbol) {
		for medio := range 16 {
			cur := desde
			var texto []byte
			for b := 3; b >= 0; b-- {
				sig := arbol[cur][(medio>>b)&1]
				if sig == -h2HuffmanEOS-1 {
					cur = -1
					break
				}
				if sig > 0 {
					cur = sig
				} else {
					texto = append(texto, byte(-sig-1))
					cur = 0
				}
			}
			idx := desde<<4 | medio
			destinosHuffman[idx] = cur
			salidasHuffman[idx] = texto
		}
	}

	exactosHpack = make(map[parHpack]int, len(estaticaHpack))
	nombresHpack = make(map[string]int, len(estaticaHpack))
	for i := len(estaticaHpack) - 1; i >= 0; i-- {
		p := estaticaHpack[i]
		exactosHpack[p] = i + 1
		nombresHpack[p.nombre] = i + 1
	}
}

func costeHpack(p parHpack) int {
	return len(p.nombre) + len(p.valor) + 32
}

type decodificadorHpack struct {
	maximo  int
	tope    int
	lista   int
	tabla   []parHpack
	ocupado int
}

func nuevoDecodificadorHpack(maximo, lista int) *decodificadorHpack {
	return &decodificadorHpack{maximo: maximo, tope: maximo, lista: lista}
}

func (d *decodificadorHpack) decodificar(bloque []byte) ([]parHpack, error) {
	var campos []parHpack
	tamano := 0
	i := 0
	alPrincipio := true
	for i < len(bloque) {
		octeto := bloque[i]
		var campo parHpack
		var err error
		switch {
		case octeto&0x80 != 0:
			var indice int
			indice, i, err = leerEnteroHpack(bloque, i, 7)
			if err != nil {
				return nil, err
			}
			campo, err = d.buscar(indice)
			if err != nil {
				return nil, err
			}
		case octeto&0x40 != 0:
			campo, i, err = d.literal(bloque, i, 6)
			if err != nil {
				return nil, err
			}
			d.meter(campo)
		case octeto&0x20 != 0:
			if !alPrincipio {
				return nil, falloH2{h2ErrCompresion, "actualización de tabla fuera del principio del bloque"}
			}
			var nuevo int
			nuevo, i, err = leerEnteroHpack(bloque, i, 5)
			if err != nil {
				return nil, err
			}
			if err := d.redimensionar(nuevo); err != nil {
				return nil, err
			}
			continue
		default:
			campo, i, err = d.literal(bloque, i, 4)
			if err != nil {
				return nil, err
			}
		}
		alPrincipio = false
		tamano += costeHpack(campo)
		campos = append(campos, campo)
		if tamano > d.lista {
			return nil, falloH2{h2ErrCalma, "la lista de cabeceras se pasa del máximo al expandirse"}
		}
		if len(campos) > h2MaxCampos {
			return nil, falloH2{h2ErrCalma, "más campos de los que se admiten"}
		}
	}
	return campos, nil
}

func (d *decodificadorHpack) redimensionar(nuevo int) error {
	if nuevo > d.maximo {
		return falloH2{h2ErrCompresion, "actualización de tabla mayor que la negociada"}
	}
	d.tope = nuevo
	d.desalojar(0)
	return nil
}

func (d *decodificadorHpack) meter(campo parHpack) {
	sitio := costeHpack(campo)
	d.desalojar(sitio)
	if sitio <= d.tope {
		d.tabla = append([]parHpack{campo}, d.tabla...)
		d.ocupado += sitio
	}
}

func (d *decodificadorHpack) desalojar(sitio int) {
	for len(d.tabla) > 0 && d.ocupado+sitio > d.tope {
		ultimo := d.tabla[len(d.tabla)-1]
		d.tabla = d.tabla[:len(d.tabla)-1]
		d.ocupado -= costeHpack(ultimo)
	}
}

func (d *decodificadorHpack) buscar(indice int) (parHpack, error) {
	if indice > 0 && indice <= len(estaticaHpack) {
		return estaticaHpack[indice-1], nil
	}
	din := indice - len(estaticaHpack)
	if din > 0 && din <= len(d.tabla) {
		return d.tabla[din-1], nil
	}
	return parHpack{}, falloH2{h2ErrCompresion, fmt.Sprintf("índice de HPACK fuera de la tabla: %d", indice)}
}

func (d *decodificadorHpack) literal(bloque []byte, i, bits int) (parHpack, int, error) {
	indice, next, err := leerEnteroHpack(bloque, i, bits)
	if err != nil {
		return parHpack{}, 0, err
	}
	i = next
	var nombre string
	if indice != 0 {
		par, err := d.buscar(indice)
		if err != nil {
			return parHpack{}, 0, err
		}
		nombre = par.nombre
	} else {
		nombre, i, err = d.cadena(bloque, i)
		if err != nil {
			return parHpack{}, 0, err
		}
	}
	valor, i, err := d.cadena(bloque, i)
	if err != nil {
		return parHpack{}, 0, err
	}
	return parHpack{nombre, valor}, i, nil
}

func (d *decodificadorHpack) cadena(bloque []byte, i int) (string, int, error) {
	if i >= len(bloque) {
		return "", 0, falloH2{h2ErrCompresion, "cadena HPACK cortada"}
	}
	huffman := bloque[i]&0x80 != 0
	largo, next, err := leerEnteroHpack(bloque, i, 7)
	if err != nil {
		return "", 0, err
	}
	i = next
	if largo > len(bloque)-i {
		return "", 0, falloH2{h2ErrCompresion, "cadena HPACK cortada"}
	}
	estimado := largo
	if huffman {
		estimado = largo * 8 / 30
	}
	if estimado > d.lista {
		return "", 0, falloH2{h2ErrCalma, "una cadena que no cabe en la lista de cabeceras"}
	}
	crudo := bloque[i : i+largo]
	if huffman {
		texto, err := descomprimirHuffman(crudo)
		return texto, i + largo, err
	}
	return stringLatin1(crudo), i + largo, nil
}

func leerEnteroHpack(bloque []byte, i, bits int) (int, int, error) {
	mascara := (1 << bits) - 1
	valor := int(bloque[i]) & mascara
	i++
	if valor < mascara {
		return valor, i, nil
	}
	desplazamiento := 0
	for {
		if i >= len(bloque) {
			return 0, 0, falloH2{h2ErrCompresion, "entero HPACK cortado"}
		}
		if desplazamiento > 28 {
			return 0, 0, falloH2{h2ErrCompresion, "entero HPACK demasiado grande"}
		}
		octeto := bloque[i]
		i++
		valor += int(octeto&0x7F) << desplazamiento
		desplazamiento += 7
		if octeto&0x80 == 0 {
			return valor, i, nil
		}
	}
}

func stringLatin1(b []byte) string {
	var sb strings.Builder
	sb.Grow(len(b))
	for _, c := range b {
		sb.WriteRune(rune(c))
	}
	return sb.String()
}

func bytesLatin1(s string) []byte {
	out := make([]byte, 0, len(s))
	for _, r := range s {
		if r > 0xFF {
			out = append(out, '?')
		} else {
			out = append(out, byte(r))
		}
	}
	return out
}

func descomprimirHuffman(datos []byte) (string, error) {
	var salida []byte
	nodo := 0
	for _, octeto := range datos {
		for _, medio := range [2]int{int(octeto >> 4), int(octeto & 0xF)} {
			salto := nodo<<4 | medio
			nodo = destinosHuffman[salto]
			if nodo < 0 {
				return "", falloH2{h2ErrCompresion, "EOS dentro de una cadena Huffman"}
			}
			salida = append(salida, salidasHuffman[salto]...)
		}
	}
	if !finalesHuffman[nodo] {
		return "", falloH2{h2ErrCompresion, "relleno Huffman de ocho bits o más, o que no son unos"}
	}
	return stringLatin1(salida), nil
}

func comprimirHuffman(datos []byte) []byte {
	var salida []byte
	var acumulado uint64
	bits := 0
	for _, s := range datos {
		l := largosHuffman[s]
		acumulado = acumulado<<l | uint64(codigosHuffman[s])
		bits += l
		for bits >= 8 {
			bits -= 8
			salida = append(salida, byte(acumulado>>bits))
		}
		acumulado &= (uint64(1) << bits) - 1
	}
	if bits > 0 {
		resto := 8 - bits
		salida = append(salida, byte((acumulado<<resto)|((uint64(1)<<resto)-1)))
	}
	return salida
}

func escribirEnteroHpack(dst []byte, valor, bits int, bandera byte) []byte {
	mascara := (1 << bits) - 1
	if valor < mascara {
		return append(dst, bandera|byte(valor))
	}
	dst = append(dst, bandera|byte(mascara))
	valor -= mascara
	for valor >= 0x80 {
		dst = append(dst, byte(valor&0x7F|0x80))
		valor >>= 7
	}
	return append(dst, byte(valor))
}

func escribirTextoHpack(dst []byte, texto string) []byte {
	crudo := bytesLatin1(texto)
	comprimido := comprimirHuffman(crudo)
	if len(comprimido) < len(crudo) {
		dst = escribirEnteroHpack(dst, len(comprimido), 7, 0x80)
		return append(dst, comprimido...)
	}
	dst = escribirEnteroHpack(dst, len(crudo), 7, 0)
	return append(dst, crudo...)
}

func codificarHpack(campos []parHpack) []byte {
	var salida []byte
	for _, p := range campos {
		if idx, ok := exactosHpack[p]; ok {
			salida = escribirEnteroHpack(salida, idx, 7, 0x80)
			continue
		}
		if idx, ok := nombresHpack[p.nombre]; ok {
			salida = escribirEnteroHpack(salida, idx, 4, 0)
		} else {
			salida = append(salida, 0)
			salida = escribirTextoHpack(salida, p.nombre)
		}
		salida = escribirTextoHpack(salida, p.valor)
	}
	return salida
}
