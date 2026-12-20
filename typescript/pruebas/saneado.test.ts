import assert from "node:assert/strict"
import { test } from "node:test"
import { sanearHtml, sanearNombre, sanearTexto } from "../cero/indice.ts"
import { ATRIBUTOS, PERMITIDAS, PROFUNDIDAD, decodificar, enlaceSeguro, leerApertura, leerCierre } from "../cero/saneado.ts"

const ATAQUES = [
  "<script>alert(1)</script>",
  "<SCRIPT SRC=//x.pe/a.js></SCRIPT>",
  "<script>alert(1)",
  "<scr<script>ipt>alert(1)</script>",
  "<img src=x onerror=alert(1)>",
  "<img/onerror=alert(1) src=x>",
  "<IMG SRC=x OnErRoR=alert(1)>",
  "<svg onload=alert(1)>",
  "<body onload=alert(1)>",
  '<a href="javascript:alert(1)">x</a>',
  '<a href=" JaVa\tScRiPt:alert(1)">x</a>',
  '<a href="&#106;avascript:alert(1)">x</a>',
  '<a href="java&#x0A;script:alert(1)">x</a>',
  '<iframe srcdoc="<script>alert(1)</script>"></iframe>',
  "<iframe><iframe></iframe><script>alert(1)</script></iframe>",
  "<style>@import 'javascript:alert(1)';</style>",
  '<object data="javascript:alert(1)"></object>',
  '<embed src="javascript:alert(1)">',
  '<noscript><p title="</noscript><img src=x onerror=alert(1)>"></noscript>',
  '<math><a xlink:href="javascript:alert(1)">x</a></math>',
  '<div style="background:url(javascript:alert(1))">x</div>',
  "<!--<script>alert(1)</script>-->",
  "<b onclick=alert(1)",
  '<a href="javascript&colon;alert(1)">x</a>',
  "<<b></b>script>alert(1)<<b></b>/script>",
  "<<b>img src=x onerror=alert(1)>",
  "<<script>script>alert(1)<</script>/script>",
  "&lt;script&gt;alert(1)&lt;/script&gt;",
]

test("SEG-023 elimina script, style, iframe, manejadores y javascript:", () => {
  assert.equal(sanearHtml("hola <script>alert(1)</script> mundo"), "hola  mundo")
  assert.equal(sanearHtml("a<style>body{}</style>b"), "ab")
  assert.equal(sanearHtml("a<iframe src=x></iframe>b"), "ab")
  assert.equal(sanearHtml('<div onclick="malo()">x</div>'), "<div>x</div>")
  assert.equal(sanearHtml('<a href="javascript:malo()">x</a>'), "<a>x</a>")
  for (const ataque of ATAQUES) {
    const limpio = sanearHtml(ataque)
    let i = 0
    while (i < limpio.length) {
      const lt = limpio.indexOf("<", i)
      if (lt < 0) break
      if (limpio[lt + 1] === "/") {
        const cierre = leerCierre(limpio, lt + 2)
        assert.ok(cierre.ok && PERMITIDAS.has(cierre.etiqueta), `${ataque} -> ${limpio}`)
        i = cierre.fin
        continue
      }
      const ap = leerApertura(limpio, lt + 1)
      assert.ok(ap.ok && PERMITIDAS.has(ap.etiqueta), `${ataque} -> ${limpio}`)
      for (const [nombre, valor] of ap.attrs) {
        assert.ok(ATRIBUTOS[ap.etiqueta]?.has(nombre), `${ataque} -> ${ap.etiqueta}.${nombre}`)
        if (nombre === "href") assert.ok(enlaceSeguro(decodificar(valor)), `${ataque} -> ${valor}`)
      }
      i = ap.fin
    }
  }
})

test("SEG-024 conserva el marcado inocuo", () => {
  for (const inocuo of [
    "<p><b>hola</b></p>",
    "<ul><li>uno</li><li><i>dos</i></li></ul>",
    '<a href="https://x.pe/?a=1&amp;b=2" title="t">enlace</a>',
    "uno<br>dos",
    "<blockquote><p><em>a</em> <strong>b</strong></p></blockquote>",
    "<pre><code>x = 1</code></pre>",
    "<ol><li>uno</li></ol><div><span>x</span></div>",
    "a &amp; b &lt; c",
    "texto sin marcado",
  ]) {
    assert.equal(sanearHtml(inocuo), inocuo)
  }
  assert.equal(sanearHtml('<a href="javascript:x()" title="t">y</a>'), '<a title="t">y</a>')
  assert.equal(sanearHtml("<b><i>x</b>y</i>"), "<b><i>x</i></b>y")
  assert.equal(sanearHtml("<b>sin cerrar"), "<b>sin cerrar</b>")
})

test("SEG-024 profundidad y entrada hostil", () => {
  const prof = sanearHtml("<div>".repeat(1000) + "x" + "</div>".repeat(1000))
  const aperturas = prof.split("<div>").length - 1
  const cierres = prof.split("</div>").length - 1
  assert.ok(aperturas <= PROFUNDIDAD)
  assert.equal(aperturas, cierres)
  const inicio = performance.now()
  const salida = sanearHtml("<b>".repeat(100_000) + "</i>".repeat(50_000))
  assert.ok(performance.now() - inicio < 5000)
  assert.equal(salida.split("<").length - 1, (salida.split("</").length - 1) * 2)
})

test("SEG-025 sanearTexto quita etiquetas sin dejar script", () => {
  assert.equal(sanearTexto("<p>hola <b>mundo</b></p>"), "hola mundo")
  assert.equal(sanearTexto("<script>alert(1)</script>texto"), "texto")
  assert.equal(sanearTexto("a<style>b{}</style><iframe>c</iframe>d"), "ad")
  assert.equal(sanearTexto("antes<script>alert(1)"), "antes")
  assert.equal(sanearTexto("<<b></b>script>alert(1)<<b></b>/script>"), "&lt;script&gt;alert(1)&lt;/script&gt;")
  for (const ataque of ATAQUES) assert.ok(!sanearTexto(ataque).includes("<"), ataque)
})

test("SEG-026 sanearNombre", () => {
  assert.equal(sanearNombre("../../etc/passwd"), "passwd")
  assert.equal(sanearNombre("C:\\temp\\a.txt"), "a.txt")
  assert.equal(sanearNombre("..\\..\\windows/system32\\a.dll"), "a.dll")
  assert.equal(sanearNombre("/etc/"), "archivo")
  for (const vacio of ["", "...", "..", ".", "/", "\\", "   ", "\x00", "../"]) {
    assert.equal(sanearNombre(vacio), "archivo", JSON.stringify(vacio))
  }
  assert.equal(sanearNombre("in forme;rm -rf.pdf"), "in_forme_rm_-rf.pdf")
  assert.equal(sanearNombre("CON"), "_CON")
  assert.equal(sanearNombre("nul.txt"), "_nul.txt")
  assert.equal(sanearNombre("a".repeat(1000) + ".pdf").length, 255)
})
