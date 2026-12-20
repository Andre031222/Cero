import type { Socket } from "node:net"
import {
  Decodificador,
  ERR_CALMA,
  ERR_CANCELADO,
  ERR_CONTROL_DE_FLUJO,
  ERR_FLUJO_CERRADO,
  ERR_INTERNO,
  ERR_NINGUNO,
  ERR_PROTOCOLO,
  ERR_RECHAZADO,
  ERR_TAMANO,
  FalloH2,
  codificar,
  type CampoH2,
} from "./hpack.ts"
import { Rechazo } from "./errores.ts"
import { METODOS, Peticion, esToken } from "./peticion.ts"
import { Respuesta, texto } from "./respuesta.ts"
import type { Cabeceras as CabecerasSeg } from "./cabeceras.ts"
import { conCabeceras } from "./limite.ts"
import type { Ajustes } from "./servidor.ts"
import { ahora } from "./lector.ts"

export const PREAMBULO = Buffer.from("PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n")

const DATA = 0
const HEADERS = 1
const PRIORITY = 2
const RST_STREAM = 3
const SETTINGS = 4
const PUSH_PROMISE = 5
const PING = 6
const GOAWAY = 7
const WINDOW_UPDATE = 8
const CONTINUATION = 9

const FIN_FLUJO = 0x1
const ACK = 0x1
const FIN_CABECERAS = 0x4
const RELLENO = 0x8
const PRIORIDAD = 0x20

const TRAMA = 16384
const LISTA = 16384
const FLUJOS = 128
const VENTANA = 65535
const BLOQUE = 65536
const ANULADOS = 200
const CONTROLES = 1000
const CORTES = 1000
const VACIAS = 100
const MAXIMA = 0x7fffffff
const RECUERDO = 256
const EN_VUELO = 8 * 1024 * 1024
const AVANCE = 1024 * 1024

const DE_CONEXION = new Set(["connection", "keep-alive", "proxy-connection", "transfer-encoding", "upgrade"])
const PSEUDO = new Set([":method", ":scheme", ":path", ":authority"])
const BASE64URL = /^[A-Za-z0-9_-]+$/
const DIGITOS = /^[0-9]+$/
const CONTROL = /[\x00-\x08\x0a-\x1f\x7f]/

const AJUSTES_SERVIDOR = (() => {
  const b = Buffer.alloc(30)
  const pares: [number, number][] = [[2, 0], [3, FLUJOS], [4, VENTANA], [5, TRAMA], [6, LISTA]]
  for (let i = 0; i < pares.length; i++) {
    b.writeUInt16BE(pares[i]![0], i * 6)
    b.writeUInt32BE(pares[i]![1], i * 6 + 2)
  }
  return b
})()

function armarTrama(tipo: number, banderas: number, flujo: number, carga: Buffer = Buffer.alloc(0)): Buffer {
  const out = Buffer.allocUnsafe(9 + carga.length)
  out[0] = (carga.length >>> 16) & 0xff
  out[1] = (carga.length >>> 8) & 0xff
  out[2] = carga.length & 0xff
  out[3] = tipo
  out[4] = banderas
  out.writeUInt32BE((flujo & MAXIMA) >>> 0, 5)
  carga.copy(out, 9)
  return out
}

export function ascenso(peticion: Peticion): Buffer | undefined {
  if (peticion.version !== "HTTP/1.1" || peticion.cuerpo.length > VENTANA) return undefined
  if ((peticion.cabecera("upgrade") ?? "").toLowerCase() !== "h2c") return undefined
  const conn = new Set((peticion.cabecera("connection") ?? "").split(",").map((s) => s.trim().toLowerCase()))
  if (!conn.has("upgrade") || !conn.has("http2-settings")) return undefined
  const ajustes = peticion.todas("http2-settings")
  if (ajustes.length !== 1) return undefined
  const crudo64 = ajustes[0]!
  if (!BASE64URL.test(crudo64) || crudo64.length % 4 === 1) return undefined
  const pad = "=".repeat((4 - (crudo64.length % 4)) % 4)
  const crudo = Buffer.from(crudo64.replaceAll("-", "+").replaceAll("_", "/") + pad, "base64")
  return crudo.length % 6 === 0 ? crudo : undefined
}

