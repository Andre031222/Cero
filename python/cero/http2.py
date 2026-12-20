import base64
import queue
import re
import selectors
import socket
import ssl
import struct
import threading
import time
from email.utils import formatdate
from math import inf

from cero.hpack import CALMA, Decodificador, FalloH2, codificar
from cero.peticion import (ANFITRION, CONTROL, METODOS, TOKEN, Peticion, Rechazo, contar,
                           partir_destino)
from cero.respuesta import Respuesta, visibles

PREAMBULO = b"PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n"
DATA, HEADERS, PRIORITY, RST_STREAM, SETTINGS, PUSH_PROMISE, PING, GOAWAY, WINDOW_UPDATE, \
    CONTINUATION = range(10)
FIN_FLUJO = ACK = 0x1
FIN_CABECERAS, RELLENO, PRIORIDAD = 0x4, 0x8, 0x20
NINGUNO, PROTOCOLO, INTERNO, CONTROL_DE_FLUJO = 0x0, 0x1, 0x2, 0x3
FLUJO_CERRADO, TAMANO, RECHAZADO, CANCELADO = 0x5, 0x6, 0x7, 0x8
TRAMA = 16384
AVANCE = 1024 * 1024
LISTA = 16384
FLUJOS = 128
VENTANA = 65535
BLOQUE = 65536
ANULADOS = 200
CONTROLES = 1000
CORTES = 1000
VACIAS = 100
MAXIMA = 0x7FFFFFFF
RECUERDO = 256
LLENO = 128 * 1024
TOPE = 512 * 1024
DE_CONEXION = {"connection", "keep-alive", "proxy-connection", "transfer-encoding", "upgrade"}
PSEUDO = {":method", ":scheme", ":path", ":authority"}
NOMBRE = re.compile(TOKEN.pattern.replace("A-Z", ""))
BASE64URL = re.compile(r"[A-Za-z0-9_-]+")
SELECTOR = getattr(selectors, "PollSelector", selectors.SelectSelector)
AJUSTES = struct.pack(">HIHIHIHIHI", 2, 0, 3, FLUJOS, 4, VENTANA, 5, TRAMA, 6, LISTA)


class Flujo:

    def __init__(self, ventana, ahora):
        self.entrada = VENTANA
        self.ventana = ventana
        self.remoto = False
        self.cabeceras = False
        self.malformado = False
        self.por = PROTOCOLO
        self.peticion = None
        self.declarado = None
        self.cuerpo = bytearray()
        self.respuesta = None
        self.desde = 0
        self.debe = 0
        self.limite = inf
        self.atendiendo = False
        self.inicio = ahora


class Bloque:

    def __init__(self, id, flujo, fragmento, fin, trailers, hasta):
        self.id = id
        self.flujo = flujo
        self.fragmento = bytearray(fragmento)
        self.fin = fin
        self.trailers = trailers
        self.hasta = hasta


def trama(tipo, banderas, flujo, carga=b""):
    return struct.pack(">I", len(carga))[1:] + bytes([tipo, banderas]) + struct.pack(">I", flujo) + carga


