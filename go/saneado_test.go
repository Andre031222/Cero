package cero

import (
	"strings"
	"testing"
	"time"
)

var ataquesHTML = []string{
	"<script>alert(1)</script>",
	"<SCRIPT SRC=//x.pe/a.js></SCRIPT>",
	"<script>alert(1)",
	"<scr<script>ipt>alert(1)</script>",
	"<img src=x onerror=alert(1)>",
	"<img/onerror=alert(1) src=x>",
	"<IMG SRC=x OnErRoR=alert(1)>",
	"<svg onload=alert(1)>",
	"<body onload=alert(1)>",
	`<a href="javascript:alert(1)">x</a>`,
	"<a href=\" JaVa\tScRiPt:alert(1)\">x</a>",
	`<a href="&#106;avascript:alert(1)">x</a>`,
	`<a href="java&#x0A;script:alert(1)">x</a>`,
	`<iframe srcdoc="<script>alert(1)</script>"></iframe>`,
	"<iframe><iframe></iframe><script>alert(1)</script></iframe>",
	"<style>@import 'javascript:alert(1)';</style>",
	`<object data="javascript:alert(1)"></object>`,
	`<embed src="javascript:alert(1)">`,
	`<noscript><p title="</noscript><img src=x onerror=alert(1)>"></noscript>`,
	`<math><a xlink:href="javascript:alert(1)">x</a></math>`,
	`<div style="background:url(javascript:alert(1))">x</div>`,
	"<!--<script>alert(1)</script>-->",
	"<b onclick=alert(1)",
	`<a href="javascript&colon;alert(1)">x</a>`,
	"<<b></b>script>alert(1)<<b></b>/script>",
	"<<b>img src=x onerror=alert(1)>",
	"<<script>script>alert(1)<</script>/script>",
	"&lt;script&gt;alert(1)&lt;/script&gt;",
}

func TestSEG_023_EliminaPeligros(t *testing.T) {
	igual(t, SanearHTML("hola <script>alert(1)</script> mundo"), "hola  mundo", "script")
	igual(t, SanearHTML("a<style>body{}</style>b"), "ab", "style")
	igual(t, SanearHTML("a<iframe src=x></iframe>b"), "ab", "iframe")
	igual(t, SanearHTML(`<div onclick="malo()">x</div>`), "<div>x</div>", "onclick")
	igual(t, SanearHTML(`<a href="javascript:malo()">x</a>`), "<a>x</a>", "javascript:")
	for _, ataque := range ataquesHTML {
		limpio := SanearHTML(ataque)
		for i := 0; i < len(limpio); {
			lt := strings.IndexByte(limpio[i:], '<')
			if lt < 0 {
				break
			}
			pos := i + lt
			if pos+1 < len(limpio) && limpio[pos+1] == '/' {
				etiqueta, fin, ok := leerCierre(limpio, pos+2)
				if !ok || !etiquetasPermitidas[etiqueta] {
					t.Fatalf("ataque %q dejó cierre %q en %q", ataque, etiqueta, limpio)
				}
				i = fin
				continue
			}
			etiqueta, attrs, _, fin, ok := leerApertura(limpio, pos+1)
			if !ok || !etiquetasPermitidas[etiqueta] {
				t.Fatalf("ataque %q dejó etiqueta %q en %q", ataque, etiqueta, limpio)
			}
			for _, par := range attrs {
				if !atributosPermitidos[etiqueta][par[0]] {
					t.Fatalf("ataque %q dejó atributo %s.%s en %q", ataque, etiqueta, par[0], limpio)
				}
				if par[0] == "href" && !enlaceSeguro(decodificarEntidades(par[1])) {
					t.Fatalf("ataque %q dejó enlace inseguro %q en %q", ataque, par[1], limpio)
				}
			}
			i = fin
		}
	}
}