function ascendida(p: Peticion): Peticion {
  const cab = p.cabeceras.filter(([n]) => !DE_CONEXION.has(n) && n !== "http2-settings")
  const nueva = new Peticion(p.verbo, p.destino, cab, p.cuerpo, "HTTP/2")
  nueva.cliente = p.cliente
  nueva.segura = p.segura
  return nueva
}

type Flujo = {
  entrada: number
  ventana: number
  remoto: boolean
  cabeceras: boolean
  malformado: boolean
  por: number | undefined
  peticion: Peticion | undefined
  rechazo: Rechazo | undefined
  declarado: number | undefined
  cuerpo: Buffer[]
  cuerpoTam: number
  respuesta: Buffer | undefined
  desde: number
  debe: number
  atendiendo: boolean
  limite: number
}

type Bloque = {
  id: number
  flujo: Flujo
  fragmento: Buffer[]
  tamano: number
  fin: boolean
  trailers: boolean
  hasta: number
}

function esNombreH2(s: string): boolean {
  if (!s.length || !esToken(s)) return false
  for (let i = 0; i < s.length; i++) {
    const c = s.charCodeAt(i)
    if (c >= 65 && c <= 90) return false
  }
  return true
}

function validarCampos(campos: CampoH2[]): { ok: true; declarado: number | undefined } | { ok: false } {
  const pseudo = new Map<string, string>()
  let normal = false
  const largos: string[] = []
  let hosts = 0
  for (const [nombre, valor] of campos) {
    if (CONTROL.test(valor) || valor !== valor.trim()) return { ok: false }
    if (nombre.startsWith(":")) {
      if (normal || pseudo.has(nombre) || !PSEUDO.has(nombre)) return { ok: false }
      pseudo.set(nombre, valor)
      continue
    }
    normal = true
    if (!esNombreH2(nombre) || DE_CONEXION.has(nombre)) return { ok: false }
    if (nombre === "te" && valor.trim() !== "trailers") return { ok: false }
    if (nombre === "content-length") largos.push(valor)
    if (nombre === "host") hosts++
  }
  if (!pseudo.has(":method") || !pseudo.has(":scheme") || !pseudo.get(":path") || hosts > 1) return { ok: false }
  if (!largos.length) return { ok: true, declarado: undefined }
  let primero: number | undefined
  for (const l of largos) {
    if (!DIGITOS.test(l)) return { ok: false }
    const n = Number(l)
    if (primero === undefined) primero = n
    else if (primero !== n) return { ok: false }
  }
  return { ok: true, declarado: primero }
}

function peticionDe(campos: CampoH2[], cliente: string): Peticion | Rechazo {
  const pseudo = new Map<string, string>()
  const cabeceras: [string, string][] = []
  const galletas: string[] = []
  for (const [nombre, valor] of campos) {
    if (nombre.startsWith(":")) pseudo.set(nombre, valor)
    else if (nombre === "cookie") galletas.push(valor)
    else cabeceras.push([nombre, valor])
  }
  if (galletas.length) cabeceras.push(["cookie", galletas.join("; ")])
  const auth = pseudo.get(":authority")
  if (auth !== undefined) {
    const sinHost = cabeceras.filter(([n]) => n !== "host")
    sinHost.push(["host", auth])
    cabeceras.length = 0
    cabeceras.push(...sinHost)
  }
  const verbo = pseudo.get(":method")!
  const destino = pseudo.get(":path")!
  try {
    if (!esToken(verbo)) return new Rechazo(400, "método mal formado")
    if (!METODOS.includes(verbo)) return new Rechazo(501, "método no implementado")
    const p = new Peticion(verbo, destino, cabeceras, Buffer.alloc(0), "HTTP/2")
    p.cliente = cliente
    return p
  } catch (fallo) {
    if (fallo instanceof Rechazo) return fallo
    return new Rechazo(400, "petición mal formada")
  }
}

