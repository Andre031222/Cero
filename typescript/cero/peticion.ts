import { Rechazo } from "./errores.ts"
import { Acumulado, type Lector } from "./lector.ts"
import type { Sesion } from "./sesion.ts"

export const METODOS = ["DELETE", "GET", "HEAD", "OPTIONS", "PATCH", "POST", "PUT", "TRACE"]
export const LIMITE_LINEA = 8192
export const LIMITE_CABECERAS = 100
export const LIMITE_CABEZA = 64 * 1024
export const LIMITE_CUERPO = 10 * 1024 * 1024

const TOKEN = new Set("!#$%&'*+-.^_`|~0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ")
const VERSION = /^HTTP\/[0-9]\.[0-9]$/
const DIGITOS = /^[0-9]+$/
const HEXADECIMAL = /^[0-9A-Fa-f]+$/
const DESTINO = /^[\x21-\x7e]+$/
const CONTROL = /[\x00-\x08\x0a-\x1f\x7f]/
const BLANCOS = /^[ \t]+|[ \t]+$/g
const VACIO: Buffer = Buffer.alloc(0)

export type Cabeceras = [string, string][]

export const esToken = (texto: string) => texto.length > 0 && [...texto].every((c) => TOKEN.has(c))

function partir(verbo: string, destino: string): [string, string] {
  if (destino === "*") {
    if (verbo !== "OPTIONS") throw new Rechazo(400, "el destino * solo vale para OPTIONS")
    return ["*", ""]
  }
  if (!DESTINO.test(destino)) throw new Rechazo(400, "destino con caracteres no admitidos")
  const sinAutoridad = destino.replace(/^https?:\/\/[^/?#]*/i, "")
  if (sinAutoridad !== destino) destino = sinAutoridad.startsWith("/") ? sinAutoridad : `/${sinAutoridad}`
  if (!destino.startsWith("/")) throw new Rechazo(400, "destino mal formado")
  const [sinFragmento = ""] = destino.split("#")
  const corte = sinFragmento.indexOf("?")
  const camino = corte < 0 ? sinFragmento : sinFragmento.slice(0, corte)
  if (camino.includes("//")) throw new Rechazo(400, "camino mal formado")
  return [camino, corte < 0 ? "" : sinFragmento.slice(corte + 1)]
}

export class Peticion {
  verbo: string
  destino: string
  camino: string
  consulta: string
  version: string
  cabeceras: Cabeceras
  cuerpo: Buffer
  variables: Record<string, string> = {}
  segura = false
  cliente = ""
  usuario = ""
  patron = ""
  abierta: Sesion | undefined

  constructor(verbo: string, destino: string, cabeceras: Cabeceras = [], cuerpo = VACIO, version = "HTTP/1.1") {
    const [camino, consulta] = partir(verbo, destino)
    this.verbo = verbo
    this.destino = destino
    this.camino = camino
    this.consulta = consulta
    this.version = version
    this.cabeceras = cabeceras.map(([nombre, valor]) => [nombre.toLowerCase(), valor])
    this.cuerpo = cuerpo
  }

  sesion(): Sesion {
    if (!this.abierta) throw new Error("esta petición no tiene sesión: un aviso no la usa")
    return this.abierta
  }

  todas(nombre: string): string[] {
    const buscado = nombre.toLowerCase()
    return this.cabeceras.filter(([n]) => n === buscado).map(([, v]) => v)
  }

  cabecera(nombre: string): string | undefined {
    const valores = this.todas(nombre)
    return valores.length ? valores.join(", ") : undefined
  }

  variable(nombre: string): string | undefined {
    return this.variables[nombre]
  }

  variableEntero(nombre: string): number {
    const crudo = this.variable(nombre) ?? ""
    if (!/^-?[0-9]+$/.test(crudo)) throw new Rechazo(400, `la variable ${nombre} debe ser un entero`)
    return Number(crudo)
  }

  variableNumero(nombre: string): number {
    const crudo = this.variable(nombre) ?? ""
    const valor = Number(crudo)
    if (!crudo.trim() || !Number.isFinite(valor)) throw new Rechazo(400, `la variable ${nombre} debe ser un número`)
    return valor
  }

  variableBool(nombre: string): boolean {
    const crudo = (this.variable(nombre) ?? "").toLowerCase()
    if (crudo === "true" || crudo === "1" || crudo === "si" || crudo === "sí") return true
    if (crudo === "false" || crudo === "0" || crudo === "no") return false
    throw new Rechazo(400, `la variable ${nombre} debe ser booleana`)
  }

  parametro(nombre: string, defecto?: string): string | undefined {
    const params = new URLSearchParams(this.consulta)
    return params.has(nombre) ? params.get(nombre) ?? "" : defecto
  }

  texto(): string {
    return this.cuerpo.toString("utf8")
  }

  json(): unknown {
    try {
      return JSON.parse(this.texto())
    } catch {
      throw new Rechazo(400, "el cuerpo no es JSON válido")
    }
  }

  persistente(): boolean {
    const conexion = (this.cabecera("connection") ?? "").split(",").map((t) => t.trim().toLowerCase())
    if (conexion.includes("close")) return false
    if (this.version === "HTTP/1.1") return true
    return conexion.includes("keep-alive") && this.cabecera("transfer-encoding") === undefined
  }
}

function campo(linea: string): [string, string] {
  if (linea[0] === " " || linea[0] === "\t") throw new Rechazo(400, "cabecera plegada")
  const dosPuntos = linea.indexOf(":")
  const nombre = dosPuntos < 0 ? "" : linea.slice(0, dosPuntos)
  if (!esToken(nombre)) throw new Rechazo(400, "nombre de cabecera mal formado")
  const valor = linea.slice(dosPuntos + 1).replace(BLANCOS, "")
  if (CONTROL.test(valor)) throw new Rechazo(400, "valor de cabecera con caracteres de control")
  return [nombre, valor]
}

export async function leerCabecera(lector: Lector): Promise<Peticion | null> {
  const primera = await lector.linea(LIMITE_LINEA, 431)
  if (primera === null) return null
  const partes = primera.split(" ")
  if (partes.length !== 3 || partes.some((p) => !p)) throw new Rechazo(400, "línea de petición mal formada")
  const [verbo = "", destino = "", version = ""] = partes
  if (!esToken(verbo)) throw new Rechazo(400, "método mal formado")
  if (!VERSION.test(version)) throw new Rechazo(400, "versión mal formada")
  if (version !== "HTTP/1.1" && version !== "HTTP/1.0") throw new Rechazo(505, "versión no admitida")
  if (!METODOS.includes(verbo)) throw new Rechazo(501, "método no implementado")

  const cabeceras: Cabeceras = []
  let ocupa = primera.length
  for (;;) {
    const linea = await lector.linea(LIMITE_LINEA, 431)
    if (linea === null) throw new Rechazo(400, "la conexión se cerró en las cabeceras")
    if (linea === "") break
    ocupa += linea.length + 2
    if (ocupa > LIMITE_CABEZA) throw new Rechazo(431, "las cabeceras ocupan demasiado")
    if (cabeceras.length === LIMITE_CABECERAS) throw new Rechazo(431, "demasiadas cabeceras")
    cabeceras.push(campo(linea))
  }

  const peticion = new Peticion(verbo, destino, cabeceras, VACIO, version)
  const hosts = peticion.todas("host")
  if (hosts.length > 1 || (version === "HTTP/1.1" && !hosts.length)) throw new Rechazo(400, "Host ausente o duplicado")
  if (hosts.some((h) => /[ \t]/.test(h))) throw new Rechazo(400, "Host con espacios")
  return peticion
}

export type Forma = number | "chunked"

function longitud(peticion: Peticion, limite: number): number {
  const valores = peticion.todas("content-length")
  if (!valores.length) return 0
  const elementos = new Set(valores.join(",").split(",").map((v) => v.replace(BLANCOS, "")))
  const [unico = ""] = elementos
  if (elementos.size !== 1 || !DIGITOS.test(unico)) throw new Rechazo(400, "Content-Length inválido")
  return dentroDelTope(Number(unico), limite)
}

function dentroDelTope(n: number, limite: number): number {
  if (!(n <= limite)) throw new Rechazo(413, "cuerpo demasiado grande")
  return n
}

export function encuadre(peticion: Peticion, limite = LIMITE_CUERPO): Forma {
  const codificaciones = peticion.cabecera("transfer-encoding")
  if (codificaciones === undefined) return longitud(peticion, limite)
  if (peticion.todas("content-length").length) throw new Rechazo(400, "Content-Length y Transfer-Encoding juntos")
  const lista = codificaciones.split(",").map((c) => c.trim().toLowerCase()).filter((c) => c)
  if (lista.at(-1) !== "chunked" || lista.filter((c) => c === "chunked").length !== 1) {
    throw new Rechazo(400, "chunked debe ser la última codificación")
  }
  if (lista.length !== 1) throw new Rechazo(501, "codificación de transferencia no implementada")
  return "chunked"
}

export async function leerCuerpo(lector: Lector, forma: Forma, limite = LIMITE_CUERPO): Promise<Buffer> {
  if (forma !== "chunked") return lector.leer(forma)
  lector.contar(2 * limite)
  const cuerpo = new Acumulado(limite)
  for (;;) {
    const linea = lector.lineaLista(LIMITE_LINEA, 400) ?? (await lector.linea(LIMITE_LINEA, 400))
    if (linea === null) throw new Rechazo(400, "la conexión se cerró en un trozo")
    const puntoYComa = linea.indexOf(";")
    const tamano = (puntoYComa < 0 ? linea : linea.slice(0, puntoYComa)).replace(/[ \t]+$/, "")
    const extension = puntoYComa < 0 ? "" : linea.slice(puntoYComa)
    if (!HEXADECIMAL.test(tamano) || CONTROL.test(extension)) throw new Rechazo(400, "línea de trozo mal formada")
    const n = dentroDelTope(parseInt(tamano, 16), limite - cuerpo.total)
    if (n === 0) break
    const copiado = lector.copiar(cuerpo, n)
    if (copiado < n) await lector.leerEn(cuerpo, n - copiado)
    if ((lector.lineaLista(2, 400) ?? (await lector.linea(2, 400))) !== "") throw new Rechazo(400, "trozo sin CRLF al final")
  }
  for (let i = 0; i <= LIMITE_CABECERAS; i++) {
    const linea = await lector.linea(LIMITE_LINEA, 400)
    if (linea === null) throw new Rechazo(400, "la conexión se cerró en los trailers")
    if (linea === "") {
      lector.soltar()
      return cuerpo.contenido()
    }
    campo(linea)
  }
  throw new Rechazo(431, "demasiados trailers")
}
