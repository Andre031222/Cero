import { createHash, createHmac, randomUUID, timingSafeEqual } from "node:crypto"
import { Rechazo } from "./errores.ts"
import type { Peticion } from "./peticion.ts"
import { Respuesta, comoRespuesta, comprobar, texto } from "./respuesta.ts"
import type { Accion } from "./ruta.ts"

export const TOLERANCIA = 300
export const TOPE_AVISO = 1 << 20
const SECRETO_MINIMO = 16
const CIFRAS = /^[0-9]{1,15}$/
const HEX = /^[0-9a-f]{64}$/
const TOKEN = /^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/
const PURGA = 5000

export type OpcionesAviso = { cabecera?: string; tolerancia?: number; tope?: number }

const firmaMala = () => texto("firma inválida", 401).con("WWW-Authenticate", "Firma")

function leerFirma(valores: string[]): [number, Buffer[]] {
  if (valores.length !== 1) throw new Rechazo(400, "hace falta una cabecera de firma")
  let t: number | undefined
  const firmas: Buffer[] = []
  for (const parte of valores[0]!.split(",")) {
    const limpia = parte.replace(/^[ \t]+|[ \t]+$/g, "")
    const igual = limpia.indexOf("=")
    if (igual < 0) throw new Rechazo(400, "cabecera de firma ilegible")
    const nombre = limpia.slice(0, igual)
    const dato = limpia.slice(igual + 1)
    if (nombre === "t") {
      if (t !== undefined || !CIFRAS.test(dato)) throw new Rechazo(400, "cabecera de firma ilegible")
      t = Number(dato)
    } else if (nombre === "v1") {
      firmas.push(HEX.test(dato) ? Buffer.from(dato, "hex") : Buffer.alloc(0))
    }
  }
  if (t === undefined || firmas.length === 0) throw new Rechazo(400, "cabecera de firma ilegible")
  return [t, firmas]
}

export function aviso(secreto: string | Buffer, accion: Accion, opciones: OpcionesAviso = {}): Accion {
  const clave = typeof secreto === "string" ? Buffer.from(secreto) : secreto
  const { cabecera = "Firma", tolerancia = TOLERANCIA, tope = TOPE_AVISO } = opciones
  if (clave.length < SECRETO_MINIMO) throw new RangeError(`el secreto de un aviso tiene que tener al menos ${SECRETO_MINIMO} octetos`)
  if (!(tolerancia > 0 && tope > 0)) throw new RangeError("la tolerancia y el tope de un aviso tienen que ser mayores que 0")
  if (!TOKEN.test(cabecera)) throw new RangeError("el nombre de la cabecera de firma tiene que ser un token")
  const avisos = new Map<string, { vence: number; visto: boolean }>()
  let purga = 0
  return async (peticion) => {
    const [t, firmas] = leerFirma(peticion.todas(cabecera))
    const ahora = Date.now() / 1000
    if (Math.abs(ahora - t) > tolerancia) return firmaMala()
    const esperada = createHmac("sha256", clave).update(`${t}.`).update(peticion.cuerpo).digest()
    if (!firmas.some((firma) => firma.length === esperada.length && timingSafeEqual(firma, esperada))) return firmaMala()
    if (ahora - purga > PURGA / 1000) {
      purga = ahora
      for (const [llave, entrada] of avisos) if (entrada.vence < ahora) avisos.delete(llave)
    }
    const llave = `${t}:${createHash("sha256").update(peticion.cuerpo).digest("hex")}`
    const previa = avisos.get(llave)
    if (previa) return previa.visto ? new Respuesta(200) : texto("el mismo aviso sigue en curso", 409)
    const propia = { vence: t + tolerancia, visto: false }
    avisos.set(llave, propia)
    try {
      JSON.parse(peticion.cuerpo.toString("utf8"))
    } catch {
      avisos.delete(llave)
      throw new Rechazo(400, "el aviso no es JSON")
    }
    try {
      const respuesta = comoRespuesta(await accion(peticion))
      if (respuesta.estado >= 200 && respuesta.estado < 300) propia.visto = true
      return respuesta
    } finally {
      if (!propia.visto && avisos.get(llave) === propia) avisos.delete(llave)
    }
  }
}

