export const PROFUNDIDAD = 100

export const PERMITIDAS = new Set([
  "p", "b", "i", "em", "strong", "a", "ul", "ol", "li", "br", "code", "pre",
  "blockquote", "div", "span",
])
export const ATRIBUTOS: Record<string, Set<string>> = {
  a: new Set(["href", "title"]),
}
const ESQUEMAS = new Set(["http", "https", "mailto"])
const CON_CONTENIDO = new Set([
  "script", "style", "template", "iframe", "frame", "frameset", "object", "embed",
  "applet", "svg", "math", "noscript", "noembed", "noframes", "xmp", "plaintext",
  "textarea", "select", "title",
])
const VACIAS = new Set([
  "area", "base", "br", "col", "embed", "hr", "img", "input", "link", "meta", "source",
  "track", "wbr", "frame",
])
const RESERVADOS = new Set([
  "con", "prn", "aux", "nul",
  "com1", "com2", "com3", "com4", "com5", "com6", "com7", "com8", "com9",
  "lpt1", "lpt2", "lpt3", "lpt4", "lpt5", "lpt6", "lpt7", "lpt8", "lpt9",
])
const INVISIBLE = /[\x00-\x20\x7f]+/g
const ESQUEMA = /^([a-z][a-z0-9+.-]*):/
const NO_SEGURO = /[^A-Za-z0-9._-]/g
const ENTIDADES: Record<string, string> = {
  amp: "&", lt: "<", gt: ">", quot: '"', apos: "'", colon: ":",
}

export function sanearHtml(entrada: string): string {
  return sanear(entrada, true)
}

export function sanearTexto(entrada: string): string {
  return sanear(entrada, false)
}

export function sanearNombre(entrada: string): string {
  const partes = entrada.split(/[/\\]/)
  const base = partes[partes.length - 1] ?? ""
  let limpio = base.replace(NO_SEGURO, "_").replace(/^[._]+|[._]+$/g, "").slice(0, 255)
  if (!limpio) return "archivo"
  const primero = (limpio.split(".")[0] ?? "").toLowerCase()
  if (RESERVADOS.has(primero)) limpio = ("_" + limpio).slice(0, 255)
  return limpio
}

export function enlaceSeguro(valor: string): boolean {
  const m = ESQUEMA.exec(valor.replace(INVISIBLE, "").toLowerCase())
  return !m || ESQUEMAS.has(m[1]!)
}

export function decodificar(texto: string): string {
  return texto.replace(/&(#x[0-9a-fA-F]+|#[0-9]+|[a-zA-Z]+);/g, (todo, cuerpo: string) => {
    if (cuerpo.startsWith("#x") || cuerpo.startsWith("#X")) {
      const code = parseInt(cuerpo.slice(2), 16)
      return Number.isFinite(code) && code >= 0 && code <= 0x10ffff ? String.fromCodePoint(code) : todo
    }
    if (cuerpo.startsWith("#")) {
      const code = parseInt(cuerpo.slice(1), 10)
      return Number.isFinite(code) && code >= 0 && code <= 0x10ffff ? String.fromCodePoint(code) : todo
    }
    return ENTIDADES[cuerpo.toLowerCase()] ?? todo
  })
}

function escaparTexto(datos: string): string {
  return decodificar(datos).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;")
}

function escaparAtributo(valor: string): string {
  return valor.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;")
}

const esLetra = (c: number) => (c >= 97 && c <= 122) || (c >= 65 && c <= 90)
const esNombre = (c: number) => esLetra(c) || (c >= 48 && c <= 57) || c === 45 || c === 95 || c === 58
const esEspacio = (c: number) => c === 32 || c === 9 || c === 10 || c === 13 || c === 12

export function leerCierre(s: string, i: number): { etiqueta: string; fin: number; ok: boolean } {
  const inicio = i
  while (i < s.length && esNombre(s.charCodeAt(i))) i++
  const etiqueta = s.slice(inicio, i).toLowerCase()
  const fin = s.indexOf(">", i)
  if (fin < 0) return { etiqueta: "", fin: s.length, ok: false }
  return { etiqueta, fin: fin + 1, ok: etiqueta.length > 0 }
}

