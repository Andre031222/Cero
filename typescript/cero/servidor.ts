import { createServer, type AddressInfo, type Server, type Socket } from "node:net"
import { Agotado, Rechazo } from "./errores.ts"
import { Lector, ahora } from "./lector.ts"
import { LIMITE_CUERPO, METODOS, Peticion, encuadre, leerCabecera, leerCuerpo } from "./peticion.ts"
import { Respuesta, comoRespuesta, serializar, texto } from "./respuesta.ts"
import { Router, type Accion } from "./ruta.ts"
import { aviso, idempotencia, Memoria, type Almacen, type OpcionesAviso } from "./pagos.ts"

export type Ajustes = {
  maximoConexiones: number
  espera: number
  plazoCabecera: number
  plazoCuerpo: number
  inactividad: number
  limiteCuerpo: number
  plazoAccion: number
  apagado: number
}

const DEFECTO: Ajustes = {
  maximoConexiones: 256,
  espera: 30_000,
  plazoCabecera: 10_000,
  plazoCuerpo: 60_000,
  inactividad: 10_000,
  limiteCuerpo: LIMITE_CUERPO,
  plazoAccion: 30_000,
  apagado: 10_000,
}
const PORCION = 64 * 1024
const AVANCE = 1024 * 1024
const REPASO = 50
const COLA = 511
const CONTINUAR = Buffer.from("HTTP/1.1 100 Continue\r\n\r\n")

function enviar(socket: Socket, porcion: Buffer, plazo: number): Promise<void> {
  return new Promise((listo, mal) => {
    const reloj = setTimeout(() => mal(new Agotado()), plazo)
    socket.write(porcion, (fallo) => {
      clearTimeout(reloj)
      fallo ? mal(fallo) : listo()
    })
  })
}

async function escribir(socket: Socket, partes: Buffer[], espera: number) {
  let limite = ahora() + espera
  let avance = 0
  for (const datos of partes) {
    for (let i = 0; i < datos.length; i += PORCION) {
      const porcion = datos.subarray(i, i + PORCION)
      await enviar(socket, porcion, limite - ahora())
      avance += porcion.length
      if (avance >= AVANCE) {
        limite = ahora() + espera
        avance = 0
      }
    }
  }
}

function cortar(socket: Socket, respuesta: Respuesta, espera: number) {
  return escribir(socket, serializar(respuesta, false, "close"), espera)
}

const AGOTADA = Symbol("agotada")

function conPlazo<T>(promesa: Promise<T>, plazo: number): Promise<T | typeof AGOTADA> {
  let reloj: NodeJS.Timeout | undefined
  const vencida = new Promise<typeof AGOTADA>((listo) => {
    reloj = setTimeout(() => listo(AGOTADA), plazo)
  })
  return Promise.race([promesa, vencida]).finally(() => clearTimeout(reloj))
}

let vigilado = false

const clase = (fallo: unknown) => (fallo instanceof Error ? fallo.constructor.name : typeof fallo)

function vigilarPromesasSueltas(avisar: (mensaje: string) => void) {
  if (vigilado) return
  vigilado = true
  process.on("unhandledRejection", (fallo) => {
    avisar(`cero: una promesa rechazada sin esperar: ${clase(fallo)}`)
  })
}

const enMarcha = new Set<() => Promise<void>>()
let atento = false

function atenderSigterm() {
  if (atento) return
  atento = true
  process.on("SIGTERM", async () => {
    await Promise.all([...enMarcha].map((parar) => parar()))
    process.exit(0)
  })
}

const vuelta = () => new Promise<void>((listo) => setImmediate(listo))

function despedir(socket: Socket, espera = 1000) {
  const reloj = setTimeout(() => socket.destroy(), espera)
  socket.once("close", () => clearTimeout(reloj))
  socket.end()
}

function puertoDelEntorno(): number {
  const texto = process.env["PUERTO"] ?? "8080"
  const puerto = Number(texto)
  if (!/^[0-9]+$/.test(texto) || puerto < 1 || puerto > 65535) {
    throw new RangeError(`PUERTO tiene que ser un número de 1 a 65535, y es ${JSON.stringify(texto)}`)
  }
  return puerto
}