export const RETENCION = 24 * 60 * 60 * 1000
export const MAXIMO_CLAVES = 100_000
export const OCTETOS_CLAVES = 256 << 20
export const TOPE_GUARDADA = 1 << 20
const ESCRITURAS = new Set(["POST", "PATCH"])
const CLAVE = /^[A-Za-z0-9\-_.:]{1,255}$/

type Quizas<T> = T | Promise<T>
export type Guardada = Respuesta | "en curso" | "no cabe"
export type Previa = { huella: string; guardada: Guardada }
export type Reserva = { ficha: string }

export interface Almacen {
  arriendo?: number
  reservar(clave: string, huella: string): Quizas<Reserva | Previa | "lleno">
  renovar?(clave: string, ficha: string): Quizas<void>
  guardar(clave: string, ficha: string, huella: string, respuesta: Respuesta | "no cabe"): Quizas<void>
  liberar(clave: string, ficha: string): Quizas<void>
}

const peso = (guardada: Guardada) =>
  guardada === "en curso" ? TOPE_GUARDADA : guardada === "no cabe" ? 0
    : guardada.cuerpo.length + guardada.cabeceras.reduce((suma, [n, v]) => suma + n.length + v.length, 0)

type Entrada = Previa & { ficha: string; vence: number }

export class Memoria implements Almacen {
  private entradas = new Map<string, Entrada>()
  private usados = 0
  private retencion: number
  private maximo: number
  private octetos: number

  constructor(retencion = RETENCION, maximo = MAXIMO_CLAVES, octetos = OCTETOS_CLAVES) {
    if (!(retencion > 0 && maximo > 0 && octetos > 0)) throw new RangeError("la retención y los topes de idempotencia tienen que ser mayores que 0")
    this.retencion = retencion
    this.maximo = maximo
    this.octetos = octetos
  }

  private quitar(clave: string, entrada: Entrada) {
    this.entradas.delete(clave)
    this.usados -= peso(entrada.guardada)
  }

  private purgar(ahora: number) {
    for (const [clave, entrada] of this.entradas) {
      if (entrada.guardada === "en curso") continue
      if (entrada.vence > ahora) return
      this.quitar(clave, entrada)
    }
  }

  reservar(clave: string, huella: string): Reserva | Previa | "lleno" {
    this.purgar(Date.now())
    const previa = this.entradas.get(clave)
    if (previa) return { huella: previa.huella, guardada: previa.guardada }
    if (this.entradas.size >= this.maximo || this.usados + TOPE_GUARDADA > this.octetos) return "lleno"
    const ficha = randomUUID()
    this.entradas.set(clave, { huella, guardada: "en curso", ficha, vence: Infinity })
    this.usados += TOPE_GUARDADA
    return { ficha }
  }

  guardar(clave: string, ficha: string, huella: string, respuesta: Respuesta | "no cabe") {
    const entrada = this.entradas.get(clave)
    if (entrada?.ficha !== ficha) return
    this.quitar(clave, entrada)
    this.entradas.set(clave, { huella, guardada: respuesta, ficha, vence: Date.now() + this.retencion })
    this.usados += peso(respuesta)
  }

  liberar(clave: string, ficha: string) {
    const entrada = this.entradas.get(clave)
    if (entrada?.ficha === ficha) this.quitar(clave, entrada)
  }
}

function leerClave(valores: string[]): string {
  if (valores.length !== 1) throw new Rechazo(400, "Idempotency-Key repetida")
  let clave = valores[0]!
  if (clave.length >= 2 && clave.startsWith('"') && clave.endsWith('"')) clave = clave.slice(1, -1)
  if (!CLAVE.test(clave)) throw new Rechazo(400, "Idempotency-Key inválida")
  return clave
}

