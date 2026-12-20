import { randomBytes, timingSafeEqual } from "node:crypto"
import type { Peticion } from "./peticion.ts"

type Quizas<T> = T | Promise<T>
export type Datos = Record<string, string>
export type Cambios = Record<string, string | null>

export interface AlmacenSesiones {
  crear(id: string, datos: Datos): Quizas<void>
  abrir(id: string): Quizas<Datos | undefined>
  cambiar(id: string, cambios: Cambios): Quizas<void>
  renombrar(viejo: string, nuevo: string): Quizas<boolean>
  borrar(id: string): Quizas<void>
}

const GALLETA = "cero_sid"
const CSRF = "csrf"
const ID = /^[0-9a-f]{64}$/

export const identificador = () => randomBytes(32).toString("hex")

export function idDeGalleta(peticion: Peticion): string | undefined {
  const par = peticion.todas("cookie").flatMap((g) => g.split(";")).map((p) => p.trim()).find((p) => p.startsWith(`${GALLETA}=`))
  const id = par?.slice(GALLETA.length + 1)
  return id !== undefined && ID.test(id) ? id : undefined
}

export class Sesion {
  private id: string
  private datos: Map<string, string>
  private cambios = new Map<string, string | null>()
  private original: string | undefined
  private invalidada = false

  constructor(original?: string, datos: Datos = {}) {
    this.original = original
    this.id = original ?? identificador()
    this.datos = new Map(Object.entries(datos))
  }

  private viva() {
    if (this.invalidada) throw new Error("la sesión está invalidada")
  }

  leer(clave: string): string | undefined {
    this.viva()
    return this.datos.get(clave)
  }

  poner(clave: string, valor: string) {
    this.viva()
    if (typeof valor !== "string") throw new TypeError("el valor de un atributo de sesión es una cadena")
    this.datos.set(clave, valor)
    this.cambios.set(clave, valor)
  }

  quitar(clave: string) {
    this.viva()
    this.datos.delete(clave)
    this.cambios.set(clave, null)
  }

  rotar() {
    this.quitar(CSRF)
    this.id = identificador()
  }

  invalidar() {
    this.invalidada = true
  }

  tokenCsrf(): string {
    const token = this.leer(CSRF) ?? identificador()
    if (!this.datos.has(CSRF)) this.poner(CSRF, token)
    return token
  }

  async guardar(almacen: AlmacenSesiones, fallo: boolean, segura: boolean): Promise<string | undefined> {
    const { id, original } = this
    if (this.invalidada) {
      if (original) await almacen.borrar(original)
      return undefined
    }
    if (fallo) return undefined
    if (!original) {
      if (!this.datos.size) return undefined
      await almacen.crear(id, Object.fromEntries(this.datos))
    } else {
      if (id !== original && !(await almacen.renombrar(original, id))) return undefined
      if (this.cambios.size) await almacen.cambiar(id, Object.fromEntries(this.cambios))
      if (id === original) return undefined
    }
    return `${GALLETA}=${id}; Path=/; HttpOnly; SameSite=Lax${segura ? "; Secure" : ""}`
  }
}

type Fila = { datos: Map<string, string>; tocada: number }

export class Sesiones implements AlmacenSesiones {
  private inactividad: number
  private maximo: number
  filas = new Map<string, Fila>()

  constructor({ inactividad = 30 * 60_000, maximo = 100_000 } = {}) {
    if (!(inactividad > 0 && maximo > 0)) throw new RangeError("la inactividad y el tope de sesiones tienen que ser mayores que 0")
    this.inactividad = inactividad
    this.maximo = maximo
  }

  private fila(id: string): Fila | undefined {
    for (const [vieja, { tocada }] of this.filas) {
      if (performance.now() - tocada <= this.inactividad) break
      this.filas.delete(vieja)
    }
    return this.filas.get(id)
  }

  private alFinal(id: string, datos: Map<string, string>) {
    this.filas.delete(id)
    this.filas.set(id, { datos, tocada: performance.now() })
  }

  crear(id: string, datos: Datos) {
    this.fila(id)
    if (this.filas.size >= this.maximo) this.filas.delete(this.filas.keys().next().value!)
    this.alFinal(id, new Map(Object.entries(datos)))
  }

  abrir(id: string): Datos | undefined {
    const fila = this.fila(id)
    if (!fila) return undefined
    this.alFinal(id, fila.datos)
    return Object.fromEntries(fila.datos)
  }

  cambiar(id: string, cambios: Cambios) {
    const datos = this.fila(id)?.datos
    if (!datos) return
    for (const [clave, valor] of Object.entries(cambios)) valor === null ? datos.delete(clave) : datos.set(clave, valor)
  }

  renombrar(viejo: string, nuevo: string): boolean {
    const fila = this.fila(viejo)
    if (!fila) return false
    this.filas.delete(viejo)
    this.alFinal(nuevo, fila.datos)
    return true
  }

  borrar(id: string) {
    this.filas.delete(id)
  }
}

const trozos = (camino: string) => camino.split("/").filter(Boolean)

export class Csrf {
  private exentas: string[][]

  constructor(exentas: string[]) {
    this.exentas = exentas.map(trozos)
    if (this.exentas.some((e) => !e.length)) throw new RangeError("eximir la raíz del CSRF eximiría todos los caminos")
  }

  admite(peticion: Peticion): boolean {
    if (["GET", "HEAD", "OPTIONS", "TRACE"].includes(peticion.verbo)) return true
    const partes = trozos(peticion.camino)
    if (this.exentas.some((exenta) => exenta.every((trozo, i) => trozo === partes[i]))) return true
    const esperado = Buffer.from(peticion.sesion().leer(CSRF) ?? "")
    const dado = Buffer.from(peticion.cabecera("x-csrf-token") ?? delFormulario(peticion))
    return esperado.length > 0 && esperado.length === dado.length && timingSafeEqual(esperado, dado)
  }
}

function delFormulario(peticion: Peticion): string {
  const tipo = peticion.cabecera("content-type")?.split(";")[0]?.trim().toLowerCase()
  if (tipo !== "application/x-www-form-urlencoded") return ""
  const valores = new URLSearchParams(peticion.texto()).getAll("_csrf")
  return valores.length === 1 ? valores[0]! : ""
}
