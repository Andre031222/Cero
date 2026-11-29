from collections import deque
from functools import cache

COMPRESION = 0x9
CALMA = 0xB
CAMPOS = 256

ESTATICA = (
    (":authority", ""), (":method", "GET"), (":method", "POST"), (":path", "/"),
    (":path", "/index.html"), (":scheme", "http"), (":scheme", "https"), (":status", "200"),
    (":status", "204"), (":status", "206"), (":status", "304"), (":status", "400"),
    (":status", "404"), (":status", "500"), ("accept-charset", ""),
    ("accept-encoding", "gzip, deflate"), ("accept-language", ""), ("accept-ranges", ""),
    ("accept", ""), ("access-control-allow-origin", ""), ("age", ""), ("allow", ""),
    ("authorization", ""), ("cache-control", ""), ("content-disposition", ""),
    ("content-encoding", ""), ("content-language", ""), ("content-length", ""),
    ("content-location", ""), ("content-range", ""), ("content-type", ""), ("cookie", ""),
    ("date", ""), ("etag", ""), ("expect", ""), ("expires", ""), ("from", ""), ("host", ""),
    ("if-match", ""), ("if-modified-since", ""), ("if-none-match", ""), ("if-range", ""),
    ("if-unmodified-since", ""), ("last-modified", ""), ("link", ""), ("location", ""),
    ("max-forwards", ""), ("proxy-authenticate", ""), ("proxy-authorization", ""), ("range", ""),
    ("referer", ""), ("refresh", ""), ("retry-after", ""), ("server", ""), ("set-cookie", ""),
    ("strict-transport-security", ""), ("transfer-encoding", ""), ("user-agent", ""),
    ("vary", ""), ("via", ""), ("www-authenticate", ""),
)

LARGOS = (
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
)


def _canonicos(largos):
    codigos, codigo, anterior = [0] * len(largos), -1, min(largos)
    for simbolo in sorted(range(len(largos)), key=lambda s: (largos[s], s)):
        codigo = (codigo + 1) << largos[simbolo] - anterior
        anterior = largos[simbolo]
        codigos[simbolo] = codigo
    return tuple(codigos)


CODIGOS = _canonicos(LARGOS)
EOS = 256


class FalloH2(Exception):

    def __init__(self, codigo, motivo):
        super().__init__(motivo)
        self.codigo = codigo


def coste(nombre, valor):
    return len(nombre) + len(valor) + 32