export function servidor(ajustes: Partial<Ajustes> = {}): Servidor {
  return new Servidor(ajustes)
}

export class Servidor {
  private router = new Router()
  private ajustes: Ajustes
  private anfitrion = "127.0.0.1"
  private oyente: Server | undefined
  private abiertas = new Map<Socket, Lector>()
  private parando = false
  private llegadas = 0
  private topes = new Map<string, number>()
  private almacen: Almacen | undefined
  avisar = (mensaje: string) => console.error(mensaje)

  constructor(ajustes: Partial<Ajustes> = {}) {
    this.ajustes = { ...DEFECTO, ...ajustes }
    for (const [nombre, valor] of Object.entries(this.ajustes)) {
      if (!(Number.isFinite(valor) && valor > 0)) throw new RangeError(`${nombre} tiene que ser mayor que 0, y es ${valor}`)
    }
  }

  private ruta(verbo: string, patron: string, accion: Accion): this {
    this.router.agregar(verbo, patron, accion)
    return this
  }

  get(patron: string, accion: Accion) { return this.ruta("GET", patron, accion) }
  post(patron: string, accion: Accion) { return this.ruta("POST", patron, accion) }
  put(patron: string, accion: Accion) { return this.ruta("PUT", patron, accion) }
  delete(patron: string, accion: Accion) { return this.ruta("DELETE", patron, accion) }
  patch(patron: string, accion: Accion) { return this.ruta("PATCH", patron, accion) }

  aviso(camino: string, secreto: string | Buffer, accion: Accion, opciones: OpcionesAviso = {}): this {
    const atender = aviso(secreto, accion, opciones)
    this.topes.set(camino, atender.tope)
    return this.ruta("POST", camino, atender)
  }

  private patron(peticion: Peticion): string {
    const resuelta = this.router.resolver(peticion.verbo, peticion.camino)
    return resuelta.tipo === "resuelta" ? resuelta.patron : ""
  }

  idempotente(almacen: Almacen = new Memoria()): this {
    this.almacen = almacen
    return this
  }

  direccion(anfitrion: string): this {
    this.anfitrion = anfitrion
    return this
  }

  async responder(peticion: Peticion): Promise<Respuesta> {
    if (peticion.destino === "*") return new Respuesta(200, [["Allow", METODOS.join(", ")]])
    const resuelta = this.router.resolver(peticion.verbo, peticion.camino)
    if (resuelta.tipo === "no-encontrada") return texto("no encontrado", 404)
    if (resuelta.tipo === "no-permitida") {
      return texto("método no permitido", 405).con("Allow", resuelta.verbos.join(", "))
    }
    peticion.variables = resuelta.variables
    try {
      if (this.almacen && !this.topes.has(resuelta.patron)) {
        return await idempotencia(this.almacen, peticion, resuelta.accion, this.ajustes.plazoAccion, this.avisar)
      }
      return comoRespuesta(await resuelta.accion(peticion))
    } catch (fallo) {
      if (fallo instanceof Rechazo) return texto(fallo.message, fallo.estado)
      this.avisar(`cero: ${peticion.verbo} ${resuelta.patron} falló: ${clase(fallo)}`)
      return texto(`error interno en ${peticion.verbo} ${peticion.camino}`, 500)
    }
  }

  escuchar(puerto = puertoDelEntorno()): Promise<number> {
    vigilarPromesasSueltas((mensaje) => this.avisar(mensaje))
    atenderSigterm()
    const oyente = createServer({ noDelay: true, allowHalfOpen: true },(socket) => this.conectar(socket))
    this.oyente = oyente
    return new Promise((listo, mal) => {
      oyente.once("error", (fallo: NodeJS.ErrnoException) => {
        const ocupado = fallo.code === "EADDRINUSE"
        const motivo = `no se puede escuchar en ${this.anfitrion}:${puerto}${ocupado ? ": el puerto está ocupado" : ""}`
        this.avisar(`cero: ${motivo}`)
        process.exitCode = 1
        mal(new Error(motivo, { cause: fallo }))
      })
      oyente.listen({ host: this.anfitrion, port: puerto, backlog: COLA }, () => {
        oyente.on("error", (fallo) => this.avisar(`cero: el oyente falló: ${fallo.message}`))
        enMarcha.add(this.parar)
        listo((oyente.address() as AddressInfo).port)
      })
    })
  }