class Conexion:

    def __init__(self, servidor, sock, cliente, resto=b"", primera=None, ajustes=b"",
                 segura=False, esperar_preambulo=False):
        self.servidor = servidor
        self.sock = sock
        self.cliente = cliente
        self.segura = segura
        self.ahora = time.monotonic()
        self.salida = bytearray()
        self.entrada = bytearray(resto)
        self.preambulo = primera is not None or esperar_preambulo
        self.hpack = Decodificador(4096, LISTA)
        self.flujos = {}
        self.cerrados = {}
        self.ultimo = 0
        self.bloque = None
        self.ventana = VENTANA
        self.recepcion = VENTANA
        self.inicial = VENTANA
        self.retenido = 0
        self.guardado = 0
        self.huerfanos = 0
        self.anulados = self.control = self.cortes = self.vacias = 0
        self.ociosa = self.ahora
        self.escritura = inf
        self.cierre = inf
        self.cerrando = False
        self.apagando = False
        self.cortada = False
        self.fin_lectura = False
        self.viva = True
        self.hechas = queue.SimpleQueue()
        self.timbre, self.campana = socket.socketpair()
        self.campana.setblocking(False)
        if primera is not None:
            self._poner(b"HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: h2c\r\n\r\n")
        self._poner(trama(SETTINGS, 0, 0, AJUSTES))
        try:
            self._aplicar(ajustes)
            self.imposible = False
        except FalloH2:
            self.imposible = True
        if primera is not None and not self.imposible:
            flujo = self.flujos[1] = Flujo(self.inicial, self.ahora)
            flujo.remoto = flujo.cabeceras = True
            flujo.peticion = ascendida(primera)
            flujo.cuerpo = flujo.peticion.cuerpo
            self.guardado += len(flujo.cuerpo)
            self.ultimo = 1
            self._atender(1, flujo)

    def correr(self):
        try:
            with SELECTOR() as selector:
                self._bucle(selector)
        finally:
            self.viva = False
            self.timbre.close()
            self.campana.close()

    def avisar(self):
        try:
            self.campana.send(b"\0")
        except OSError:
            pass

    def _apagar(self):
        if not self.apagando:
            self.apagando = True
            self._poner(trama(GOAWAY, 0, 0, struct.pack(">II", self.ultimo, NINGUNO)))
        if not self.flujos:
            self._despedir()

    def _bucle(self, selector):
        self.sock.setblocking(False)
        selector.register(self.timbre, selectors.EVENT_READ)
        interes = 0
        self._recibir(b"")
        while True:
            if self.servidor.parado.is_set() and not self.cerrando:
                self._apagar()
            quiero = (selectors.EVENT_READ if self._leyendo() else 0) | \
                     (selectors.EVENT_WRITE if self.salida else 0)
            if quiero != interes:
                if not interes:
                    selector.register(self.sock, quiero)
                elif not quiero:
                    selector.unregister(self.sock)
                else:
                    selector.modify(self.sock, quiero)
                interes = quiero
            espera = 0 if self._pendiente() else self._proximo() - time.monotonic()
            for clave, eventos in selector.select(None if espera == inf else max(espera, 0)):
                self.ahora = time.monotonic()
                if clave.fileobj is self.timbre:
                    self._contestadas()
                    continue
                if eventos & selectors.EVENT_WRITE and not self._escribir():
                    return
                if eventos & selectors.EVENT_READ:
                    self._leer()
            if self._pendiente() and self._leyendo():
                self._leer()
            self.ahora = time.monotonic()
            self._vencer()
            if self.salida and self.ahora >= self.escritura:
                raise TimeoutError("el cliente no lee")
            if self.cerrando and not self.salida:
                if not self.cortada:
                    self.cortada = True
                    self.cierre = self.ahora + 1
                    try:
                        self.sock.shutdown(socket.SHUT_WR)
                    except (OSError, ValueError):
                        return
                if self.fin_lectura or self.ahora >= self.cierre:
                    return

    def _pendiente(self):
        return isinstance(self.sock, ssl.SSLSocket) and self.sock.pending() > 0

    def _leyendo(self):
        return not self.fin_lectura and (self.cerrando or len(self.salida) < TOPE)

    def _proximo(self):
        limite = self.escritura if self.salida else inf
        if self.cerrando:
            return min(limite, self.cierre)
        limite = min(limite, self.ociosa + self.servidor.inactividad)
        if self.bloque is not None:
            limite = min(limite, self.bloque.hasta)
        return min([limite, *(flujo.limite for flujo in self.flujos.values())])

    def _leer(self):
        try:
            datos = self.sock.recv(65536)
        except (BlockingIOError, InterruptedError, ssl.SSLWantReadError, ssl.SSLWantWriteError):
            return
        except (OSError, ValueError):
            datos = b""
        if datos:
            self._recibir(datos)
            return
        self.fin_lectura = True
        if not self.cerrando:
            self._despedir()

    def _escribir(self):
        try:
            enviados = self.sock.send(self.salida[:LLENO])
        except (BlockingIOError, InterruptedError, ssl.SSLWantReadError, ssl.SSLWantWriteError):
            return True
        except OSError:
            return False
        del self.salida[:enviados]
        self.tramo -= enviados
        if self.tramo <= 0:
            self._abrir_tramo()
        self._repartir()
        return True

    def _seguir(self, paso, *argumentos):
        if self.cerrando:
            return
        try:
            paso(*argumentos)
        except FalloH2 as fallo:
            self._romper(fallo.codigo)

    def _recibir(self, datos):
        if self.cerrando:
            return
        self.entrada += datos
        self._seguir(self._avanzar)
        self._repartir()

    def _contestadas(self):
        try:
            self.timbre.recv(4096)
        except OSError:
            pass
        while True:
            try:
                id, tamano, bloque, cuerpo = self.hechas.get_nowait()
            except queue.Empty:
                break
            self.guardado -= tamano
            if id not in self.flujos:
                self.huerfanos -= 1
            self._seguir(self._contestado, id, bloque, cuerpo)
        self._repartir()

    def _vencer(self):
        if self.cerrando:
            return
        try:
            if self.bloque is not None and self.ahora >= self.bloque.hasta:
                raise FalloH2(CALMA, "un bloque de cabeceras que no termina a tiempo")
            en_marcha = False
            for id, flujo in list(self.flujos.items()):
                if self.ahora >= flujo.limite:
                    if flujo.respuesta is None:
                        self._rehusar(id, 408)
                    else:
                        self._cancelar(id, CANCELADO)
                elif flujo.respuesta is not None or flujo.atendiendo:
                    en_marcha = True
            if en_marcha:
                self.ociosa = self.ahora
            elif self.ahora >= self.ociosa + self.servidor.inactividad:
                self._romper(NINGUNO)
                return
            self._repartir()
        except FalloH2 as fallo:
            self._romper(fallo.codigo)

    def _poner(self, octetos):
        if not self.salida:
            self._abrir_tramo()
        self.salida += octetos

    def _abrir_tramo(self):
        self.tramo = AVANCE
        self.escritura = self.ahora + self.servidor.espera

    def _romper(self, codigo):
        self._poner(trama(GOAWAY, 0, 0, struct.pack(">II", self.ultimo, codigo)))
        self._despedir()

    def _despedir(self):
        for id in list(self.flujos):
            self._olvidar(id, True)
        self.cerrando = True
        self.entrada.clear()
        self.bloque = None

    def _avanzar(self):
        entrada = self.entrada
        if self.preambulo:
            if not PREAMBULO.startswith(entrada[:len(PREAMBULO)]):
                raise FalloH2(PROTOCOLO, "el preámbulo no es el de HTTP/2")
            if len(entrada) < len(PREAMBULO):
                return
            del entrada[:len(PREAMBULO)]
            self.preambulo = False
            if self.imposible:
                raise FalloH2(PROTOCOLO, "HTTP2-Settings con un ajuste imposible")
        leido = 0
        while not self.cerrando and len(entrada) - leido >= 9:
            largo = int.from_bytes(entrada[leido:leido + 3])
            if largo > TRAMA:
                raise FalloH2(TAMANO, "trama mayor que el máximo anunciado")
            if len(entrada) - leido < 9 + largo:
                break
            tipo, banderas = entrada[leido + 3], entrada[leido + 4]
            flujo = int.from_bytes(entrada[leido + 5:leido + 9]) & MAXIMA
            carga = bytes(entrada[leido + 9:leido + 9 + largo])
            leido += 9 + largo
            self._procesar(tipo, banderas, flujo, carga)
        del entrada[:leido]

    def _procesar(self, tipo, banderas, flujo, carga):
        if self.bloque is not None and (tipo != CONTINUATION or flujo != self.bloque.id):
            raise FalloH2(PROTOCOLO, "trama por medio de un bloque de cabeceras")
        if tipo in (DATA, HEADERS, CONTINUATION):
            self.ociosa = self.ahora
        if tipo == DATA:
            self._datos(banderas, flujo, carga)
        elif tipo == HEADERS:
            self._cabeceras(banderas, flujo, carga)
        elif tipo == PRIORITY:
            self._prioridad(flujo, carga)
        elif tipo == RST_STREAM:
            self._anulado(flujo, carga)
        elif tipo == SETTINGS:
            self._ajustes(banderas, flujo, carga)
        elif tipo == PUSH_PROMISE:
            raise FalloH2(PROTOCOLO, "PUSH_PROMISE de un cliente")
        elif tipo == PING:
            self._ping(banderas, flujo, carga)
        elif tipo == GOAWAY:
            if flujo:
                raise FalloH2(PROTOCOLO, "GOAWAY sobre un flujo")
        elif tipo == WINDOW_UPDATE:
            self._credito(flujo, carga)
        elif tipo == CONTINUATION:
            self._continuacion(banderas, carga)
        else:
            self._sin_trabajo()

    def _sin_trabajo(self):
        self.control += 1
        if self.control > CONTROLES:
            raise FalloH2(CALMA, "demasiadas tramas de control sin abrir un flujo")

    def _vacia(self):
        self.vacias += 1
        if self.vacias > VACIAS:
            raise FalloH2(CALMA, "demasiadas tramas vacías")

    def _ajustes(self, banderas, flujo, carga):
        if flujo:
            raise FalloH2(PROTOCOLO, "SETTINGS sobre un flujo")
        if banderas & ACK:
            if carga:
                raise FalloH2(TAMANO, "SETTINGS con ACK y carga")
            return
        if len(carga) % 6:
            raise FalloH2(TAMANO, "SETTINGS que no es múltiplo de seis")
        self._sin_trabajo()
        self._aplicar(carga)
        self._poner(trama(SETTINGS, ACK, 0))

    def _aplicar(self, carga):
        inicial = valores(carga).get(4)
        if inicial is None:
            return
        delta = inicial - self.inicial
        if any(flujo.ventana + delta > MAXIMA for flujo in self.flujos.values()):
            raise FalloH2(CONTROL_DE_FLUJO, "la ventana inicial desborda la de un flujo")
        for flujo in self.flujos.values():
            flujo.ventana += delta
        self.inicial = inicial

    def _ping(self, banderas, flujo, carga):
        if flujo:
            raise FalloH2(PROTOCOLO, "PING sobre un flujo")
        if len(carga) != 8:
            raise FalloH2(TAMANO, "PING que no mide ocho")
        if banderas & ACK:
            return
        self._sin_trabajo()
        self._poner(trama(PING, ACK, 0, carga))

    def _credito(self, id, carga):
        if len(carga) != 4:
            raise FalloH2(TAMANO, "WINDOW_UPDATE que no mide cuatro")
        incremento = int.from_bytes(carga) & MAXIMA
        if not id and not incremento:
            raise FalloH2(PROTOCOLO, "incremento cero sobre la conexión")
        if id > self.ultimo or id and not id % 2:
            raise FalloH2(PROTOCOLO, "WINDOW_UPDATE sobre un flujo que no ha existido")
        self._sin_trabajo()
        if not id:
            if self.ventana + incremento > MAXIMA:
                raise FalloH2(CONTROL_DE_FLUJO, "la ventana de la conexión pasa de 2^31-1")
            self.ventana += incremento
            return
        if not incremento:
            self._cortar(id, PROTOCOLO)
            return
        flujo = self.flujos.get(id)
        if flujo is None:
            return
        if flujo.ventana + incremento > MAXIMA:
            self._cortar(id, CONTROL_DE_FLUJO)
            return
        flujo.ventana += incremento

    def _prioridad(self, id, carga):
        if not id:
            raise FalloH2(PROTOCOLO, "PRIORITY sobre la conexión")
        if len(carga) != 5:
            raise FalloH2(TAMANO, "PRIORITY que no mide cinco")
        self._sin_trabajo()
        if int.from_bytes(carga[:4]) & MAXIMA == id:
            self._cortar(id, PROTOCOLO)

    def _anulado(self, id, carga):
        if not id:
            raise FalloH2(PROTOCOLO, "RST_STREAM sobre la conexión")
        if len(carga) != 4:
            raise FalloH2(TAMANO, "RST_STREAM que no mide cuatro")
        if id > self.ultimo or not id % 2:
            raise FalloH2(PROTOCOLO, "RST_STREAM de un flujo que no ha existido")
        if id in self.flujos:
            self._olvidar(id, False)
        self.anulados += 1
        if self.anulados > ANULADOS:
            raise FalloH2(CALMA, "demasiados flujos anulados")

    def _cabeceras(self, banderas, id, carga):
        if not id:
            raise FalloH2(PROTOCOLO, "HEADERS sobre el flujo 0")
        if not id % 2:
            raise FalloH2(PROTOCOLO, "HEADERS sobre un flujo par: los pares son del servidor")
        fragmento = recortar(HEADERS, banderas, carga)
        fin = bool(banderas & FIN_FLUJO)
        flujo = self.flujos.get(id)
        trailers = flujo is not None and not flujo.remoto and flujo.cabeceras
        if trailers and not fin:
            raise FalloH2(PROTOCOLO, "segundo bloque de cabeceras sin fin de flujo")
        if flujo is not None and flujo.remoto:
            flujo.malformado, flujo.por = True, FLUJO_CERRADO
        if flujo is None:
            flujo = self._abrir(id, banderas, carga)
        if not fragmento and not banderas & FIN_CABECERAS:
            self._vacia()
        bloque = Bloque(id, flujo, fragmento, fin, trailers, self.ahora + self.servidor.plazo_cabecera)
        if banderas & FIN_CABECERAS:
            self._terminar(bloque)
        else:
            self.bloque = bloque

    def _abrir(self, id, banderas, carga):
        if id in self.cerrados:
            if not self.cerrados[id]:
                raise FalloH2(FLUJO_CERRADO, "cabeceras sobre un flujo cerrado")
            flujo = Flujo(0, self.ahora)
            flujo.malformado, flujo.por = True, None
            return flujo
        if id <= self.ultimo:
            raise FalloH2(PROTOCOLO, "identificador de flujo que no avanza")
        flujo = Flujo(self.inicial, self.ahora)
        if self.apagando or len(self.flujos) + self.huerfanos >= FLUJOS:
            flujo.malformado, flujo.por = True, RECHAZADO
        else:
            self.control = 0
        if banderas & PRIORIDAD:
            desde = 1 if banderas & RELLENO else 0
            if int.from_bytes(carga[desde:desde + 4]) & MAXIMA == id:
                flujo.malformado = True
        self.ultimo = id
        self.flujos[id] = flujo
        return flujo

    def _continuacion(self, banderas, carga):
        bloque = self.bloque
        if bloque is None:
            raise FalloH2(PROTOCOLO, "CONTINUATION sin HEADERS delante")
        bloque.fragmento += carga
        if len(bloque.fragmento) > BLOQUE:
            raise FalloH2(CALMA, "bloque de cabeceras sin fin")
        if not banderas & FIN_CABECERAS:
            if not carga:
                self._vacia()
            return
        self.bloque = None
        self._terminar(bloque)

    def _terminar(self, bloque):
        campos = self.hpack.decodificar(bytes(bloque.fragmento))
        id, flujo = bloque.id, bloque.flujo
        if self.flujos.get(id) is not flujo:
            return
        if flujo.malformado:
            if flujo.por is not None:
                self._cortar(id, flujo.por)
            return
        if bloque.trailers:
            if any(not NOMBRE.fullmatch(nombre) or nombre in DE_CONEXION for nombre, _ in campos):
                self._cortar(id, PROTOCOLO)
            else:
                self._completo(id, flujo)
            return
        declarado = validar(campos)
        if declarado is False:
            self._cortar(id, PROTOCOLO)
            return
        flujo.cabeceras = True
        flujo.declarado = declarado
        flujo.peticion = peticion_de(campos, self.cliente, self.segura)
        if bloque.fin:
            self._completo(id, flujo)
        elif declarado is not None and declarado > self.servidor.tope(flujo.peticion):
            self._rehusar(id, 413)
        else:
            flujo.limite = self.ahora + self.servidor.plazo_cuerpo

    def _datos(self, banderas, id, carga):
        if not id:
            raise FalloH2(PROTOCOLO, "DATA sobre el flujo 0")
        if len(carga) > self.recepcion:
            raise FalloH2(CONTROL_DE_FLUJO, "el cliente se pasó de la ventana de la conexión")
        self.recepcion = self._reponer(0, self.recepcion - len(carga))
        fin = bool(banderas & FIN_FLUJO)
        datos = recortar(DATA, banderas, carga)
        if not carga and not fin:
            self._vacia()
        flujo = self.flujos.get(id)
        if flujo is None:
            if id > self.ultimo:
                raise FalloH2(PROTOCOLO, "DATA sobre un flujo que no ha existido")
            if not self.cerrados.get(id, False):
                self._cortar(id, FLUJO_CERRADO)
            return
        if flujo.remoto:
            self._cortar(id, FLUJO_CERRADO)
            return
        if len(carga) > flujo.entrada:
            raise FalloH2(CONTROL_DE_FLUJO, "el cliente se pasó de la ventana del flujo")
        flujo.entrada -= len(carga)
        total = len(flujo.cuerpo) + len(datos)
        if flujo.declarado is not None and total > flujo.declarado:
            self._cortar(id, PROTOCOLO)
        elif total > self.servidor.tope(flujo.peticion):
            self._rehusar(id, 413)
        elif self.guardado + len(datos) > self.servidor.en_vuelo:
            self._rehusar(id, 503)
        else:
            flujo.cuerpo += datos
            self.guardado += len(datos)
            if fin:
                self._completo(id, flujo)
            else:
                flujo.entrada = self._reponer(id, flujo.entrada)

    def _reponer(self, id, ventana):
        if ventana >= VENTANA // 2:
            return ventana
        self._poner(trama(WINDOW_UPDATE, 0, id, struct.pack(">I", VENTANA - ventana)))
        return VENTANA

    def _completo(self, id, flujo):
        flujo.remoto = True
        flujo.limite = inf
        if flujo.declarado is not None and len(flujo.cuerpo) != flujo.declarado:
            self._cortar(id, PROTOCOLO)
        elif isinstance(flujo.peticion, Rechazo):
            self._rehusar(id, flujo.peticion.estado)
        else:
            flujo.peticion.cuerpo = flujo.cuerpo
            self._atender(id, flujo)

    def _atender(self, id, flujo):
        if not self.servidor.obreros.acquire(blocking=False):
            self._cancelar(id, RECHAZADO)
            return
        flujo.atendiendo = True
        try:
            threading.Thread(target=self._obrar, args=(id, flujo.peticion, flujo.inicio),
                             daemon=True).start()
        except RuntimeError:
            self.servidor.obreros.release()
            flujo.atendiendo = False
            self._cancelar(id, RECHAZADO)

    def _obrar(self, id, peticion, inicio):
        try:
            resultado = contestar(self.servidor, peticion, inicio)
        except Exception as fallo:
            self.servidor.registro.escribir("ERROR", "cero", "{} {}: no se pudo contestar",
                                            peticion.verbo, peticion.camino, excepcion=fallo)
            resultado = None, b""
        finally:
            self.servidor.obreros.release()
        if not self.viva:
            return
        self.hechas.put((id, len(peticion.cuerpo), *resultado))
        self.avisar()

    def _contestado(self, id, bloque, cuerpo):
        flujo = self.flujos.get(id)
        if flujo is None:
            return
        flujo.atendiendo = False
        flujo.cuerpo = bytearray()
        if bloque is None:
            self._cancelar(id, INTERNO)
            return
        if cuerpo and self.retenido and self.retenido + len(cuerpo) > self.servidor.en_vuelo:
            raise FalloH2(CALMA, "las respuestas en vuelo pasan del presupuesto de la conexión")
        self._cabezas(id, bloque, not cuerpo)
        if not cuerpo:
            self._olvidar(id, False)
            return
        flujo.respuesta = memoryview(cuerpo)
        flujo.debe = min(len(cuerpo), AVANCE)
        flujo.limite = self.ahora + self.servidor.espera
        self.retenido += len(cuerpo)

    def _cabezas(self, id, bloque, fin):
        trozos = [bloque[i:i + TRAMA] for i in range(0, len(bloque), TRAMA)] or [b""]
        for i, trozo in enumerate(trozos):
            banderas = (FIN_FLUJO if fin and not i else 0) | (FIN_CABECERAS if i == len(trozos) - 1 else 0)
            self._poner(trama(CONTINUATION if i else HEADERS, banderas, id, trozo))

    def _rehusar(self, id, estado):
        flujo = self.flujos[id]
        respuesta = self.servidor._blindar(Respuesta(estado), self.segura)
        if isinstance(flujo.peticion, Peticion):
            self.servidor._observar(flujo.peticion, flujo.inicio, respuesta, False)
        self._cabezas(id, codificar(campos_h2(respuesta)), True)
        if flujo.remoto:
            self._olvidar(id, False)
        else:
            self._cancelar(id, NINGUNO)

    def _cortar(self, id, codigo):
        self._cancelar(id, codigo)
        self.cortes += 1
        if self.cortes > CORTES:
            raise FalloH2(CALMA, "demasiados flujos cortados")

    def _cancelar(self, id, codigo):
        self._poner(trama(RST_STREAM, 0, id, struct.pack(">I", codigo)))
        self._olvidar(id, True)

    def _olvidar(self, id, nuestro):
        flujo = self.flujos.pop(id, None)
        if flujo is not None:
            if flujo.respuesta is not None:
                self.retenido -= len(flujo.respuesta) - flujo.desde
            if flujo.atendiendo:
                self.huerfanos += 1
            else:
                self.guardado -= len(flujo.cuerpo)
        self.cerrados[id] = nuestro
        if len(self.cerrados) > RECUERDO:
            del self.cerrados[next(iter(self.cerrados))]

    def _repartir(self):
        while len(self.salida) < LLENO and self.ventana > 0:
            movido = False
            for id, flujo in list(self.flujos.items()):
                if flujo.respuesta is None or flujo.ventana <= 0:
                    continue
                resta = len(flujo.respuesta) - flujo.desde
                n = min(resta, flujo.ventana, self.ventana, TRAMA)
                fin = n == resta
                self._poner(trama(DATA, FIN_FLUJO if fin else 0, id,
                                  flujo.respuesta[flujo.desde:flujo.desde + n]))
                flujo.desde += n
                flujo.ventana -= n
                self.ventana -= n
                self.retenido -= n
                self.control = 0
                movido = True
                if fin:
                    self._olvidar(id, False)
                else:
                    flujo.debe -= n
                    if flujo.debe <= 0:
                        flujo.debe = min(resta - n, AVANCE)
                        flujo.limite = self.ahora + self.servidor.espera
                if len(self.salida) >= LLENO or self.ventana <= 0:
                    break
            if not movido:
                break


