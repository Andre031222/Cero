import { esToken, type Cabeceras } from "./peticion.ts"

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

export class Respuesta {
  estado: number
  cabeceras: Cabeceras
  cuerpo: Buffer

  constructor(estado = 200, cabeceras: Cabeceras = [], cuerpo: Buffer = Buffer.alloc(0)) {
    this.estado = estado
    this.cabeceras = cabeceras
    this.cuerpo = cuerpo
  }

  static texto(contenido: string, estado = 200): Respuesta {
    return new Respuesta(estado, [["Content-Type", "text/plain; charset=utf-8"]], Buffer.from(contenido))
  }

  static json(valor: unknown, estado = 200): Respuesta {
    const texto = JSON.stringify(valor)
    if (texto === undefined) throw new TypeError("ese valor no se puede escribir como JSON")
    return new Respuesta(estado, [["Content-Type", "application/json"]], Buffer.from(texto))
  }

  static redirigir(destino: string, estado = 302): Respuesta {
    return new Respuesta(estado, [["Location", destino.replace(NO_VISIBLE, encodeURIComponent)]])
  }

  con(nombre: string, valor: string): this {
    this.cabeceras.push([nombre, valor])
    return this
  }
}

export function comoRespuesta(valor: unknown): Respuesta {
  if (valor instanceof Respuesta) return valor
  if (valor === undefined || valor === null) return new Respuesta(204)
  if (typeof valor === "string") return Respuesta.texto(valor)
  if (valor instanceof Uint8Array) {
    const octetos = Buffer.from(valor.buffer, valor.byteOffset, valor.byteLength)
    return new Respuesta(200, [["Content-Type", "application/octet-stream"]], octetos)
  }
  return Respuesta.json(valor)
}

export function serializar(respuesta: Respuesta, sinCuerpo = false, conexion?: string): Buffer[] {
  const { estado, cuerpo } = respuesta
  if (!Number.isInteger(estado) || estado < 100 || estado > 599) throw new Error(`estado imposible: ${estado}`)
  if (!Buffer.isBuffer(cuerpo)) throw new Error("el cuerpo de la respuesta no son octetos")
  const lineas = [`HTTP/1.1 ${estado} ${FRASES[estado] ?? ""}`, `Date: ${new Date().toUTCString()}`]
  for (const [nombre, valor] of respuesta.cabeceras) {
    if (!esToken(nombre) || PROHIBIDOS.test(valor)) throw new Error(`cabecera de respuesta imposible: ${JSON.stringify(nombre)}`)
    if (!ENCUADRE.has(nombre.toLowerCase())) lineas.push(`${nombre}: ${valor}`)
  }
  const llevaCuerpo = estado !== 204 && estado !== 304
  if (llevaCuerpo) lineas.push(`Content-Length: ${cuerpo.length}`)
  if (conexion) lineas.push(`Connection: ${conexion}`)
  const cabeza = Buffer.from(lineas.join("\r\n") + "\r\n\r\n", "latin1")
  return llevaCuerpo && !sinCuerpo && cuerpo.length ? [cabeza, cuerpo] : [cabeza]
}
