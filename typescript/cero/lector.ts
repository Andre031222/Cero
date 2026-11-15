import type { Socket } from "node:net"
import { Agotado, Rechazo } from "./errores.ts"

const TOPE = 64 * 1024

export const ahora = () => performance.now()

export class Lector {
  socket: Socket
  pendiente = Buffer.alloc(0)
  cerrado = false
  tirar = false
  limite = 0
  espera = 0
  restante = Number.POSITIVE_INFINITY
  avisar: (() => void) | undefined

  constructor(socket: Socket) {
    this.socket = socket
    socket.on("data", (trozo: Buffer) => {
      if (this.tirar) return
      this.pendiente = this.pendiente.length ? Buffer.concat([this.pendiente, trozo]) : trozo
      if (this.pendiente.length >= TOPE) socket.pause()
      this.despertar()
    })
    for (const evento of ["end", "close", "error"]) {
      socket.on(evento, () => {
        this.cerrado = true
        this.despertar()
      })
    }
  }

  plazo(total: number, espera: number) {
    this.limite = ahora() + total
    this.espera = espera
  }

  descartar() {
    this.tirar = true
    this.pendiente = Buffer.alloc(0)
    this.socket.resume()
  }

  despertar() {
    const avisar = this.avisar
    this.avisar = undefined
    avisar?.()
  }

  async mas() {
    const resta = Math.min(this.limite - ahora(), this.espera)
    if (resta <= 0) throw new Agotado()
    this.socket.resume()
    await new Promise<void>((listo, mal) => {
      const reloj = setTimeout(() => {
        this.avisar = undefined
        mal(new Agotado())
      }, resta)
      this.avisar = () => {
        clearTimeout(reloj)
        listo()
      }
    })
  }

  contar(maximo: number) {
    this.restante = maximo
  }

  soltar() {
    this.restante = Number.POSITIVE_INFINITY
  }

  consumir(n: number) {
    this.restante -= n
    if (this.restante < 0) throw new Rechazo(413, "el cuerpo por trozos ocupa demasiado en el cable")
    this.pendiente = this.pendiente.subarray(n)
    if (this.pendiente.length < TOPE) this.socket.resume()
  }

  async linea(maximo: number, estado: number): Promise<string | null> {
    for (;;) {
      const fin = this.pendiente.indexOf(10)
      if (fin >= 0) {
        if (fin >= maximo) throw new Rechazo(estado, "línea demasiado larga")
        if (fin === 0 || this.pendiente[fin - 1] !== 13) throw new Rechazo(400, "la línea no termina en CRLF")
        const linea = this.pendiente.toString("latin1", 0, fin - 1)
        this.consumir(fin + 1)
        return linea
      }
      if (this.pendiente.length >= maximo) throw new Rechazo(estado, "línea demasiado larga")
      if (this.cerrado) {
        if (!this.pendiente.length) return null
        throw new Rechazo(400, "la conexión se cerró a mitad de una línea")
      }
      await this.mas()
    }
  }

  async leer(n: number): Promise<Buffer> {
    const destino = Buffer.allocUnsafe(n)
    await this.leerEn(destino, 0, n)
    return destino
  }

  async leerEn(destino: Buffer, desde: number, n: number) {
    let hecho = 0
    while (hecho < n) {
      if (!this.pendiente.length) {
        if (this.cerrado) throw new Rechazo(400, "el cuerpo es más corto de lo anunciado")
        await this.mas()
        continue
      }
      const k = Math.min(n - hecho, this.pendiente.length)
      this.pendiente.copy(destino, desde + hecho, 0, k)
      hecho += k
      this.consumir(k)
    }
  }

  async hayMas(inactividad: number): Promise<boolean> {
    this.plazo(inactividad, inactividad)
    try {
      while (!this.pendiente.length) {
        if (this.cerrado) return false
        await this.mas()
      }
      return true
    } catch (fallo) {
      if (fallo instanceof Agotado) return false
      throw fallo
    }
  }
}
