import { performance } from "node:perf_hooks"
import type { Peticion } from "./peticion.ts"
import { Respuesta, json, texto } from "./respuesta.ts"

export type Nivel = "TRAZA" | "DEPURA" | "INFO" | "AVISO" | "ERROR" | "NADA"

const ORDEN: Record<Nivel, number> = {
  TRAZA: 0,
  DEPURA: 1,
  INFO: 2,
  AVISO: 3,
  ERROR: 4,
  NADA: 5,
}

export function interpolar(plantilla: string, valores: unknown[]): string {
  const partes = plantilla.split("{}")
  let salida = partes[0] ?? ""
  for (let i = 1; i < partes.length; i++) {
    salida += i - 1 < valores.length ? String(valores[i - 1]) : "{}"
    salida += partes[i] ?? ""
  }
  return salida
}

export function escaparControl(s: string): string {
  let out = ""
  for (const ch of s) {
    const code = ch.codePointAt(0) ?? 0
    if (code < 0x20 || code === 0x7f) out += `\\x${code.toString(16).padStart(2, "0")}`
    else out += ch
  }
  return out
}

export class Registrador {
  private minimo: Nivel
  private salida: (linea: string) => void

  constructor(minimo: Nivel = "INFO", salida: (linea: string) => void = (l) => console.error(l)) {
    this.minimo = minimo
    this.salida = salida
  }

  escribir(nivel: Nivel, origen: string, plantilla: string, fallo?: unknown, ...valores: unknown[]) {
    if (ORDEN[nivel] < ORDEN[this.minimo] || ORDEN[nivel] >= ORDEN.NADA) return
    let linea = `${new Date().toISOString()} ${nivel} ${origen} ${interpolar(plantilla, valores)}`
    if (fallo !== undefined) {
      const msg = fallo instanceof Error ? `${fallo.name}: ${fallo.message}` : String(fallo)
      linea += ` | ${msg}`
    }
    this.salida(escaparControl(linea))
  }
}

export class Salud {
  private comprobaciones: [string, () => boolean][] = []
  private arranque = performance.now()
  private publico: boolean

  constructor(publico = false) {
    this.publico = publico
  }

  comprobacion(nombre: string, comprobar: () => boolean): this {
    this.comprobaciones.push([nombre, comprobar])
    return this
  }

  vivo = (_peticion: Peticion): Respuesta =>
    json({ estado: "vivo", activo_ms: Math.floor(performance.now() - this.arranque) })

  listo = (_peticion: Peticion): Respuesta => {
    const detalle: Record<string, string> = {}
    let listo = true
    for (const [nombre, comprobar] of this.comprobaciones) {
      let estado: string
      try {
        estado = comprobar() ? "bien" : "mal"
      } catch (fallo) {
        const msg = fallo instanceof Error ? `${fallo.name}: ${fallo.message}` : String(fallo)
        estado = `mal: ${msg}`
      }
      detalle[nombre] = estado
      if (estado !== "bien") listo = false
    }
    const cuerpo = this.publico
      ? { estado: listo ? "listo" : "no listo" }
      : { estado: listo ? "listo" : "no listo", comprobaciones: detalle }
    return json(cuerpo, listo ? 200 : 503)
  }
}

function partir(camino: string): string[] {
  return camino.split("/").filter(Boolean)
}

function prefijos(caminos: string[]): string[][] {
  const lista = caminos.map(partir)
  if (lista.some((p) => p.length === 0)) throw new Error("ignorar la raíz ignoraría todas las rutas")
  return lista
}

function coincide(lista: string[][], camino: string): boolean {
  const partes = partir(camino)
  return lista.some((p) => p.length <= partes.length && p.every((seg, i) => partes[i] === seg))
}

type Serie = {
  peticiones: number
  errores: number
  sumaMs: number
  recientes: number[]
}

const SIN_RUTA = "(sin ruta)"
const MUESTRAS = 1024

function cuantil(ordenadas: number[], p: number): number {
  if (ordenadas.length === 0) return 0
  const idx = Math.ceil(p * ordenadas.length) - 1
  return ordenadas[Math.max(idx, 0)] ?? 0
}

function etiqueta(s: string): string {
  return s.replaceAll("\\", "\\\\").replaceAll("\"", "\\\"").replaceAll("\n", "\\n")
}

export class Metricas {
  private prefijos: string[][]
  private series = new Map<string, Serie>()
  private arranque = performance.now()

  constructor(...ignoradas: string[]) {
    this.prefijos = prefijos(ignoradas)
  }