function resumen(...partes: (string | Buffer)[]): string {
  const sha = createHash("sha256")
  for (const parte of partes) sha.update(createHash("sha256").update(parte).digest())
  return sha.digest("hex")
}

function repetir(huella: string, previa: Previa): Respuesta {
  if (previa.huella !== huella) return texto("la Idempotency-Key ya se usó con otra petición", 422)
  if (previa.guardada === "en curso") return texto("la petición con esta Idempotency-Key sigue en curso", 409)
  if (previa.guardada === "no cabe") return texto("la primera respuesta con esta Idempotency-Key no se pudo guardar", 409)
  const { estado, cabeceras, cuerpo } = previa.guardada
  return new Respuesta(estado, [...cabeceras, ["Idempotent-Replayed", "true"]], cuerpo)
}

export async function idempotencia(
  almacen: Almacen, peticion: Peticion, accion: Accion, avisar: (mensaje: string) => void,
): Promise<Respuesta> {
  const valores = peticion.todas("idempotency-key")
  if (!ESCRITURAS.has(peticion.verbo) || valores.length === 0) return comoRespuesta(await accion(peticion))
  const clave = leerClave(valores)
  const autorizacion = peticion.todas("authorization")
  if (autorizacion.length > 1) throw new Rechazo(400, "Authorization repetida")
  const llave = `${resumen(autorizacion[0] ?? "")}:${clave}`
  const huella = resumen(peticion.verbo, peticion.camino, peticion.consulta, peticion.cuerpo)
  const lugar = `${peticion.verbo} ${peticion.camino}`
  let reserva: Reserva | Previa | "lleno"
  try {
    reserva = await almacen.reservar(llave, huella)
  } catch (fallo) {
    avisar(`cero: ${lugar}: el almacén de idempotencia falló: ${(fallo as Error).message}`)
    reserva = "lleno"
  }
  if (reserva === "lleno") return texto("el almacén de idempotencia no admite más claves", 503).con("Retry-After", "60")
  if (!("ficha" in reserva)) return repetir(huella, reserva)
  const { ficha } = reserva
  const anotar = (paso: () => Quizas<void>) =>
    Promise.resolve().then(paso).catch((fallo: Error) => avisar(`cero: ${lugar}: el almacén de idempotencia falló: ${fallo.message}`))
  const { arriendo, renovar } = almacen
  const latido = arriendo && renovar ? setInterval(() => anotar(() => renovar.call(almacen, llave, ficha)), arriendo / 2) : undefined
  latido?.unref()
  let valor: unknown
  try {
    valor = await accion(peticion)
  } catch (fallo) {
    if (!(fallo instanceof Rechazo) || fallo.estado >= 500) {
      await anotar(() => almacen.liberar(llave, ficha))
      throw fallo
    }
    valor = texto(fallo.message, fallo.estado)
  } finally {
    clearInterval(latido)
  }
  let respuesta: Respuesta
  try {
    respuesta = comoRespuesta(valor)
    comprobar(respuesta)
  } catch (fallo) {
    await anotar(() => almacen.guardar(llave, ficha, huella, "no cabe"))
    throw fallo
  }
  if (respuesta.estado >= 500) {
    await anotar(() => almacen.liberar(llave, ficha))
    return respuesta
  }
  const guardada = new Respuesta(respuesta.estado, respuesta.cabeceras.filter(([n]) => n.toLowerCase() !== "set-cookie"), respuesta.cuerpo)
  const cabe = peso(guardada) <= TOPE_GUARDADA
  if (!cabe) avisar(`cero: ${lugar}: la respuesta no cabe en el almacén de idempotencia y no se guarda`)
  await anotar(() => almacen.guardar(llave, ficha, huella, cabe ? guardada : "no cabe"))
  return respuesta
}
