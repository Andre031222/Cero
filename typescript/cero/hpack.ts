export const ERR_NINGUNO = 0x0
export const ERR_PROTOCOLO = 0x1
export const ERR_INTERNO = 0x2
export const ERR_CONTROL_DE_FLUJO = 0x3
export const ERR_FLUJO_CERRADO = 0x5
export const ERR_TAMANO = 0x6
export const ERR_RECHAZADO = 0x7
export const ERR_CANCELADO = 0x8
export const ERR_COMPRESION = 0x9
export const ERR_CALMA = 0xb
export const MAX_CAMPOS = 256
const EOS = 256

export class FalloH2 extends Error {
  codigo: number

  constructor(codigo: number, motivo: string) {
    super(motivo)
    this.codigo = codigo
  }
}

export type CampoH2 = [string, string]

const ESTATICA: CampoH2[] = [
  [":authority", ""], [":method", "GET"], [":method", "POST"], [":path", "/"],
  [":path", "/index.html"], [":scheme", "http"], [":scheme", "https"], [":status", "200"],
  [":status", "204"], [":status", "206"], [":status", "304"], [":status", "400"],
  [":status", "404"], [":status", "500"], ["accept-charset", ""],
  ["accept-encoding", "gzip, deflate"], ["accept-language", ""], ["accept-ranges", ""],
  ["accept", ""], ["access-control-allow-origin", ""], ["age", ""], ["allow", ""],
  ["authorization", ""], ["cache-control", ""], ["content-disposition", ""],
  ["content-encoding", ""], ["content-language", ""], ["content-length", ""],
  ["content-location", ""], ["content-range", ""], ["content-type", ""], ["cookie", ""],
  ["date", ""], ["etag", ""], ["expect", ""], ["expires", ""], ["from", ""], ["host", ""],
  ["if-match", ""], ["if-modified-since", ""], ["if-none-match", ""], ["if-range", ""],
  ["if-unmodified-since", ""], ["last-modified", ""], ["link", ""], ["location", ""],
  ["max-forwards", ""], ["proxy-authenticate", ""], ["proxy-authorization", ""], ["range", ""],
  ["referer", ""], ["refresh", ""], ["retry-after", ""], ["server", ""], ["set-cookie", ""],
  ["strict-transport-security", ""], ["transfer-encoding", ""], ["user-agent", ""],
  ["vary", ""], ["via", ""], ["www-authenticate", ""],
]

const LARGOS = [
  13, 23, 28, 28, 28, 28, 28, 28, 28, 24, 30, 28, 28, 30, 28, 28, 28, 28, 28, 28, 28, 28, 30, 28,
  28, 28, 28, 28, 28, 28, 28, 28, 6, 10, 10, 12, 13, 6, 8, 11, 10, 10, 8, 11, 8, 6, 6, 6, 5, 5, 5,
  6, 6, 6, 6, 6, 6, 6, 7, 8, 15, 6, 12, 10, 13, 6, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7,
  7, 7, 7, 7, 7, 7, 8, 7, 8, 13, 19, 13, 14, 6, 15, 5, 6, 5, 6, 5, 6, 6, 6, 5, 7, 7, 6, 6, 6, 5,
  6, 7, 6, 5, 5, 6, 7, 7, 7, 7, 7, 15, 11, 14, 13, 28, 20, 22, 20, 20, 22, 22, 22, 23, 22, 23, 23,
  23, 23, 23, 24, 23, 24, 24, 22, 23, 24, 23, 23, 23, 23, 21, 22, 23, 22, 23, 23, 24, 22, 21, 20,
  22, 22, 23, 23, 21, 23, 22, 22, 24, 21, 22, 23, 23, 21, 21, 22, 21, 23, 22, 23, 23, 20, 22, 22,
  22, 23, 22, 22, 23, 26, 26, 20, 19, 22, 23, 22, 25, 26, 26, 26, 27, 27, 26, 24, 25, 19, 21, 26,
  27, 27, 26, 27, 24, 21, 21, 26, 26, 28, 27, 27, 27, 20, 24, 20, 21, 22, 21, 21, 23, 22, 22, 25,
  25, 24, 24, 26, 23, 26, 27, 26, 26, 27, 27, 27, 27, 27, 28, 27, 27, 27, 27, 27, 26, 30,
]

const CODIGOS: number[] = new Array(LARGOS.length).fill(0)
{
  const orden = LARGOS.map((_, i) => i).sort((a, b) => (LARGOS[a]! - LARGOS[b]!) || (a - b))
  let codigo = 0
  let anterior = LARGOS[orden[0]!]!
  let primero = true
  for (const s of orden) {
    if (primero) {
      codigo = 0
      primero = false
    } else {
      codigo = (codigo + 1) * (2 ** (LARGOS[s]! - anterior))
    }
    anterior = LARGOS[s]!
    CODIGOS[s] = codigo
  }
}

