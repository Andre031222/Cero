import { connect, type Socket } from "node:net"
import { servidor, type Ajustes, type Servidor } from "../cero/indice.ts"

export type Recibida = { estado: number; cabeza: string; cuerpo: Buffer }

export async function arrancar(servidor: Servidor): Promise<number> {
  servidor.avisar = () => {}
  return servidor.escuchar(0)
}

export function conectar(puerto: number): Promise<Socket> {
  return new Promise((listo, mal) => {
    const socket = connect(puerto, "127.0.0.1", () => listo(socket))
    socket.on("error", mal)
  })
}

export function leerRespuesta(socket: Socket, sinCuerpo = false, espera = 5000): Promise<Recibida> {
  return new Promise((listo, mal) => {
    let recibido = Buffer.alloc(0)
    const intentar = (fin: boolean) => {
      const corte = recibido.indexOf("\r\n\r\n")
      if (corte < 0) return fin && terminar(new Error("la conexión se cerró sin respuesta"))
      const cabeza = recibido.toString("latin1", 0, corte)
      if (cabeza.startsWith("HTTP/1.1 100")) {
        recibido = recibido.subarray(corte + 4)
        return intentar(fin)
      }
      const largo = sinCuerpo ? 0 : Number(/content-length: *([0-9]+)/i.exec(cabeza)?.[1] ?? 0)
      const cuerpo = recibido.subarray(corte + 4)
      if (cuerpo.length < largo && !fin) return
      terminar(undefined, { estado: Number(cabeza.slice(9, 12)), cabeza, cuerpo: cuerpo.subarray(0, largo) })
    }
    const datos = (trozo: Buffer) => {
      recibido = Buffer.concat([recibido, trozo])
      intentar(false)
    }
    const cerrado = () => intentar(true)
    const terminar = (fallo?: Error, respuesta?: Recibida) => {
      clearTimeout(reloj)
      socket.off("data", datos)
      socket.off("end", cerrado)
      fallo ? mal(fallo) : listo(respuesta!)
    }
    const reloj = setTimeout(() => terminar(new Error("sin respuesta a tiempo")), espera)
    socket.on("data", datos)
    socket.on("end", cerrado)
  })
}

export async function pedir(puerto: number, datos: string | Buffer, sinCuerpo = false): Promise<Recibida> {
  const socket = await conectar(puerto)
  try {
    socket.write(typeof datos === "string" ? Buffer.from(datos, "latin1") : datos)
    return await leerRespuesta(socket, sinCuerpo)
  } finally {
    socket.destroy()
  }
}

export function cerrada(socket: Socket, espera: number): Promise<boolean> {
  return new Promise((listo) => {
    const reloj = setTimeout(() => listo(false), espera)
    socket.resume()
    socket.once("close", () => {
      clearTimeout(reloj)
      listo(true)
    })
  })
}

export async function conServidor(
  preparar: (servidor: Servidor) => Servidor,
  prueba: (puerto: number) => Promise<void>,
  ajustes: Partial<Ajustes> = {},
) {
  const preparado = preparar(servidor(ajustes))
  const puerto = await arrancar(preparado)
  try {
    await prueba(puerto)
  } finally {
    await preparado.cerrar()
  }
}
