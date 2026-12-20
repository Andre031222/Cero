import type { Socket } from "node:net"
import { Agotado, Rechazo } from "./errores.ts"

const TOPE = 64 * 1024

export const ahora = () => performance.now()

export class Acumulado {
  tope: number
  datos: Buffer = Buffer.alloc(0)
  total = 0

  constructor(tope: number) {
    this.tope = tope
  }

  agregar(fuente: Buffer, desde = 0, hasta = fuente.length) {
    const falta = this.total + hasta - desde
    if (falta > this.tope) throw new Rechazo(413, "cuerpo demasiado grande")
    if (falta > this.datos.length) {
      const mayor = Buffer.allocUnsafe(Math.min(this.tope, Math.max(2 * this.datos.length, falta, 4096)))
      this.datos.copy(mayor, 0, 0, this.total)
      this.datos = mayor
    }
    fuente.copy(this.datos, this.total, desde, hasta)
    this.total = falta
  }

  contenido(): Buffer {
    return this.datos.subarray(0, this.total)
  }
}

export class Lector {
  socket: Socket
  pendiente: Buffer = Buffer.alloc(0)
  inicio = 0
  cerrado = false
  tirar = false
  ociosa = true
  limite = 0
  espera = 0
  restante = Number.POSITIVE_INFINITY
  avisar: (() => void) | undefined

  constructor(socket: Socket) {
    this.socket = socket
    socket.on("data", (trozo: Buffer) => {
      if (this.tirar) return
      this.ociosa = false
      this.pendiente = this.quedan() ? Buffer.concat([this.pendiente.subarray(this.inicio), trozo]) : trozo
      this.inicio = 0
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
    this.inicio = 0
    this.socket.resume()
  }

  quedan() {
    return this.pendiente.length - this.inicio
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
    this.inicio += n
    if (this.quedan() < TOPE) this.socket.resume()
  }

  async esPreambulo(preambulo: Buffer): Promise<boolean> {
    let visto = 0
    while (visto < preambulo.length) {
      if (this.quedan() <= visto) {
        if (this.cerrado) return false
        await this.mas()
      }
      const disp = Math.min(this.quedan(), preambulo.length)
      if (disp <= visto) {
        if (this.cerrado) return false
        continue
      }
      for (let i = visto; i < disp; i++) {
        if (this.pendiente[this.inicio + i] !== preambulo[i]) return false
      }
      visto = disp
    }
    this.consumir(preambulo.length)
    return true
  }

  resto(): Buffer {
    const out = this.quedan() > 0 ? Buffer.from(this.pendiente.subarray(this.inicio)) : Buffer.alloc(0)
    this.pendiente = Buffer.alloc(0)
    this.inicio = 0
    return out
  }

  lineaLista(maximo: number, estado: number): string | null | undefined {
    const fin = this.pendiente.indexOf(10, this.inicio) - this.inicio
    if (fin >= 0) {
      if (fin >= maximo) throw new Rechazo(estado, "línea demasiado larga")
      if (fin === 0 || this.pendiente[this.inicio + fin - 1] !== 13) throw new Rechazo(400, "la línea no termina en CRLF")
      const linea = this.pendiente.toString("latin1", this.inicio, this.inicio + fin - 1)
      this.consumir(fin + 1)
      return linea
    }
    if (this.quedan() >= maximo) throw new Rechazo(estado, "línea demasiado larga")
    if (!this.cerrado) return undefined
    if (!this.quedan()) return null
    throw new Rechazo(400, "la conexión se cerró a mitad de una línea")
  }

  async linea(maximo: number, estado: number): Promise<string | null> {
    for (;;) {
      const linea = this.lineaLista(maximo, estado)
      if (linea !== undefined) return linea
      await this.mas()
    }
  }

  copiar(destino: Acumulado, n: number): number {
    const k = Math.min(n, this.quedan())
    destino.agregar(this.pendiente, this.inicio, this.inicio + k)
    this.consumir(k)
    return k
  }

  async leer(n: number): Promise<Buffer> {
    const destino = new Acumulado(n)
    await this.leerEn(destino, n)
    return destino.contenido()
  }

  async leerEn(destino: Acumulado, n: number) {
    for (let falta = n - this.copiar(destino, n); falta > 0; falta -= this.copiar(destino, falta)) {
      if (this.cerrado) throw new Rechazo(400, "el cuerpo es más corto de lo anunciado")
      await this.mas()
    }
  }

  async hayMas(inactividad: number): Promise<boolean> {
    this.plazo(inactividad, inactividad)
    try {
      while (!this.quedan()) {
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