def contestar(servidor, peticion, inicio):
    respuesta, preparada = servidor._contestar(peticion, inicio, preparar)
    return preparada or preparar(respuesta, False)


def preparar(respuesta, sin_cuerpo):
    sin_cuerpo = sin_cuerpo or respuesta.estado in (204, 304)
    return codificar(campos_h2(respuesta)), b"" if sin_cuerpo else respuesta.cuerpo


def campos_h2(respuesta):
    campos = [(":status", str(respuesta.estado)), ("date", formatdate(usegmt=True))]
    for nombre, valor in visibles(respuesta):
        nombre = nombre.lower()
        if nombre not in DE_CONEXION:
            campos.append((nombre, valor))
    if respuesta.estado not in (204, 304):
        campos.append(("content-length", str(len(respuesta.cuerpo))))
    return campos


def valores(carga):
    ajustes = {}
    for i in range(0, len(carga), 6):
        id, valor = struct.unpack(">HI", carga[i:i + 6])
        if id == 2 and valor > 1:
            raise FalloH2(PROTOCOLO, "ENABLE_PUSH que no es 0 ni 1")
        if id == 4 and valor > MAXIMA:
            raise FalloH2(CONTROL_DE_FLUJO, "ventana inicial imposible")
        if id == 5 and not TRAMA <= valor <= 0xFFFFFF:
            raise FalloH2(PROTOCOLO, "MAX_FRAME_SIZE fuera de rango")
        ajustes[id] = valor
    return ajustes


