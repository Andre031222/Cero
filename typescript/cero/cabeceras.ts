import type { Cabeceras as ListaCabeceras } from "./peticion.ts"

export type OpcionesCabeceras = {
  enmarcado?: string | null
  csp?: string | null
  hsts?: string | null
}

export class Cabeceras {
  enmarcado: string | null
  csp: string | null
  hsts: string | null

  constructor(opciones: OpcionesCabeceras = {}) {
    this.enmarcado = opciones.enmarcado === undefined ? "DENY" : opciones.enmarcado
    this.csp = opciones.csp ?? null
    this.hsts = opciones.hsts === undefined ? "max-age=31536000; includeSubDomains" : opciones.hsts
  }

  para(segura: boolean): ListaCabeceras {
    const lista: ListaCabeceras = [
      ["X-Content-Type-Options", "nosniff"],
      ["Referrer-Policy", "strict-origin-when-cross-origin"],
      ["Permissions-Policy", "camera=(), microphone=(), geolocation=()"],
    ]
    if (this.enmarcado) lista.push(["X-Frame-Options", this.enmarcado])
    if (segura && this.hsts) lista.push(["Strict-Transport-Security", this.hsts])
    if (this.csp) lista.push(["Content-Security-Policy", this.csp])
    return lista
  }
}
