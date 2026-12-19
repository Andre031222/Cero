import type { Peticion } from "./peticion.ts"

export type Accion = (peticion: Peticion) => unknown

export type Resolucion =
  | { tipo: "resuelta"; accion: Accion; variables: Record<string, string>; patron: string; topeAviso?: number }
  | { tipo: "no-encontrada" }
  | { tipo: "no-permitida"; verbos: string[] }

export function trozos(camino: string): string[] {
  let inicio = 0
  let fin = camino.length
  while (inicio < fin && camino[inicio] === "/") inicio++
  while (fin > inicio && camino[fin - 1] === "/") fin--
  return inicio === fin ? [] : camino.slice(inicio, fin).split("/")
}

const esVariable = (segmento: string) => segmento.startsWith("{")

export class Patron {
  texto: string
  segmentos: string[]
  comodin: boolean

  constructor(texto: string) {
    if (!texto.startsWith("/")) throw new Error(`el patrón ${texto} debe empezar por /`)
    this.texto = texto
    this.segmentos = trozos(texto)
    this.segmentos.forEach((segmento, i) => {
      if (segmento === "*") {
        if (i !== this.segmentos.length - 1) throw new Error(`el comodín de ${texto} solo puede ir al final`)
      } else if (segmento.includes("{") || segmento.includes("}")) {
        const nombre = segmento.slice(1, -1)
        const bien = segmento.startsWith("{") && segmento.endsWith("}") && nombre && !/[{}*]/.test(nombre)
        if (!bien) throw new Error(`variable mal formada en ${texto}: ${segmento}`)
      } else if (!segmento || segmento.includes("*")) {
        throw new Error(`segmento mal formado en ${texto}: ${segmento}`)
      }
    })
    this.comodin = this.segmentos.at(-1) === "*"
  }

  casar(camino: string): Record<string, string> | null {
    const partes = trozos(camino)
    const fijos = this.comodin ? this.segmentos.slice(0, -1) : this.segmentos
    if (this.comodin ? partes.length <= fijos.length : partes.length !== fijos.length) return null
    const variables: Record<string, string> = {}
    for (const [i, segmento] of fijos.entries()) {
      const trozo = partes[i]
      if (esVariable(segmento)) {
        if (!trozo) return null
        variables[segmento.slice(1, -1)] = trozo
      } else if (segmento !== trozo) {
        return null
      }
    }
    if (this.comodin) variables["*"] = partes.slice(fijos.length).join("/")
    return variables
  }

  peso(): number[] {
    return this.segmentos.map((s) => (s === "*" ? 2 : esVariable(s) ? 1 : 0))
  }
}

function comparar(a: number[], b: number[]): number {
  for (let i = 0; i < Math.min(a.length, b.length); i++) {
    const diferencia = (a[i] ?? 0) - (b[i] ?? 0)
    if (diferencia) return diferencia
  }
  return a.length - b.length
}

type Ruta = { verbo: string; patron: Patron; accion: Accion; topeAviso?: number }

export class Router {
  rutas: Ruta[] = []

  agregar(verbo: string, texto: string, accion: Accion, topeAviso?: number): this {
    const patron = new Patron(texto)
    const forma = (p: Patron) => p.segmentos.map((s) => (esVariable(s) ? "{}" : s)).join("/")
    if (this.rutas.some((r) => r.verbo === verbo && forma(r.patron) === forma(patron))) throw new Error(`ruta duplicada: ${verbo} ${texto}`)
    this.rutas.push(topeAviso === undefined ? { verbo, patron, accion } : { verbo, patron, accion, topeAviso })
    return this
  }

  resolver(verbo: string, camino: string): Resolucion {
    const casan = this.rutas.flatMap((ruta) => {
      const variables = ruta.patron.casar(camino)
      return variables ? [{ ...ruta, variables }] : []
    })
    if (!casan.length) return { tipo: "no-encontrada" }
    for (const buscado of verbo === "HEAD" ? ["HEAD", "GET"] : [verbo]) {
      const candidatos = casan.filter((c) => c.verbo === buscado)
      if (candidatos.length) {
        const mejor = candidatos.reduce((a, b) => (comparar(b.patron.peso(), a.patron.peso()) < 0 ? b : a))
        const { accion, variables, patron, topeAviso } = mejor
        return { tipo: "resuelta", accion, variables, patron: patron.texto, ...(topeAviso === undefined ? {} : { topeAviso }) }
      }
    }
    const verbos = new Set(casan.map((c) => c.verbo))
    if (verbos.has("GET")) verbos.add("HEAD")
    return { tipo: "no-permitida", verbos: [...verbos].sort() }
  }
}