  anotar(patron: string, camino: string, estado: number, ms: number) {
    if (coincide(this.prefijos, camino)) return
    const clave = patron || SIN_RUTA
    let serie = this.series.get(clave)
    if (!serie) {
      serie = { peticiones: 0, errores: 0, sumaMs: 0, recientes: [] }
      this.series.set(clave, serie)
    }
    serie.peticiones++
    if (estado >= 400) serie.errores++
    serie.sumaMs += ms
    if (serie.recientes.length >= MUESTRAS) serie.recientes.shift()
    serie.recientes.push(ms)
  }

  exponer = (_peticion: Peticion): Respuesta => {
    const entradas = [...this.series.entries()].sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0))
    let totalPeticiones = 0
    let totalErrores = 0
    for (const [, s] of entradas) {
      totalPeticiones += s.peticiones
      totalErrores += s.errores
    }
    const lineas: string[] = [
      "# HELP cero_requests_total Peticiones atendidas, por patrón de ruta",
      "# TYPE cero_requests_total counter",
    ]
    for (const [ruta, s] of entradas) {
      lineas.push(`cero_requests_total{ruta="${etiqueta(ruta)}"} ${s.peticiones}`)
    }
    lineas.push("# HELP cero_request_errors_total Respuestas 4xx o 5xx, por patrón de ruta")
    lineas.push("# TYPE cero_request_errors_total counter")
    for (const [ruta, s] of entradas) {
      lineas.push(`cero_request_errors_total{ruta="${etiqueta(ruta)}"} ${s.errores}`)
    }
    lineas.push("# HELP cero_all_requests_total Peticiones atendidas en total")
    lineas.push("# TYPE cero_all_requests_total counter")
    lineas.push(`cero_all_requests_total ${totalPeticiones}`)
    lineas.push("# HELP cero_all_request_errors_total Respuestas 4xx o 5xx en total")
    lineas.push("# TYPE cero_all_request_errors_total counter")
    lineas.push(`cero_all_request_errors_total ${totalErrores}`)
    lineas.push("# HELP cero_request_duration_ms Latencia en milisegundos")
    lineas.push("# TYPE cero_request_duration_ms summary")
    for (const [ruta, s] of entradas) {
      const et = etiqueta(ruta)
      const ordenadas = [...s.recientes].sort((a, b) => a - b)
      for (const [nombre, p] of [["0.5", 0.5], ["0.95", 0.95], ["0.99", 0.99]] as const) {
        lineas.push(`cero_request_duration_ms{ruta="${et}",quantile="${nombre}"} ${cuantil(ordenadas, p).toFixed(3)}`)
      }
      lineas.push(`cero_request_duration_ms_sum{ruta="${et}"} ${s.sumaMs.toFixed(3)}`)
      lineas.push(`cero_request_duration_ms_count{ruta="${et}"} ${s.peticiones}`)
    }
    lineas.push("# HELP cero_uptime_ms Milisegundos desde el arranque")
    lineas.push("# TYPE cero_uptime_ms gauge")
    lineas.push(`cero_uptime_ms ${Math.floor(performance.now() - this.arranque)}`)
    return texto(`${lineas.join("\n")}\n`).con("Content-Type", "text/plain; version=0.0.4; charset=utf-8")
  }
}

const MESES = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"]

function fechaClf(ahora = new Date()): string {
  const pad = (n: number) => String(n).padStart(2, "0")
  return `${pad(ahora.getUTCDate())}/${MESES[ahora.getUTCMonth()]}/${ahora.getUTCFullYear()}:${pad(ahora.getUTCHours())}:${pad(ahora.getUTCMinutes())}:${pad(ahora.getUTCSeconds())} +0000`
}

export class Acceso {
  private prefijos: string[][]
  private salida: (linea: string) => void

  constructor(salida: (linea: string) => void = (l) => console.error(l), ...ignoradas: string[]) {
    this.salida = salida
    this.prefijos = prefijos(ignoradas)
  }

  anotar(peticion: Peticion, estado: number, enviados: number) {
    if (coincide(this.prefijos, peticion.camino)) return
    const cliente = peticion.cliente || "-"
    const usuario = peticion.usuario || "-"
    const tam = enviados > 0 ? String(enviados) : "-"
    const linea = `${cliente} - ${usuario} [${fechaClf()}] "${peticion.verbo} ${peticion.destino} ${peticion.version}" ${estado} ${tam}`
    this.salida(escaparControl(linea))
  }
}