func TestSEG_024_ConservaMarcadoInocuo(t *testing.T) {
	for _, inocuo := range []string{
		"<p><b>hola</b></p>",
		"<ul><li>uno</li><li><i>dos</i></li></ul>",
		`<a href="https://x.pe/?a=1&amp;b=2" title="t">enlace</a>`,
		"uno<br>dos",
		"<blockquote><p><em>a</em> <strong>b</strong></p></blockquote>",
		"<pre><code>x = 1</code></pre>",
		"<ol><li>uno</li></ol><div><span>x</span></div>",
		"a &amp; b &lt; c",
		"texto sin marcado",
	} {
		igual(t, SanearHTML(inocuo), inocuo, inocuo)
	}
	igual(t, SanearHTML(`<a href="javascript:x()" title="t">y</a>`), `<a title="t">y</a>`, "solo quita href")
	igual(t, SanearHTML("<b><i>x</b>y</i>"), "<b><i>x</i></b>y", "cruces en orden")
	igual(t, SanearHTML("<b>sin cerrar"), "<b>sin cerrar</b>", "cierra al final")
}

func TestSEG_024_ProfundidadYEntradaHostil(t *testing.T) {
	prof := SanearHTML(strings.Repeat("<div>", 1000) + "x" + strings.Repeat("</div>", 1000))
	if strings.Count(prof, "<div>") > profundidadMaxima {
		t.Fatalf("superó la profundidad máxima: %d", strings.Count(prof, "<div>"))
	}
	igual(t, strings.Count(prof, "<div>"), strings.Count(prof, "</div>"), "equilibrada")
	inicio := time.Now()
	salida := SanearHTML(strings.Repeat("<b>", 100_000) + strings.Repeat("</i>", 50_000))
	if time.Since(inicio) > 5*time.Second {
		t.Fatalf("entrada hostil tardó demasiado: %v", time.Since(inicio))
	}
	igual(t, strings.Count(salida, "<"), strings.Count(salida, "</")*2, "equilibrada hostil")
}

func TestSEG_025_SanearTextoSinEtiquetasNiScript(t *testing.T) {
	igual(t, SanearTexto("<p>hola <b>mundo</b></p>"), "hola mundo", "texto plano")
	igual(t, SanearTexto("<script>alert(1)</script>texto"), "texto", "script")
	igual(t, SanearTexto("a<style>b{}</style><iframe>c</iframe>d"), "ad", "style e iframe")
	igual(t, SanearTexto("antes<script>alert(1)"), "antes", "script sin cerrar")
	igual(t, SanearTexto("<<b></b>script>alert(1)<<b></b>/script>"), "&lt;script&gt;alert(1)&lt;/script&gt;", "no se recompone")
	for _, ataque := range ataquesHTML {
		if strings.Contains(SanearTexto(ataque), "<") {
			t.Fatalf("ataque %q dejó '<' en %q", ataque, SanearTexto(ataque))
		}
	}
}

func TestSEG_026_SanearNombre(t *testing.T) {
	igual(t, SanearNombre("../../etc/passwd"), "passwd", "unix")
	igual(t, SanearNombre(`C:\temp\a.txt`), "a.txt", "windows")
	igual(t, SanearNombre(`..\..\windows/system32\a.dll`), "a.dll", "mixto")
	igual(t, SanearNombre("/etc/"), "archivo", "carpeta")
	for _, vacio := range []string{"", "...", "..", ".", "/", `\`, "   ", "\x00", "../"} {
		igual(t, SanearNombre(vacio), "archivo", vacio)
	}
	igual(t, SanearNombre("in forme;rm -rf.pdf"), "in_forme_rm_-rf.pdf", "raros")
	igual(t, SanearNombre("CON"), "_CON", "reservado")
	igual(t, SanearNombre("nul.txt"), "_nul.txt", "reservado con ext")
	igual(t, len(SanearNombre(strings.Repeat("a", 1000)+".pdf")), 255, "tope 255")
}
