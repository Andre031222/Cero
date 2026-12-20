import type { Cabeceras } from "./peticion.ts"

export type OpcionesCors = {
  credenciales?: boolean
  metodos?: string[]
  cabeceras?: string[]
  maxAge?: number
}

export class Cors {
  private origenes: Set<string>
  private todos: boolean
  private credenciales: boolean
  private metodos: string[]
  private cabeceras: string[]
  private maxAge: number

  constructor(origenes: string | string[], opciones: OpcionesCors = {}) {
    this.origenes = new Set(typeof origenes === "string" ? [origenes] : origenes)
    this.todos = this.origenes.has("*")
    this.credenciales = opciones.credenciales ?? false
    if (this.credenciales && this.todos) {
      throw new RangeError("CORS con credenciales necesita una lista de orígenes, no el comodín")
    }
    this.metodos = opciones.metodos ?? ["GET", "HEAD", "POST", "PUT", "PATCH", "DELETE"]
    this.cabeceras = opciones.cabeceras ?? ["Content-Type", "X-CSRF-Token"]
    this.maxAge = opciones.maxAge ?? 600
  }

  private admite(metodo: string, pedidas: string | undefined): boolean {
    if (!this.metodos.includes(metodo)) return false
    const permitidas = new Set(this.cabeceras.map((c) => c.toLowerCase()))
    for (const parte of (pedidas ?? "").split(",")) {
      const nombre = parte.trim().toLowerCase()
      if (nombre && !permitidas.has(nombre)) return false
    }
    return true
  }

  decidir(
    verbo: string,
    origen: string | undefined,
    metodoPedido: string | undefined,
    cabecerasPedidas: string | undefined,
  ): { estado: number | undefined; cabeceras: Cabeceras } {
    const cabeceras: Cabeceras = [["Vary", "Origin"]]
    const preflight = verbo === "OPTIONS" && origen !== undefined && metodoPedido !== undefined
    if (origen === undefined) return { estado: undefined, cabeceras }
    if (!this.todos && !this.origenes.has(origen)) {
      return { estado: preflight ? 403 : undefined, cabeceras }
    }
    if (preflight && !this.admite(metodoPedido, cabecerasPedidas)) {
      return { estado: 403, cabeceras }
    }
    cabeceras.push(["Access-Control-Allow-Origin", this.todos ? "*" : origen])
    if (this.credenciales) cabeceras.push(["Access-Control-Allow-Credentials", "true"])
    if (!preflight) return { estado: undefined, cabeceras }
    cabeceras.push(
      ["Access-Control-Allow-Methods", this.metodos.join(", ")],
      ["Access-Control-Allow-Headers", this.cabeceras.join(", ")],
      ["Access-Control-Max-Age", String(this.maxAge)],
    )
    return { estado: 204, cabeceras }
  }
}
