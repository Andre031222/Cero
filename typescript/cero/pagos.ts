import { createHash, createHmac, timingSafeEqual } from "node:crypto"
import { Rechazo } from "./errores.ts"
import type { Peticion } from "./peticion.ts"
import { Respuesta, comoRespuesta, texto } from "./respuesta.ts"
import type { Accion } from "./ruta.ts"

export const TOLERANCIA = 300
export const TOPE_AVISO = 1 << 20
const SECRETO_MINIMO = 16
const CIFRAS = /^[0-9]{1,15}$/
const HEX = /^[0-9a-f]{64}$/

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

export function aviso(secreto: string | Buffer, accion: Accion, opciones: OpcionesAviso = {}): Accion & { tope: number } {
  const clave = typeof secreto === "string" ? Buffer.from(secreto) : secreto
  const { cabecera = "Firma", tolerancia = TOLERANCIA, tope = TOPE_AVISO } = opciones
  if (clave.length < SECRETO_MINIMO) throw new RangeError(`el secreto de un aviso tiene que tener al menos ${SECRETO_MINIMO} octetos`)
  if (!(tolerancia > 0 && tope > 0)) throw new RangeError("la tolerancia y el tope de un aviso tienen que ser mayores que 0")
  if (!/^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/.test(cabecera)) throw new RangeError("el nombre de la cabecera de firma tiene que ser un token")
  const vistos = new Map<string, number>()
  const enCurso = new Set<string>()
  let purga = 0
  const atender = async (peticion: Peticion) => {
    if (peticion.cuerpo.length > tope) throw new Rechazo(413, "el aviso es demasiado grande")
    const [t, firmas] = leerFirma(peticion.todas(cabecera))
    const ahora = Date.now() / 1000
    if (Math.abs(ahora - t) > tolerancia) return firmaMala()
    const esperada = createHmac("sha256", clave).update(`${t}.`).update(peticion.cuerpo).digest()
    if (!firmas.some((firma) => firma.length === esperada.length && timingSafeEqual(firma, esperada))) return firmaMala()
    try {
      JSON.parse(peticion.cuerpo.toString("utf8"))
    } catch {
      throw new Rechazo(400, "el aviso no es JSON")
    }
    const visto = `${t}:${createHash("sha256").update(peticion.cuerpo).digest("hex")}`
    if (ahora - purga > 5) {
      purga = ahora
      for (const [llave, vence] of vistos) if (vence < ahora) vistos.delete(llave)
    }
    if (vistos.has(visto)) return new Respuesta(200)
    if (enCurso.has(visto)) return texto("el mismo aviso sigue en curso", 409)
    enCurso.add(visto)
    let bien = false
    try {
      const respuesta = comoRespuesta(await accion(peticion))
      bien = respuesta.estado >= 200 && respuesta.estado < 300
      return respuesta
    } finally {
      enCurso.delete(visto)
      if (bien) vistos.set(visto, t + tolerancia)
    }
  }
  return Object.assign(atender, { tope })
}