export function leerApertura(
  s: string,
  i: number,
): { etiqueta: string; attrs: [string, string][]; autoCierre: boolean; fin: number; ok: boolean } {
  const inicio = i
  while (i < s.length && esNombre(s.charCodeAt(i))) i++
  const etiqueta = s.slice(inicio, i).toLowerCase()
  const attrs: [string, string][] = []
  let autoCierre = false
  while (i < s.length) {
    while (i < s.length && esEspacio(s.charCodeAt(i))) i++
    if (i >= s.length) return { etiqueta: "", attrs, autoCierre: false, fin: s.length, ok: false }
    if (s[i] === ">") return { etiqueta, attrs, autoCierre, fin: i + 1, ok: true }
    if (s[i] === "/") {
      autoCierre = true
      i++
      continue
    }
    autoCierre = false
    const n0 = i
    while (i < s.length && !esEspacio(s.charCodeAt(i)) && s[i] !== "/" && s[i] !== "=" && s[i] !== ">") i++
    const nombre = s.slice(n0, i).toLowerCase()
    while (i < s.length && esEspacio(s.charCodeAt(i))) i++
    let valor = ""
    if (i < s.length && s[i] === "=") {
      i++
      while (i < s.length && esEspacio(s.charCodeAt(i))) i++
      if (i >= s.length) return { etiqueta: "", attrs, autoCierre: false, fin: s.length, ok: false }
      if (s[i] === '"' || s[i] === "'") {
        const comilla = s[i++]!
        const v0 = i
        while (i < s.length && s[i] !== comilla) i++
        if (i >= s.length) return { etiqueta: "", attrs, autoCierre: false, fin: s.length, ok: false }
        valor = s.slice(v0, i)
        i++
      } else {
        const v0 = i
        while (i < s.length && !esEspacio(s.charCodeAt(i)) && s[i] !== ">") i++
        valor = s.slice(v0, i)
      }
    }
    if (nombre) attrs.push([nombre, valor])
    else if (i < s.length) i++
  }
  return { etiqueta: "", attrs, autoCierre: false, fin: s.length, ok: false }
}

function sanear(entrada: string, conMarcado: boolean): string {
  const salida: string[] = []
  const abiertas: string[] = []
  const cuantas = new Map<string, number>()
  let dentro = 0

  const cerrar = (etiqueta: string) => {
    if (dentro > 0) {
      if (CON_CONTENIDO.has(etiqueta)) dentro--
      return
    }
    if (!cuantas.get(etiqueta)) return
    while (true) {
      const cima = abiertas.pop()!
      cuantas.set(cima, (cuantas.get(cima) ?? 1) - 1)
      salida.push(`</${cima}>`)
      if (cima === etiqueta) return
    }
  }

  const abrir = (etiqueta: string, attrs: [string, string][], autoCierre: boolean) => {
    if (CON_CONTENIDO.has(etiqueta) || dentro > 0) {
      if (CON_CONTENIDO.has(etiqueta) && !VACIAS.has(etiqueta) && !autoCierre) dentro++
      return
    }
    if (!conMarcado || !PERMITIDAS.has(etiqueta)) return
    const vacia = VACIAS.has(etiqueta)
    if (!vacia && abiertas.length >= PROFUNDIDAD) return
    const partes = [etiqueta]
    const admitidos = ATRIBUTOS[etiqueta]
    if (admitidos) {
      for (const [nombre, crudo] of attrs) {
        if (!admitidos.has(nombre)) continue
        const valor = decodificar(crudo)
        if (nombre === "href" && !enlaceSeguro(valor)) continue
        partes.push(`${nombre}="${escaparAtributo(valor)}"`)
      }
    }
    salida.push(`<${partes.join(" ")}>`)
    if (!vacia) {
      abiertas.push(etiqueta)
      cuantas.set(etiqueta, (cuantas.get(etiqueta) ?? 0) + 1)
      if (autoCierre) cerrar(etiqueta)
    }
  }

  let i = 0
  while (i < entrada.length) {
    const lt = entrada.indexOf("<", i)
    if (lt < 0) {
      if (dentro === 0) salida.push(escaparTexto(entrada.slice(i)))
      break
    }
    if (lt > i && dentro === 0) salida.push(escaparTexto(entrada.slice(i, lt)))
    if (entrada.startsWith("<!--", lt)) {
      const fin = entrada.indexOf("-->", lt + 4)
      if (fin < 0) break
      i = fin + 3
      continue
    }
    if (lt + 1 >= entrada.length) {
      if (dentro === 0) salida.push("&lt;")
      break
    }
    if (entrada[lt + 1] === "/") {
      const cierre = leerCierre(entrada, lt + 2)
      if (!cierre.ok) {
        i = lt + 1
        continue
      }
      cerrar(cierre.etiqueta)
      i = cierre.fin
      continue
    }
    if (!esLetra(entrada.charCodeAt(lt + 1))) {
      if (dentro === 0) salida.push("&lt;")
      i = lt + 1
      continue
    }
    const ap = leerApertura(entrada, lt + 1)
    if (!ap.ok) break
    abrir(ap.etiqueta, ap.attrs, ap.autoCierre)
    i = ap.fin
  }
  while (abiertas.length > 0) salida.push(`</${abiertas.pop()!}>`)
  return salida.join("")
}