def recortar(tipo, banderas, carga):
    desde = relleno = 0
    if banderas & RELLENO:
        if not carga:
            raise FalloH2(PROTOCOLO, "relleno declarado y carga vacía")
        relleno, desde = carga[0], 1
    if tipo == HEADERS and banderas & PRIORIDAD:
        desde += 5
    if desde + relleno > len(carga):
        raise FalloH2(PROTOCOLO, "relleno mayor que la carga")
    return carga[desde:len(carga) - relleno]


def validar(campos):
    pseudo, normal, largos, hosts = {}, False, [], 0
    for nombre, valor in campos:
        if CONTROL.search(valor) or valor != valor.strip(" \t"):
            return False
        if nombre.startswith(":"):
            if normal or nombre in pseudo or nombre not in PSEUDO:
                return False
            pseudo[nombre] = valor
            continue
        normal = True
        if not NOMBRE.fullmatch(nombre) or nombre in DE_CONEXION \
                or nombre == "te" and valor.strip(" \t") != "trailers":
            return False
        if nombre == "content-length":
            largos.append(valor)
        hosts += nombre == "host"
    if not {":method", ":scheme", ":path"} <= pseudo.keys() or not pseudo[":path"] or hosts > 1:
        return False
    if not largos:
        return None
    try:
        return contar(largos)
    except Rechazo:
        return False


