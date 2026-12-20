package cero

import (
	"html"
	"regexp"
	"strings"
)

const profundidadMaxima = 100

var (
	etiquetasPermitidas = map[string]bool{
		"p": true, "b": true, "i": true, "em": true, "strong": true, "a": true,
		"ul": true, "ol": true, "li": true, "br": true, "code": true, "pre": true,
		"blockquote": true, "div": true, "span": true,
	}
	atributosPermitidos = map[string]map[string]bool{
		"a": {"href": true, "title": true},
	}
	esquemasPermitidos = map[string]bool{"http": true, "https": true, "mailto": true}
	conContenido       = map[string]bool{
		"script": true, "style": true, "template": true, "iframe": true, "frame": true,
		"frameset": true, "object": true, "embed": true, "applet": true, "svg": true,
		"math": true, "noscript": true, "noembed": true, "noframes": true, "xmp": true,
		"plaintext": true, "textarea": true, "select": true, "title": true,
	}
	etiquetasVacias = map[string]bool{
		"area": true, "base": true, "br": true, "col": true, "embed": true, "hr": true,
		"img": true, "input": true, "link": true, "meta": true, "source": true,
		"track": true, "wbr": true, "frame": true,
	}
	reservadosWindows = map[string]bool{
		"con": true, "prn": true, "aux": true, "nul": true,
		"com1": true, "com2": true, "com3": true, "com4": true, "com5": true,
		"com6": true, "com7": true, "com8": true, "com9": true,
		"lpt1": true, "lpt2": true, "lpt3": true, "lpt4": true, "lpt5": true,
		"lpt6": true, "lpt7": true, "lpt8": true, "lpt9": true,
	}
	reInvisible = regexp.MustCompile(`[\x00-\x20\x7f]+`)
	reEsquema   = regexp.MustCompile(`^([a-z][a-z0-9+.-]*):`)
	reSeguro    = regexp.MustCompile(`[^A-Za-z0-9._-]`)
)

func SanearHTML(entrada string) string {
	return sanear(entrada, true)
}

func SanearTexto(entrada string) string {
	return sanear(entrada, false)
}

func SanearNombre(entrada string) string {
	base := entrada
	for i := len(entrada) - 1; i >= 0; i-- {
		if entrada[i] == '/' || entrada[i] == '\\' {
			base = entrada[i+1:]
			break
		}
	}
	limpio := strings.Trim(reSeguro.ReplaceAllString(base, "_"), "._")
	if len(limpio) > 255 {
		limpio = limpio[:255]
	}
	if limpio == "" {
		return "archivo"
	}
	primero, _, _ := strings.Cut(limpio, ".")
	if reservadosWindows[strings.ToLower(primero)] {
		limpio = "_" + limpio
		if len(limpio) > 255 {
			limpio = limpio[:255]
		}
	}
	return limpio
}

type saneador struct {
	conMarcado bool
	dentro     int
	salida     strings.Builder
	abiertas   []string
	cuantas    map[string]int
}

func sanear(entrada string, conMarcado bool) string {
	s := saneador{conMarcado: conMarcado, cuantas: map[string]int{}}
	i := 0
	for i < len(entrada) {
		lt := strings.IndexByte(entrada[i:], '<')
		if lt < 0 {
			s.texto(entrada[i:])
			break
		}
		if lt > 0 {
			s.texto(entrada[i : i+lt])
		}
		pos := i + lt
		if strings.HasPrefix(entrada[pos:], "<!--") {
			fin := strings.Index(entrada[pos+4:], "-->")
			if fin < 0 {
				break
			}
			i = pos + 4 + fin + 3
			continue
		}
		if pos+1 >= len(entrada) {
			s.texto("<")
			break
		}
		next := entrada[pos+1]
		if next == '/' {
			etiqueta, fin, ok := leerCierre(entrada, pos+2)
			if !ok {
				i = pos + 1
				continue
			}
			s.cerrar(etiqueta)
			i = fin
			continue
		}
		if !esLetraASCII(next) {
			s.texto("<")
			i = pos + 1
			continue
		}
		etiqueta, attrs, autoCierre, fin, ok := leerApertura(entrada, pos+1)
		if !ok {
			break
		}
		s.abrir(etiqueta, attrs, autoCierre)
		i = fin
	}
	for j := len(s.abiertas) - 1; j >= 0; j-- {
		s.salida.WriteString("</")
		s.salida.WriteString(s.abiertas[j])
		s.salida.WriteByte('>')
	}
	return s.salida.String()
}

func (s *saneador) texto(datos string) {
	if s.dentro > 0 {
		return
	}
	dec := decodificarEntidades(datos)
	for _, r := range dec {
		switch r {
		case '&':
			s.salida.WriteString("&amp;")
		case '<':
			s.salida.WriteString("&lt;")
		case '>':
			s.salida.WriteString("&gt;")
		default:
			s.salida.WriteRune(r)
		}
	}
}