const ARBOL: [number, number][] = [[0, 0]]
for (let s = 0; s < 257; s++) {
  const c = CODIGOS[s]!
  const l = LARGOS[s]!
  let nodo = 0
  for (let b = l - 1; b > 0; b--) {
    const bit = (c >>> b) & 1
    if (ARBOL[nodo]![bit] === 0) {
      ARBOL[nodo]![bit] = ARBOL.length
      ARBOL.push([0, 0])
    }
    nodo = ARBOL[nodo]![bit]!
  }
  ARBOL[nodo]![c & 1] = -s - 1
}

const FINALES = new Set<number>([0])
{
  let nodo = 0
  for (let k = 0; k < 7; k++) {
    nodo = ARBOL[nodo]![1]!
    FINALES.add(nodo)
  }
}

const DESTINOS = new Int32Array(ARBOL.length * 16)
const SALIDAS: Buffer[] = new Array(ARBOL.length * 16)
for (let desde = 0; desde < ARBOL.length; desde++) {
  for (let medio = 0; medio < 16; medio++) {
    let cur = desde
    const texto: number[] = []
    for (let b = 3; b >= 0; b--) {
      const sig = ARBOL[cur]![(medio >> b) & 1]!
      if (sig === -EOS - 1) {
        cur = -1
        break
      }
      if (sig > 0) {
        cur = sig
      } else {
        texto.push(-sig - 1)
        cur = 0
      }
    }
    const idx = (desde << 4) | medio
    DESTINOS[idx] = cur
    SALIDAS[idx] = Buffer.from(texto)
  }
}

const EXACTOS = new Map<string, number>()
const NOMBRES = new Map<string, number>()
for (let i = ESTATICA.length - 1; i >= 0; i--) {
  const [n, v] = ESTATICA[i]!
  EXACTOS.set(`${n}\0${v}`, i + 1)
  NOMBRES.set(n, i + 1)
}

export function coste(nombre: string, valor: string): number {
  return nombre.length + valor.length + 32
}

export function descomprimir(datos: Buffer): string {
  const partes: Buffer[] = []
  let nodo = 0
  for (const octeto of datos) {
    for (const medio of [octeto >> 4, octeto & 0xf]) {
      const salto = (nodo << 4) | medio
      nodo = DESTINOS[salto]!
      if (nodo < 0) throw new FalloH2(ERR_COMPRESION, "EOS dentro de una cadena Huffman")
      const trozo = SALIDAS[salto]!
      if (trozo.length) partes.push(trozo)
    }
  }
  if (!FINALES.has(nodo)) throw new FalloH2(ERR_COMPRESION, "relleno Huffman inválido")
  return Buffer.concat(partes).toString("latin1")
}

export function comprimir(datos: Buffer): Buffer {
  const salida: number[] = []
  let acumulado = 0n
  let bits = 0
  for (const s of datos) {
    const l = LARGOS[s]!
    acumulado = (acumulado << BigInt(l)) | BigInt(CODIGOS[s]!)
    bits += l
    while (bits >= 8) {
      bits -= 8
      salida.push(Number((acumulado >> BigInt(bits)) & 0xffn))
    }
    acumulado &= (1n << BigInt(bits)) - 1n
  }
  if (bits > 0) {
    const resto = 8 - bits
    salida.push(Number(((acumulado << BigInt(resto)) | ((1n << BigInt(resto)) - 1n)) & 0xffn))
  }
  return Buffer.from(salida)
}

export function leerEntero(bloque: Buffer, i: number, bits: number): [number, number] {
  const mascara = (1 << bits) - 1
  let valor = bloque[i]! & mascara
  i++
  if (valor < mascara) return [valor, i]
  let desplazamiento = 0
  while (true) {
    if (i >= bloque.length) throw new FalloH2(ERR_COMPRESION, "entero HPACK cortado")
    if (desplazamiento > 28) throw new FalloH2(ERR_COMPRESION, "entero HPACK demasiado grande")
    const octeto = bloque[i]!
    i++
    valor += (octeto & 0x7f) * (2 ** desplazamiento)
    desplazamiento += 7
    if ((octeto & 0x80) === 0) return [valor, i]
  }
}

function escribirEntero(dst: number[], valor: number, bits: number, bandera = 0) {
  const mascara = (1 << bits) - 1
  if (valor < mascara) {
    dst.push(bandera | valor)
    return
  }
  dst.push(bandera | mascara)
  valor -= mascara
  while (valor >= 0x80) {
    dst.push((valor & 0x7f) | 0x80)
    valor >>>= 7
  }
  dst.push(valor)
}