def peticion_de(campos, cliente, segura=False):
    pseudo, cabeceras, galletas = {}, [], []
    for nombre, valor in campos:
        if nombre.startswith(":"):
            pseudo[nombre] = valor
        elif nombre == "cookie":
            galletas.append(valor)
        else:
            cabeceras.append((nombre, valor))
    if galletas:
        cabeceras.append(("cookie", "; ".join(galletas)))
    if ":authority" in pseudo:
        cabeceras = [par for par in cabeceras if par[0] != "host"] + [("host", pseudo[":authority"])]
    verbo, destino = pseudo[":method"], pseudo[":path"]
    try:
        if not TOKEN.fullmatch(verbo):
            raise Rechazo(400, "método mal formado")
        if verbo not in METODOS:
            raise Rechazo(501, "método no implementado")
        if not all(ANFITRION.fullmatch(valor) for nombre, valor in cabeceras if nombre == "host"):
            raise Rechazo(400, "Host mal formado")
        camino, consulta = partir_destino(verbo, destino)
    except Rechazo as rechazo:
        return rechazo
    return Peticion(verbo, destino, camino, consulta, "HTTP/2", cabeceras,
                    cliente=cliente, segura=segura)


def fichas(valor):
    return {f.strip().lower() for f in (valor or "").split(",")}


def ascenso(peticion):
    ajustes = peticion.todas("http2-settings")
    if peticion.version != "HTTP/1.1" or len(ajustes) != 1 or len(peticion.cuerpo) > VENTANA \
            or (peticion.cabecera("upgrade") or "").lower() != "h2c" \
            or not {"upgrade", "http2-settings"} <= fichas(peticion.cabecera("connection")) \
            or not BASE64URL.fullmatch(ajustes[0]) or len(ajustes[0]) % 4 == 1:
        return None
    crudo = base64.urlsafe_b64decode(ajustes[0] + "=" * (-len(ajustes[0]) % 4))
    return None if len(crudo) % 6 else crudo


def ascendida(peticion):
    quitar = DE_CONEXION | {"http2-settings"}
    cabeceras = [(n, v) for n, v in peticion.cabeceras if n not in quitar]
    return Peticion(peticion.verbo, peticion.destino, peticion.camino, peticion.consulta, "HTTP/2",
                    cabeceras, peticion.cuerpo, cliente=peticion.cliente)
