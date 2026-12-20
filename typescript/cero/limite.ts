import { isIP } from "node:net"
import type { Cabeceras } from "./peticion.ts"
import { Respuesta } from "./respuesta.ts"

type Cuenta = { usadas: number; desde: number }

export type Veredicto = { admitida: boolean; cabeceras: Cabeceras }

export class Limitador {
  private cupo: number
  private ventanaMs: number
  private maximo: number
  private ahora: () => number
  private cuentas = new Map<string, Cuenta>()

  constructor(cupo: number, ventanaMs: number, maximo = 100_000, ahora = () => performance.now()) {
    if (!(Number.isFinite(cupo) && cupo > 0)) throw new RangeError(`cupo tiene que ser mayor que 0, y es ${cupo}`)
    if (!(Number.isFinite(ventanaMs) && ventanaMs > 0)) throw new RangeError(`ventana tiene que ser mayor que 0, y es ${ventanaMs}`)
    this.cupo = cupo
    this.ventanaMs = ventanaMs
    this.maximo = maximo
    this.ahora = ahora
  }

  pedir(cliente: string): Veredicto {
    const clave = claveDeCliente(cliente)
    const instante = this.ahora()
    for (const [k, c] of this.cuentas) {
      if (instante - c.desde <= this.ventanaMs) break
      this.cuentas.delete(k)
    }
    let cuenta = this.cuentas.get(clave)
    if (!cuenta) {
      while (this.cuentas.size >= this.maximo) {
        const vieja = this.cuentas.keys().next().value
        if (vieja === undefined) break
        this.cuentas.delete(vieja)
      }
      cuenta = { usadas: 0, desde: instante }
      this.cuentas.set(clave, cuenta)
    }
    cuenta.usadas++
    const cabeceras: Cabeceras = [
      ["X-RateLimit-Limit", String(this.cupo)],
      ["X-RateLimit-Remaining", String(Math.max(this.cupo - cuenta.usadas, 0))],
    ]
    if (cuenta.usadas <= this.cupo) return { admitida: true, cabeceras }
    const espera = Math.max(Math.ceil((cuenta.desde + this.ventanaMs - instante) / 1000), 1)
    cabeceras.push(["Retry-After", String(espera)])
    return { admitida: false, cabeceras }
  }

  claves(): number {
    return this.cuentas.size
  }
}

export function claveDeCliente(cliente: string): string {
  if (isIP(cliente) === 4) return cliente
  const sinZona = cliente.split("%")[0] ?? ""
  if (isIP(sinZona) !== 6) return cliente
  const grupos = expandirIpv6(sinZona)
  if (grupos.slice(0, 5).every((g) => g === 0) && grupos[5] === 0xffff) {
    return `${grupos[6]! >> 8}.${grupos[6]! & 0xff}.${grupos[7]! >> 8}.${grupos[7]! & 0xff}`
  }
  const prefijo = [...grupos.slice(0, 4).map((g) => g.toString(16)), "0", "0", "0", "0"].join(":")
  return `${new URL(`http://[${prefijo}]/`).hostname.slice(1, -1)}/64`
}

function expandirIpv6(direccion: string): number[] {
  const [izq = "", der] = direccion.split("::")
  const parsear = (parte: string): number[] => {
    if (!parte) return []
    const salida: number[] = []
    for (const trozo of parte.split(":")) {
      if (trozo.includes(".")) {
        const [a = 0, b = 0, c = 0, d = 0] = trozo.split(".").map(Number)
        salida.push((a << 8) | b, (c << 8) | d)
      } else {
        salida.push(parseInt(trozo, 16))
      }
    }
    return salida
  }
  const cabeza = parsear(izq)
  const cola = der === undefined ? [] : parsear(der)
  const relleno = new Array<number>(8 - cabeza.length - cola.length).fill(0)
  return [...cabeza, ...relleno, ...cola]
}

export function conCabeceras(respuesta: Respuesta, extra: Cabeceras): Respuesta {
  const lista: Cabeceras = respuesta.cabeceras.map(([n, v]) => [n, v])
  let cambiado = false
  for (const [nombre, valor] of extra) {
    const buscado = nombre.toLowerCase()
    const i = lista.findIndex(([n]) => n.toLowerCase() === buscado)
    if (i < 0) {
      lista.push([nombre, valor])
      cambiado = true
    } else if (buscado === "vary") {
      lista[i] = [lista[i]![0], `${lista[i]![1]}, ${valor}`]
      cambiado = true
    }
  }
  return cambiado ? new Respuesta(respuesta.estado, lista, respuesta.cuerpo) : respuesta
}