function escribirTexto(dst: number[], texto: string) {
  const crudo = Buffer.from(texto, "latin1")
  const comp = comprimir(crudo)
  if (comp.length < crudo.length) {
    escribirEntero(dst, comp.length, 7, 0x80)
    for (const b of comp) dst.push(b)
  } else {
    escribirEntero(dst, crudo.length, 7, 0)
    for (const b of crudo) dst.push(b)
  }
}

export function codificar(campos: CampoH2[]): Buffer {
  const salida: number[] = []
  for (const [nombre, valor] of campos) {
    const exacto = EXACTOS.get(`${nombre}\0${valor}`)
    if (exacto !== undefined) {
      escribirEntero(salida, exacto, 7, 0x80)
      continue
    }
    const idx = NOMBRES.get(nombre)
    if (idx !== undefined) escribirEntero(salida, idx, 4, 0)
    else {
      salida.push(0)
      escribirTexto(salida, nombre)
    }
    escribirTexto(salida, valor)
  }
  return Buffer.from(salida)
}

export class Decodificador {
  private maximo: number
  private tope: number
  private lista: number
  private tabla: CampoH2[] = []
  private ocupado = 0

  constructor(maximo = 4096, lista = 16384) {
    this.maximo = maximo
    this.tope = maximo
    this.lista = lista
  }

  decodificar(bloque: Buffer): CampoH2[] {
    const campos: CampoH2[] = []
    let tamano = 0
    let i = 0
    let alPrincipio = true
    while (i < bloque.length) {
      const octeto = bloque[i]!
      let campo: CampoH2
      if (octeto & 0x80) {
        const [indice, sig] = leerEntero(bloque, i, 7)
        i = sig
        campo = this.buscar(indice)
      } else if (octeto & 0x40) {
        const [c, sig] = this.literal(bloque, i, 6)
        i = sig
        campo = c
        this.meter(campo)
      } else if (octeto & 0x20) {
        if (!alPrincipio) throw new FalloH2(ERR_COMPRESION, "actualización de tabla fuera del principio")
        const [nuevo, sig] = leerEntero(bloque, i, 5)
        i = sig
        if (nuevo > this.maximo) throw new FalloH2(ERR_COMPRESION, "actualización de tabla mayor que la negociada")
        this.tope = nuevo
        this.desalojar(0)
        continue
      } else {
        const [c, sig] = this.literal(bloque, i, 4)
        i = sig
        campo = c
      }
      alPrincipio = false
      tamano += coste(campo[0], campo[1])
      campos.push(campo)
      if (tamano > this.lista) throw new FalloH2(ERR_CALMA, "la lista de cabeceras se pasa del máximo")
      if (campos.length > MAX_CAMPOS) throw new FalloH2(ERR_CALMA, "más campos de los que se admiten")
    }
    return campos
  }

  private meter(campo: CampoH2) {
    const sitio = coste(campo[0], campo[1])
    this.desalojar(sitio)
    if (sitio <= this.tope) {
      this.tabla.unshift(campo)
      this.ocupado += sitio
    }
  }

  private desalojar(sitio: number) {
    while (this.tabla.length > 0 && this.ocupado + sitio > this.tope) {
      const ultimo = this.tabla.pop()!
      this.ocupado -= coste(ultimo[0], ultimo[1])
    }
  }

  private buscar(indice: number): CampoH2 {
    if (indice > 0 && indice <= ESTATICA.length) return ESTATICA[indice - 1]!
    const din = indice - ESTATICA.length
    if (din > 0 && din <= this.tabla.length) return this.tabla[din - 1]!
    throw new FalloH2(ERR_COMPRESION, `índice de HPACK fuera de la tabla: ${indice}`)
  }

  private literal(bloque: Buffer, i: number, bits: number): [CampoH2, number] {
    const [indice, sig] = leerEntero(bloque, i, bits)
    i = sig
    let nombre: string
    if (indice !== 0) {
      nombre = this.buscar(indice)[0]
    } else {
      const [n, sigN] = this.cadena(bloque, i)
      nombre = n
      i = sigN
    }
    const [valor, sigV] = this.cadena(bloque, i)
    return [[nombre, valor], sigV]
  }

  private cadena(bloque: Buffer, i: number): [string, number] {
    if (i >= bloque.length) throw new FalloH2(ERR_COMPRESION, "cadena HPACK cortada")
    const huffman = (bloque[i]! & 0x80) !== 0
    const [largo, sig] = leerEntero(bloque, i, 7)
    i = sig
    if (largo > bloque.length - i) throw new FalloH2(ERR_COMPRESION, "cadena HPACK cortada")
    const estimado = huffman ? Math.floor((largo * 8) / 30) : largo
    if (estimado > this.lista) throw new FalloH2(ERR_CALMA, "una cadena que no cabe en la lista")
    const crudo = bloque.subarray(i, i + largo)
    return [huffman ? descomprimir(crudo) : crudo.toString("latin1"), i + largo]
  }
}