func (s *saneador) abrir(etiqueta string, attrs [][2]string, autoCierre bool) {
	if conContenido[etiqueta] || s.dentro > 0 {
		if conContenido[etiqueta] && !etiquetasVacias[etiqueta] && !autoCierre {
			s.dentro++
		}
		return
	}
	if !s.conMarcado || !etiquetasPermitidas[etiqueta] {
		return
	}
	vacia := etiquetasVacias[etiqueta]
	if !vacia && len(s.abiertas) >= profundidadMaxima {
		return
	}
	s.salida.WriteByte('<')
	s.salida.WriteString(etiqueta)
	permitidos := atributosPermitidos[etiqueta]
	for _, par := range attrs {
		nombre := par[0]
		if !permitidos[nombre] {
			continue
		}
		valor := decodificarEntidades(par[1])
		if nombre == "href" && !enlaceSeguro(valor) {
			continue
		}
		s.salida.WriteByte(' ')
		s.salida.WriteString(nombre)
		s.salida.WriteString(`="`)
		s.salida.WriteString(html.EscapeString(valor))
		s.salida.WriteByte('"')
	}
	s.salida.WriteByte('>')
	if !vacia {
		s.abiertas = append(s.abiertas, etiqueta)
		s.cuantas[etiqueta]++
		if autoCierre {
			s.cerrar(etiqueta)
		}
	}
}

func (s *saneador) cerrar(etiqueta string) {
	if s.dentro > 0 {
		if conContenido[etiqueta] {
			s.dentro--
		}
		return
	}
	if s.cuantas[etiqueta] == 0 {
		return
	}
	for {
		n := len(s.abiertas) - 1
		cima := s.abiertas[n]
		s.abiertas = s.abiertas[:n]
		s.cuantas[cima]--
		s.salida.WriteString("</")
		s.salida.WriteString(cima)
		s.salida.WriteByte('>')
		if cima == etiqueta {
			return
		}
	}
}

func enlaceSeguro(valor string) bool {
	limpio := strings.ToLower(reInvisible.ReplaceAllString(valor, ""))
	m := reEsquema.FindStringSubmatch(limpio)
	return m == nil || esquemasPermitidos[m[1]]
}

func decodificarEntidades(texto string) string {
	return html.UnescapeString(strings.ReplaceAll(texto, "&colon;", ":"))
}

func esLetraASCII(b byte) bool {
	return (b >= 'a' && b <= 'z') || (b >= 'A' && b <= 'Z')
}

func esNombreEtiqueta(b byte) bool {
	return esLetraASCII(b) || (b >= '0' && b <= '9') || b == '-' || b == '_' || b == ':'
}

func esEspacioHTML(b byte) bool {
	return b == ' ' || b == '\t' || b == '\n' || b == '\r' || b == '\f' || b == '/'
}

func leerCierre(s string, i int) (string, int, bool) {
	inicio := i
	for i < len(s) && esNombreEtiqueta(s[i]) {
		i++
	}
	etiqueta := strings.ToLower(s[inicio:i])
	fin := strings.IndexByte(s[i:], '>')
	if fin < 0 {
		return "", len(s), false
	}
	return etiqueta, i + fin + 1, etiqueta != ""
}

func leerApertura(s string, i int) (string, [][2]string, bool, int, bool) {
	inicio := i
	for i < len(s) && esNombreEtiqueta(s[i]) {
		i++
	}
	etiqueta := strings.ToLower(s[inicio:i])
	var attrs [][2]string
	autoCierre := false
	for i < len(s) {
		for i < len(s) && (s[i] == ' ' || s[i] == '\t' || s[i] == '\n' || s[i] == '\r' || s[i] == '\f') {
			i++
		}
		if i >= len(s) {
			return "", nil, false, len(s), false
		}
		if s[i] == '>' {
			return etiqueta, attrs, autoCierre, i + 1, true
		}
		if s[i] == '/' {
			autoCierre = true
			i++
			continue
		}
		autoCierre = false
		n0 := i
		for i < len(s) && !esEspacioHTML(s[i]) && s[i] != '=' && s[i] != '>' {
			i++
		}
		nombre := strings.ToLower(s[n0:i])
		for i < len(s) && (s[i] == ' ' || s[i] == '\t' || s[i] == '\n' || s[i] == '\r' || s[i] == '\f') {
			i++
		}
		valor := ""
		if i < len(s) && s[i] == '=' {
			i++
			for i < len(s) && (s[i] == ' ' || s[i] == '\t' || s[i] == '\n' || s[i] == '\r' || s[i] == '\f') {
				i++
			}
			if i >= len(s) {
				return "", nil, false, len(s), false
			}
			if s[i] == '"' || s[i] == '\'' {
				comilla := s[i]
				i++
				v0 := i
				for i < len(s) && s[i] != comilla {
					i++
				}
				if i >= len(s) {
					return "", nil, false, len(s), false
				}
				valor = s[v0:i]
				i++
			} else {
				v0 := i
				for i < len(s) && s[i] != ' ' && s[i] != '\t' && s[i] != '\n' && s[i] != '\r' && s[i] != '\f' && s[i] != '>' {
					i++
				}
				valor = s[v0:i]
			}
		}
		if nombre != "" {
			attrs = append(attrs, [2]string{nombre, valor})
		} else if i < len(s) {
			i++
		}
	}
	return "", nil, false, len(s), false
}