class Decodificador:

    def __init__(self, maximo=4096, lista=16384):
        self.maximo = maximo
        self.tope = maximo
        self.lista = lista
        self.tabla = deque()
        self.ocupado = 0

    def decodificar(self, bloque):
        campos, tamano, i, al_principio = [], 0, 0, True
        while i < len(bloque):
            octeto = bloque[i]
            if octeto & 0x80:
                indice, i = entero(bloque, i, 7)
                campo = self._buscar(indice)
            elif octeto & 0x40:
                campo, i = self._literal(bloque, i, 6)
                self._meter(campo)
            elif octeto & 0x20:
                if not al_principio:
                    raise FalloH2(COMPRESION, "actualización de tabla fuera del principio del bloque")
                nuevo, i = entero(bloque, i, 5)
                self._redimensionar(nuevo)
                continue
            else:
                campo, i = self._literal(bloque, i, 4)
            al_principio = False
            tamano += coste(*campo)
            campos.append(campo)
            if tamano > self.lista:
                raise FalloH2(CALMA, "la lista de cabeceras se pasa del máximo al expandirse")
            if len(campos) > CAMPOS:
                raise FalloH2(CALMA, "más campos de los que se admiten")
        return campos

    def _redimensionar(self, nuevo):
        if nuevo > self.maximo:
            raise FalloH2(COMPRESION, "actualización de tabla mayor que la negociada")
        self.tope = nuevo
        self._desalojar(0)

    def _meter(self, campo):
        sitio = coste(*campo)
        self._desalojar(sitio)
        if sitio <= self.tope:
            self.tabla.appendleft(campo)
            self.ocupado += sitio

    def _desalojar(self, sitio):
        while self.tabla and self.ocupado + sitio > self.tope:
            self.ocupado -= coste(*self.tabla.pop())

    def _buscar(self, indice):
        if 0 < indice <= len(ESTATICA):
            return ESTATICA[indice - 1]
        if 0 < indice - len(ESTATICA) <= len(self.tabla):
            return self.tabla[indice - len(ESTATICA) - 1]
        raise FalloH2(COMPRESION, f"índice de HPACK fuera de la tabla: {indice}")

    def _literal(self, bloque, i, bits):
        indice, i = entero(bloque, i, bits)
        if indice:
            nombre = self._buscar(indice)[0]
        else:
            nombre, i = self._cadena(bloque, i)
        valor, i = self._cadena(bloque, i)
        return (nombre, valor), i

    def _cadena(self, bloque, i):
        if i >= len(bloque):
            raise FalloH2(COMPRESION, "cadena HPACK cortada")
        huffman = bloque[i] & 0x80
        largo, i = entero(bloque, i, 7)
        if i + largo > len(bloque):
            raise FalloH2(COMPRESION, "cadena HPACK cortada")
        if (largo * 8 // 30 if huffman else largo) > self.lista:
            raise FalloH2(CALMA, "una cadena que no cabe en la lista de cabeceras")
        crudo = bloque[i:i + largo]
        return descomprimir(crudo) if huffman else crudo.decode("latin-1"), i + largo


def entero(bloque, i, bits):
    mascara = (1 << bits) - 1
    valor = bloque[i] & mascara
    i += 1
    if valor < mascara:
        return valor, i
    desplazamiento = 0
    while True:
        if i >= len(bloque):
            raise FalloH2(COMPRESION, "entero HPACK cortado")
        if desplazamiento > 28:
            raise FalloH2(COMPRESION, "entero HPACK demasiado grande")
        octeto = bloque[i]
        i += 1
        valor += (octeto & 0x7F) << desplazamiento
        desplazamiento += 7
        if not octeto & 0x80:
            return valor, i


@cache
def _automata():
    arbol = [[0, 0]]
    for simbolo, (codigo, largo) in enumerate(zip(CODIGOS, LARGOS)):
        nodo = 0
        for b in range(largo - 1, 0, -1):
            bit = codigo >> b & 1
            if not arbol[nodo][bit]:
                arbol[nodo][bit] = len(arbol)
                arbol.append([0, 0])
            nodo = arbol[nodo][bit]
        arbol[nodo][codigo & 1] = -simbolo - 1
    finales, nodo = {0}, 0
    for _ in range(7):
        nodo = arbol[nodo][1]
        finales.add(nodo)
    destinos, salidas = [], []
    for desde in range(len(arbol)):
        for medio in range(16):
            nodo, texto = desde, bytearray()
            for b in range(3, -1, -1):
                siguiente = arbol[nodo][medio >> b & 1]
                if siguiente == -EOS - 1:
                    nodo = -1
                    break
                if siguiente > 0:
                    nodo = siguiente
                else:
                    texto.append(-siguiente - 1)
                    nodo = 0
            destinos.append(nodo)
            salidas.append(bytes(texto))
    return destinos, salidas, frozenset(finales)


def descomprimir(datos):
    destinos, salidas, finales = _automata()
    salida, nodo = bytearray(), 0
    for octeto in datos:
        for medio in (octeto >> 4, octeto & 0xF):
            salto = nodo << 4 | medio
            nodo = destinos[salto]
            if nodo < 0:
                raise FalloH2(COMPRESION, "EOS dentro de una cadena Huffman")
            salida += salidas[salto]
    if nodo not in finales:
        raise FalloH2(COMPRESION, "relleno Huffman de ocho bits o más, o que no son unos")
    return salida.decode("latin-1")


def comprimir(datos):
    salida, acumulado, bits = bytearray(), 0, 0
    for simbolo in datos:
        acumulado = acumulado << LARGOS[simbolo] | CODIGOS[simbolo]
        bits += LARGOS[simbolo]
        while bits >= 8:
            bits -= 8
            salida.append(acumulado >> bits & 0xFF)
        acumulado &= (1 << bits) - 1
    if bits:
        salida.append((acumulado << 8 - bits | (1 << 8 - bits) - 1) & 0xFF)
    return bytes(salida)


EXACTOS = {campo: i for i, campo in reversed(list(enumerate(ESTATICA, 1)))}
NOMBRES = {nombre: i for i, (nombre, _) in reversed(list(enumerate(ESTATICA, 1)))}


def numero(valor, bits, bandera=0):
    mascara = (1 << bits) - 1
    if valor < mascara:
        return bytes([bandera | valor])
    salida = bytearray([bandera | mascara])
    valor -= mascara
    while valor >= 0x80:
        salida.append(valor & 0x7F | 0x80)
        valor >>= 7
    salida.append(valor)
    return bytes(salida)


def _texto(texto):
    crudo = texto.encode("latin-1")
    comprimido = comprimir(crudo)
    if len(comprimido) < len(crudo):
        return numero(len(comprimido), 7, 0x80) + comprimido
    return numero(len(crudo), 7) + crudo


def codificar(campos):
    salida = bytearray()
    for nombre, valor in campos:
        exacto = EXACTOS.get((nombre, valor))
        if exacto:
            salida += numero(exacto, 7, 0x80)
            continue
        indice = NOMBRES.get(nombre)
        salida += numero(indice, 4) if indice else b"\x00" + _texto(nombre)
        salida += _texto(valor)
    return bytes(salida)
