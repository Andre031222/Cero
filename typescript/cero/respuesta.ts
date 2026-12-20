import { esToken, type Cabeceras } from "./peticion.ts"
import { sanearNombre } from "./saneado.ts"

const FRASES: Record<number, string> = {
  200: "OK", 201: "Created", 202: "Accepted", 204: "No Content", 301: "Moved Permanently", 302: "Found",
  303: "See Other", 304: "Not Modified", 307: "Temporary Redirect", 308: "Permanent Redirect",
  400: "Bad Request", 401: "Unauthorized", 403: "Forbidden", 404: "Not Found", 405: "Method Not Allowed",
  408: "Request Timeout", 409: "Conflict", 413: "Content Too Large", 415: "Unsupported Media Type",
  417: "Expectation Failed", 422: "Unprocessable Content", 429: "Too Many Requests",
  431: "Request Header Fields Too Large", 500: "Internal Server Error", 501: "Not Implemented",
  503: "Service Unavailable", 505: "HTTP Version Not Supported",
}
const ENCUADRE = new Set(["content-length", "transfer-encoding", "connection"])
const PROHIBIDOS = /[^\t\x20-\x7e\x80-\xff]/
const NO_VISIBLE = /[^\x21-\x7e]/gu
const UNICAS = new Set(["content-type", "date"])

export class Respuesta {
  estado: number
  cabeceras: Cabeceras
  cuerpo: Buffer

  constructor(estado = 200, cabeceras: Cabeceras = [], cuerpo: Buffer = Buffer.alloc(0)) {
    this.estado = estado
    this.cabeceras = cabeceras
    this.cuerpo = cuerpo
  }

  con(nombre: string, valor: string): this {
    const buscado = nombre.toLowerCase()
    if (UNICAS.has(buscado)) this.cabeceras = this.cabeceras.filter(([n]) => n.toLowerCase() !== buscado)
    this.cabeceras.push([nombre, valor])
    return this
  }
}

export function texto(contenido: string, estado = 200): Respuesta {
  return new Respuesta(estado, [["Content-Type", "text/plain; charset=utf-8"]], Buffer.from(contenido))
}

export function json(valor: unknown, estado = 200): Respuesta {
  const escrito = JSON.stringify(valor)
  if (escrito === undefined) throw new TypeError("ese valor no se puede escribir como JSON")
  return new Respuesta(estado, [["Content-Type", "application/json"]], Buffer.from(escrito))
}

export function redirigir(destino: string, estado = 302): Respuesta {
  return new Respuesta(estado, [["Location", destino.replace(NO_VISIBLE, encodeURIComponent)]])
}

export function descarga(cuerpo: Buffer, nombre: string, tipo = "application/octet-stream"): Respuesta {
  return new Respuesta(
    200,
    [
      ["Content-Type", tipo],
      ["Content-Disposition", `attachment; filename="${sanearNombre(nombre)}"`],
    ],
    cuerpo,
  )
}

const esPar = (par: unknown) => Array.isArray(par) && par.length === 2 && par.every((v) => typeof v === "string")

export function comoRespuesta(valor: unknown): Respuesta {
  if (valor instanceof Respuesta) {
    comprobar(valor)
    return valor
  }
  if (valor === undefined || valor === null) return new Respuesta(204)
  if (typeof valor === "string") return texto(valor)
  if (valor instanceof Uint8Array) {
    const octetos = Buffer.from(valor.buffer, valor.byteOffset, valor.byteLength)
    return new Respuesta(200, [["Content-Type", "application/octet-stream"]], octetos)
  }
  return json(valor)
}

export class Imposible extends Error {}

function comprobar(respuesta: Respuesta) {
  const { estado, cabeceras, cuerpo } = respuesta
  if (!Number.isInteger(estado) || estado < 200 || estado > 599) throw new Imposible(`estado imposible: ${estado}`)
  if (!Buffer.isBuffer(cuerpo)) throw new Imposible("el cuerpo de la respuesta no son octetos")
  if (!Array.isArray(cabeceras) || !cabeceras.every(esPar)) throw new Imposible("las cabeceras tienen que ser pares de cadenas")
  for (const [nombre, valor] of cabeceras) {
    if (!esToken(nombre) || PROHIBIDOS.test(valor)) throw new Imposible(`cabecera de respuesta imposible: ${JSON.stringify(nombre)}`)
  }
}

export function serializar(respuesta: Respuesta, sinCuerpo = false, conexion?: string): Buffer[] {
  comprobar(respuesta)
  const { estado, cabeceras, cuerpo } = respuesta
  const lineas = [`HTTP/1.1 ${estado} ${FRASES[estado] ?? ""}`]
  if (!cabeceras.some(([n]) => n.toLowerCase() === "date")) lineas.push(`Date: ${new Date().toUTCString()}`)
  for (const [nombre, valor] of cabeceras) {
    if (!ENCUADRE.has(nombre.toLowerCase())) lineas.push(`${nombre}: ${valor}`)
  }
  const llevaCuerpo = estado !== 204 && estado !== 304
  if (llevaCuerpo) lineas.push(`Content-Length: ${cuerpo.length}`)
  if (conexion) lineas.push(`Connection: ${conexion}`)
  const cabeza = Buffer.from(lineas.join("\r\n") + "\r\n\r\n", "latin1")
  return llevaCuerpo && !sinCuerpo && cuerpo.length ? [cabeza, cuerpo] : [cabeza]
}