  cerrar(): Promise<void> {
    enMarcha.delete(this.parar)
    this.cortarTodas()
    return this.dejarDeAceptar()
  }

  private cortarTodas() {
    for (const socket of this.abiertas.keys()) socket.destroy()
  }

  private dejarDeAceptar(): Promise<void> {
    return new Promise((listo) => (this.oyente ? this.oyente.close(() => listo()) : listo()))
  }

  private async vaciarCola() {
    await vuelta()
    for (let i = 0, antes = -1; i < COLA && antes !== this.llegadas; i++) {
      antes = this.llegadas
      await vuelta()
    }
  }

  private parar = async () => {
    this.parando = true
    const reloj = setTimeout(() => this.cortarTodas(), this.ajustes.apagado)
    await this.vaciarCola()
    const cerrado = this.dejarDeAceptar()
    setTimeout(() => {
      for (const [socket, lector] of this.abiertas) if (lector.ociosa) socket.destroySoon()
    }, REPASO)
    await cerrado
    clearTimeout(reloj)
  }

  private conectar(socket: Socket) {
    this.llegadas++
    socket.on("error", () => socket.destroy())
    if (this.abiertas.size >= this.ajustes.maximoConexiones) {
      socket.resume()
      cortar(socket, texto("demasiadas conexiones", 503), 50).catch(() => {}).finally(() => despedir(socket, 50))
      return
    }
    const lector = new Lector(socket)
    this.abiertas.set(socket, lector)
    socket.on("close", () => this.abiertas.delete(socket))
    this.atender(socket, lector).catch(() => socket.destroy())
  }

  private async atender(socket: Socket, lector: Lector) {
    try {
      while ((await this.una(socket, lector)) && (await lector.hayMas(this.ajustes.inactividad)));
    } finally {
      lector.descartar()
      despedir(socket)
    }
  }

  private async una(socket: Socket, lector: Lector): Promise<boolean> {
    const { espera, plazoCabecera, plazoCuerpo, limiteCuerpo } = this.ajustes
    lector.plazo(plazoCabecera, espera)
    let peticion: Peticion | null
    try {
      peticion = await leerCabecera(lector)
      if (!peticion) return false
      const tope = Math.min(limiteCuerpo, this.topes.get(this.patron(peticion)) ?? limiteCuerpo)
      const forma = encuadre(peticion, tope)
      lector.plazo(plazoCuerpo, espera)
      const expect = peticion.cabecera("expect")
      if (expect !== undefined) {
        if (expect.toLowerCase() !== "100-continue") throw new Rechazo(417, "Expect no admitido")
        if (peticion.version === "HTTP/1.1" && forma !== 0) await escribir(socket, [CONTINUAR], espera)
      }
      peticion.cuerpo = await leerCuerpo(lector, forma, tope)
    } catch (fallo) {
      if (fallo instanceof Rechazo) await cortar(socket, texto(fallo.message, fallo.estado), espera)
      else if (fallo instanceof Agotado) await cortar(socket, texto("la petición tardó demasiado", 408), espera)
      else throw fallo
      return false
    }
    const respuesta = await conPlazo(this.responder(peticion), this.ajustes.plazoAccion)
    if (respuesta === AGOTADA) {
      this.avisar(`cero: ${peticion.verbo} no respondió en ${this.ajustes.plazoAccion} ms`)
      socket.destroy()
      return false
    }
    const seguir = peticion.persistente() && !(this.parando && !lector.quedan())
    const modo = !seguir ? "close" : peticion.version === "HTTP/1.0" ? "keep-alive" : undefined
    let datos: Buffer[]
    try {
      datos = serializar(respuesta, peticion.verbo === "HEAD", modo)
    } catch (fallo) {
      this.avisar(`cero: ${peticion.verbo}: respuesta imposible de enviar: ${(fallo as Error).message}`)
      await cortar(socket, texto("error interno", 500), espera)
      return false
    }
    await escribir(socket, datos, espera)
    lector.ociosa = !lector.quedan()
    return seguir && !(this.parando && lector.ociosa)
  }
}