function recortar(tipo: number, banderas: number, carga: Buffer): Buffer {
  let desde = 0
  let relleno = 0
  if (banderas & RELLENO) {
    if (!carga.length) throw new FalloH2(ERR_PROTOCOLO, "relleno declarado y carga vacía")
    relleno = carga[0]!
    desde = 1
  }
  if (tipo === HEADERS && banderas & PRIORIDAD) desde += 5
  if (desde + relleno > carga.length) throw new FalloH2(ERR_PROTOCOLO, "relleno mayor que la carga")
  return carga.subarray(desde, carga.length - relleno)
}

function camposDeRespuesta(r: Respuesta): CampoH2[] {
  const campos: CampoH2[] = [
    [":status", String(r.estado)],
    ["date", new Date().toUTCString()],
  ]
  for (const [nombre, valor] of r.cabeceras) {
    const bajo = nombre.toLowerCase()
    if (!DE_CONEXION.has(bajo) && bajo !== "content-length") campos.push([bajo, valor])
  }
  if (r.estado !== 204 && r.estado !== 304) campos.push(["content-length", String(r.cuerpo.length)])
  return campos
}

export function atenderHttp2(
  socket: Socket,
  resto: Buffer,
  ajustes: Ajustes,
  cabecerasSeg: CabecerasSeg,
  responder: (peticion: Peticion) => Promise<Respuesta>,
  topeDe: (peticion: Peticion) => number,
  estaParando: () => boolean,
  primera?: Peticion,
  ajustesInit?: Buffer,
  yaPreambulo = true,
): Promise<void> {
  return new Promise((terminar) => {
    const cliente = socket.remoteAddress ?? ""
    const hpack = new Decodificador(4096, LISTA)
    const flujos = new Map<number, Flujo>()
    const cerrados = new Map<number, boolean>()
    let entrada = resto
    let preambuloPendiente = !yaPreambulo
    let ultimo = 0
    let bloque: Bloque | undefined
    let ventana = VENTANA
    let recepcion = VENTANA
    let inicial = VENTANA
    let retenido = 0
    let guardado = 0
    let huerfanos = 0
    let anulados = 0
    let control = 0
    let cortes = 0
    let vacias = 0
    let ociosa = ahora()
    let cerrando = false
    let apagando = false
    let imposible = false
    let finalizado = false

    const concluir = () => {
      if (finalizado) return
      finalizado = true
      clearInterval(reloj)
      despedir()
      terminar()
    }

    const escribir = (datos: Buffer) => {
      if (socket.destroyed || !socket.writable) return
      socket.write(datos)
    }

    const escribirTrama = (tipo: number, banderas: number, flujo: number, carga?: Buffer) => {
      escribir(armarTrama(tipo, banderas, flujo, carga))
    }

    const olvidar = (id: number, nuestro: boolean) => {
      const f = flujos.get(id)
      if (f) {
        flujos.delete(id)
        if (f.respuesta) retenido -= f.respuesta.length - f.desde
        if (f.atendiendo) huerfanos++
        else guardado -= f.cuerpoTam
      }
      cerrados.set(id, nuestro)
      if (cerrados.size > RECUERDO) {
        const primero = cerrados.keys().next().value
        if (primero !== undefined) cerrados.delete(primero)
      }
    }

    const despedir = () => {
      for (const id of [...flujos.keys()]) olvidar(id, true)
      cerrando = true
      entrada = Buffer.alloc(0)
      bloque = undefined
    }

    const romper = (codigo: number) => {
      const carga = Buffer.alloc(8)
      carga.writeUInt32BE(ultimo, 0)
      carga.writeUInt32BE(codigo, 4)
      escribirTrama(GOAWAY, 0, 0, carga)
      despedir()
      if (!socket.destroyed) socket.end()
      concluir()
    }

    const cancelar = (id: number, codigo: number) => {
      const carga = Buffer.alloc(4)
      carga.writeUInt32BE(codigo, 0)
      escribirTrama(RST_STREAM, 0, id, carga)
      olvidar(id, true)
    }

    const cortar = (id: number, codigo: number) => {
      cancelar(id, codigo)
      cortes++
      if (cortes > CORTES) throw new FalloH2(ERR_CALMA, "demasiados flujos cortados")
    }

    const enviarCabeceras = (id: number, bl: Buffer, fin: boolean) => {
      if (!bl.length) {
        escribirTrama(HEADERS, FIN_CABECERAS | (fin ? FIN_FLUJO : 0), id)
        return
      }
      for (let i = 0; i < bl.length; i += TRAMA) {
        const trozo = bl.subarray(i, Math.min(i + TRAMA, bl.length))
        const tipo = i === 0 ? HEADERS : CONTINUATION
        let banderas = 0
        if (fin && i === 0) banderas |= FIN_FLUJO
        if (i + trozo.length === bl.length) banderas |= FIN_CABECERAS
        escribirTrama(tipo, banderas, id, trozo)
      }
    }

    const rehusar = (id: number, estado: number) => {
      const f = flujos.get(id)
      if (!f) return
      const r = conCabeceras(new Respuesta(estado), cabecerasSeg.para(false))
      enviarCabeceras(id, codificar(camposDeRespuesta(r)), true)
      if (f.remoto) olvidar(id, false)
      else cancelar(id, ERR_NINGUNO)
    }

    const repartir = () => {
      while (ventana > 0 && !cerrando) {
        let movido = false
        for (const [id, f] of [...flujos.entries()]) {
          if (!f.respuesta || f.ventana <= 0) continue
          const resta = f.respuesta.length - f.desde
          const n = Math.min(resta, f.ventana, ventana, TRAMA)
          const fin = n === resta
          escribirTrama(DATA, fin ? FIN_FLUJO : 0, id, f.respuesta.subarray(f.desde, f.desde + n))
          f.desde += n
          f.ventana -= n
          ventana -= n
          retenido -= n
          control = 0
          movido = true
          if (fin) olvidar(id, false)
          else {
            f.debe -= n
            if (f.debe <= 0) {
              f.debe = Math.min(resta - n, AVANCE)
              f.limite = ahora() + ajustes.espera
            }
          }
          if (ventana <= 0) break
        }
        if (!movido) break
      }
    }

    const atenderFlujo = (id: number, f: Flujo) => {
      f.atendiendo = true
      const p = f.peticion!
      const tamano = f.cuerpoTam
      p.cuerpo = f.cuerpo.length === 1 ? f.cuerpo[0]! : Buffer.concat(f.cuerpo)
      f.cuerpo = []
      f.cuerpoTam = 0
      responder(p)
        .then((r) => {
          guardado -= tamano
          if (cerrando) return
          const cur = flujos.get(id)
          if (!cur) {
            huerfanos--
            return
          }
          cur.atendiendo = false
          const sin = p.verbo === "HEAD" || r.estado === 204 || r.estado === 304
          const bl = codificar(camposDeRespuesta(r))
          const cuerpo = sin ? Buffer.alloc(0) : r.cuerpo
          if (cuerpo.length && retenido && retenido + cuerpo.length > EN_VUELO) {
            romper(ERR_CALMA)
            return
          }
          enviarCabeceras(id, bl, !cuerpo.length)
          if (!cuerpo.length) {
            olvidar(id, false)
            return
          }
          cur.respuesta = cuerpo
          cur.desde = 0
          cur.debe = Math.min(cuerpo.length, AVANCE)
          cur.limite = ahora() + ajustes.espera
          retenido += cuerpo.length
          repartir()
        })
        .catch(() => {
          guardado -= tamano
          if (cerrando) return
          const cur = flujos.get(id)
          if (!cur) {
            huerfanos--
            return
          }
          cur.atendiendo = false
          cancelar(id, ERR_INTERNO)
        })
    }

    const completo = (id: number, f: Flujo) => {
      f.remoto = true
      f.limite = Number.POSITIVE_INFINITY
      if (f.declarado !== undefined && f.cuerpoTam !== f.declarado) {
        cortar(id, ERR_PROTOCOLO)
        return
      }
      if (f.rechazo) {
        rehusar(id, f.rechazo.estado)
        return
      }
      atenderFlujo(id, f)
    }

    const sinTrabajo = () => {
      control++
      if (control > CONTROLES) throw new FalloH2(ERR_CALMA, "demasiadas tramas de control")
    }

    const vacia = () => {
      vacias++
      if (vacias > VACIAS) throw new FalloH2(ERR_CALMA, "demasiadas tramas vacías")
    }

    const aplicarAjustes = (carga: Buffer) => {
      for (let i = 0; i < carga.length; i += 6) {
        const id = carga.readUInt16BE(i)
        const val = carga.readUInt32BE(i + 2)
        if (id === 2 && val > 1) throw new FalloH2(ERR_PROTOCOLO, "ENABLE_PUSH inválido")
        if (id === 4) {
          if (val > MAXIMA) throw new FalloH2(ERR_CONTROL_DE_FLUJO, "ventana inicial imposible")
          const delta = val - inicial
          for (const f of flujos.values()) {
            if (f.ventana + delta > MAXIMA) throw new FalloH2(ERR_CONTROL_DE_FLUJO, "la ventana desborda")
          }
          for (const f of flujos.values()) f.ventana += delta
          inicial = val
        }
        if (id === 5 && (val < TRAMA || val > 0xffffff)) throw new FalloH2(ERR_PROTOCOLO, "MAX_FRAME_SIZE fuera de rango")
      }
    }

    const reponer = (id: number, actual: number): number => {
      if (actual >= Math.floor(VENTANA / 2)) return actual
      const carga = Buffer.alloc(4)
      carga.writeUInt32BE(VENTANA - actual, 0)
      escribirTrama(WINDOW_UPDATE, 0, id, carga)
      return VENTANA
    }

    const abrir = (id: number, banderas: number, carga: Buffer): Flujo => {
      if (cerrados.has(id)) {
        if (!cerrados.get(id)) throw new FalloH2(ERR_FLUJO_CERRADO, "cabeceras sobre flujo cerrado")
        return {
          entrada: 0, ventana: 0, remoto: false, cabeceras: false, malformado: true, por: undefined,
          peticion: undefined, rechazo: undefined, declarado: undefined, cuerpo: [], cuerpoTam: 0,
          respuesta: undefined, desde: 0, debe: 0, atendiendo: false, limite: Number.POSITIVE_INFINITY,
        }
      }
      if (id <= ultimo) throw new FalloH2(ERR_PROTOCOLO, "id de flujo no avanza")
      const f: Flujo = {
        entrada: VENTANA, ventana: inicial, remoto: false, cabeceras: false, malformado: false, por: undefined,
        peticion: undefined, rechazo: undefined, declarado: undefined, cuerpo: [], cuerpoTam: 0,
        respuesta: undefined, desde: 0, debe: 0, atendiendo: false, limite: Number.POSITIVE_INFINITY,
      }
      if (apagando || flujos.size + huerfanos >= FLUJOS) {
        f.malformado = true
        f.por = ERR_RECHAZADO
      } else {
        control = 0
      }
      if (banderas & PRIORIDAD) {
        const desde = banderas & RELLENO ? 1 : 0
        if (carga.length >= desde + 4 && (carga.readUInt32BE(desde) & MAXIMA) === id) {
          f.malformado = true
          f.por = ERR_PROTOCOLO
        }
      }
      ultimo = id
      flujos.set(id, f)
      return f
    }

    const terminarBloque = (b: Bloque) => {
      const campos = hpack.decodificar(Buffer.concat(b.fragmento))
      const cur = flujos.get(b.id)
      if (!cur || cur !== b.flujo) return
      if (cur.malformado) {
        if (cur.por !== undefined) cortar(b.id, cur.por)
        return
      }
      if (b.trailers) {
        if (campos.some(([n]) => !esNombreH2(n) || DE_CONEXION.has(n))) cortar(b.id, ERR_PROTOCOLO)
        else completo(b.id, cur)
        return
      }
      const val = validarCampos(campos)
      if (!val.ok) {
        cortar(b.id, ERR_PROTOCOLO)
        return
      }
      cur.cabeceras = true
      cur.declarado = val.declarado
      const res = peticionDe(campos, cliente)
      if (res instanceof Rechazo) {
        cur.rechazo = res
        cur.peticion = undefined
      } else {
        cur.peticion = res
        cur.rechazo = undefined
      }
      if (b.fin) {
        completo(b.id, cur)
        return
      }
      const tope = cur.peticion ? topeDe(cur.peticion) : ajustes.limiteCuerpo
      if (val.declarado !== undefined && val.declarado > tope) {
        rehusar(b.id, 413)
        return
      }
      cur.limite = ahora() + ajustes.plazoCuerpo
    }

    const procesar = (tipo: number, banderas: number, id: number, carga: Buffer) => {
      if (bloque && (tipo !== CONTINUATION || id !== bloque.id)) {
        throw new FalloH2(ERR_PROTOCOLO, "trama por medio de un bloque de cabeceras")
      }
      if (tipo === DATA || tipo === HEADERS || tipo === CONTINUATION) ociosa = ahora()
      if (tipo === DATA) {
        if (!id) throw new FalloH2(ERR_PROTOCOLO, "DATA sobre el flujo 0")
        if (carga.length > recepcion) throw new FalloH2(ERR_CONTROL_DE_FLUJO, "ventana de conexión excedida")
        recepcion = reponer(0, recepcion - carga.length)
        const fin = (banderas & FIN_FLUJO) !== 0
        const datos = recortar(DATA, banderas, carga)
        if (!carga.length && !fin) vacia()
        const f = flujos.get(id)
        if (!f) {
          if (id > ultimo) throw new FalloH2(ERR_PROTOCOLO, "DATA sobre flujo inexistente")
          if (!cerrados.get(id)) cortar(id, ERR_FLUJO_CERRADO)
          return
        }
        if (f.remoto) {
          cortar(id, ERR_FLUJO_CERRADO)
          return
        }
        if (carga.length > f.entrada) throw new FalloH2(ERR_CONTROL_DE_FLUJO, "ventana de flujo excedida")
        f.entrada -= carga.length
        const total = f.cuerpoTam + datos.length
        const tope = f.peticion ? topeDe(f.peticion) : ajustes.limiteCuerpo
        if (f.declarado !== undefined && total > f.declarado) cortar(id, ERR_PROTOCOLO)
        else if (total > tope) rehusar(id, 413)
        else if (guardado + datos.length > EN_VUELO) rehusar(id, 503)
        else {
          if (datos.length) {
            f.cuerpo.push(datos)
            f.cuerpoTam = total
            guardado += datos.length
          }
          if (fin) completo(id, f)
          else f.entrada = reponer(id, f.entrada)
        }
      } else if (tipo === HEADERS) {
        if (!id) throw new FalloH2(ERR_PROTOCOLO, "HEADERS sobre el flujo 0")
        if (id % 2 === 0) throw new FalloH2(ERR_PROTOCOLO, "HEADERS sobre un flujo par")
        const frag = recortar(HEADERS, banderas, carga)
        const fin = (banderas & FIN_FLUJO) !== 0
        let f = flujos.get(id)
        const trailers = !!f && !f.remoto && f.cabeceras
        if (trailers && !fin) throw new FalloH2(ERR_PROTOCOLO, "segundo bloque sin fin")
        if (f && f.remoto) {
          f.malformado = true
          f.por = ERR_FLUJO_CERRADO
        }
        if (!f) f = abrir(id, banderas, carga)
        if (!frag.length && !(banderas & FIN_CABECERAS)) vacia()
        const b: Bloque = {
          id, flujo: f, fragmento: [Buffer.from(frag)], tamano: frag.length, fin, trailers,
          hasta: ahora() + ajustes.plazoCabecera,
        }
        if (banderas & FIN_CABECERAS) terminarBloque(b)
        else bloque = b
      } else if (tipo === PRIORITY) {
        if (!id) throw new FalloH2(ERR_PROTOCOLO, "PRIORITY sobre la conexión")
        if (carga.length !== 5) throw new FalloH2(ERR_TAMANO, "PRIORITY no mide 5")
        sinTrabajo()
        if ((carga.readUInt32BE(0) & MAXIMA) === id) cortar(id, ERR_PROTOCOLO)
      } else if (tipo === RST_STREAM) {
        if (!id) throw new FalloH2(ERR_PROTOCOLO, "RST_STREAM sobre la conexión")
        if (carga.length !== 4) throw new FalloH2(ERR_TAMANO, "RST_STREAM no mide 4")
        if (id > ultimo || id % 2 === 0) throw new FalloH2(ERR_PROTOCOLO, "RST_STREAM en flujo inexistente")
        if (flujos.has(id)) olvidar(id, false)
        anulados++
        if (anulados > ANULADOS) throw new FalloH2(ERR_CALMA, "demasiados flujos anulados")
      } else if (tipo === SETTINGS) {
        if (id) throw new FalloH2(ERR_PROTOCOLO, "SETTINGS sobre un flujo")
        if (banderas & ACK) {
          if (carga.length) throw new FalloH2(ERR_TAMANO, "SETTINGS con ACK y carga")
          return
        }
        if (carga.length % 6) throw new FalloH2(ERR_TAMANO, "SETTINGS no múltiplo de 6")
        sinTrabajo()
        aplicarAjustes(carga)
        escribirTrama(SETTINGS, ACK, 0)
      } else if (tipo === PUSH_PROMISE) {
        throw new FalloH2(ERR_PROTOCOLO, "PUSH_PROMISE de un cliente")
      } else if (tipo === PING) {
        if (id) throw new FalloH2(ERR_PROTOCOLO, "PING sobre un flujo")
        if (carga.length !== 8) throw new FalloH2(ERR_TAMANO, "PING no mide 8")
        if (banderas & ACK) return
        sinTrabajo()
        escribirTrama(PING, ACK, 0, carga)
      } else if (tipo === GOAWAY) {
        if (id) throw new FalloH2(ERR_PROTOCOLO, "GOAWAY sobre un flujo")
      } else if (tipo === WINDOW_UPDATE) {
        if (carga.length !== 4) throw new FalloH2(ERR_TAMANO, "WINDOW_UPDATE no mide 4")
        const inc = carga.readUInt32BE(0) & MAXIMA
        if (!id && !inc) throw new FalloH2(ERR_PROTOCOLO, "incremento cero en conexión")
        if (id > ultimo || (id && id % 2 === 0)) throw new FalloH2(ERR_PROTOCOLO, "WINDOW_UPDATE en flujo inexistente")
        sinTrabajo()
        if (!id) {
          if (ventana + inc > MAXIMA) throw new FalloH2(ERR_CONTROL_DE_FLUJO, "ventana de conexión desbordada")
          ventana += inc
          return
        }
        if (!inc) {
          cortar(id, ERR_PROTOCOLO)
          return
        }
        const f = flujos.get(id)
        if (!f) return
        if (f.ventana + inc > MAXIMA) {
          cortar(id, ERR_CONTROL_DE_FLUJO)
          return
        }
        f.ventana += inc
      } else if (tipo === CONTINUATION) {
        if (!bloque) throw new FalloH2(ERR_PROTOCOLO, "CONTINUATION sin HEADERS")
        bloque.fragmento.push(carga)
        bloque.tamano += carga.length
        if (bloque.tamano > BLOQUE) throw new FalloH2(ERR_CALMA, "bloque de cabeceras sin fin")
        if (!(banderas & FIN_CABECERAS)) {
          if (!carga.length) vacia()
          return
        }
        const terminado = bloque
        bloque = undefined
        terminarBloque(terminado)
      } else {
        sinTrabajo()
      }
    }

    const avanzar = () => {
      if (cerrando) return
      try {
        if (preambuloPendiente) {
          const cmp = Math.min(entrada.length, PREAMBULO.length)
          if (!entrada.subarray(0, cmp).equals(PREAMBULO.subarray(0, cmp))) {
            throw new FalloH2(ERR_PROTOCOLO, "preámbulo inválido")
          }
          if (entrada.length < PREAMBULO.length) return
          entrada = entrada.subarray(PREAMBULO.length)
          preambuloPendiente = false
          if (imposible) throw new FalloH2(ERR_PROTOCOLO, "HTTP2-Settings inválido")
        }
        let leido = 0
        while (!cerrando && entrada.length - leido >= 9) {
          const largo = (entrada[leido]! << 16) | (entrada[leido + 1]! << 8) | entrada[leido + 2]!
          if (largo > TRAMA) throw new FalloH2(ERR_TAMANO, "trama mayor que el máximo")
          if (entrada.length - leido < 9 + largo) break
          const tipo = entrada[leido + 3]!
          const banderas = entrada[leido + 4]!
          const id = entrada.readUInt32BE(leido + 5) & MAXIMA
          const carga = entrada.subarray(leido + 9, leido + 9 + largo)
          leido += 9 + largo
          procesar(tipo, banderas, id, carga)
        }
        if (leido) entrada = entrada.subarray(leido)
        repartir()
      } catch (fallo) {
        if (fallo instanceof FalloH2) romper(fallo.codigo)
        else romper(ERR_PROTOCOLO)
      }
    }

    const reloj = setInterval(() => {
      if (cerrando) return
      if (estaParando() && !apagando) {
        apagando = true
        const carga = Buffer.alloc(8)
        carga.writeUInt32BE(ultimo, 0)
        carga.writeUInt32BE(ERR_NINGUNO, 4)
        escribirTrama(GOAWAY, 0, 0, carga)
        if (!flujos.size) {
          if (!socket.destroyed) socket.end()
          concluir()
          return
        }
      }
      const t = ahora()
      if (bloque && t >= bloque.hasta) {
        romper(ERR_CALMA)
        return
      }
      let enMarcha = false
      for (const [id, f] of [...flujos.entries()]) {
        if (t >= f.limite) {
          if (!f.respuesta) rehusar(id, 408)
          else cancelar(id, ERR_CANCELADO)
        } else if (f.respuesta || f.atendiendo) {
          enMarcha = true
        }
      }
      if (enMarcha) ociosa = t
      else if (t >= ociosa + ajustes.inactividad) {
        romper(ERR_NINGUNO)
        return
      }
      repartir()
    }, 50)

    if (primera) {
      escribir(Buffer.from("HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: h2c\r\n\r\n"))
    }
    escribirTrama(SETTINGS, 0, 0, AJUSTES_SERVIDOR)
    if (ajustesInit) {
      try {
        aplicarAjustes(ajustesInit)
      } catch {
        imposible = true
      }
    }
    if (primera && !imposible) {
      const p = ascendida(primera)
      const f: Flujo = {
        entrada: VENTANA, ventana: inicial, remoto: true, cabeceras: true, malformado: false, por: undefined,
        peticion: p, rechazo: undefined, declarado: undefined, cuerpo: [p.cuerpo], cuerpoTam: p.cuerpo.length,
        respuesta: undefined, desde: 0, debe: 0, atendiendo: false, limite: Number.POSITIVE_INFINITY,
      }
      guardado += f.cuerpoTam
      flujos.set(1, f)
      ultimo = 1
      atenderFlujo(1, f)
    }

    socket.on("data", (trozo: Buffer) => {
      if (cerrando) return
      entrada = entrada.length ? Buffer.concat([entrada, trozo]) : trozo
      avanzar()
    })
    socket.on("end", () => concluir())
    socket.on("close", () => concluir())
    socket.on("error", () => concluir())
    socket.resume()
    avanzar()
  })
}
