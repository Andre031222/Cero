import hashlib
import heapq
import hmac
import re
import secrets
import threading
import time
from collections import deque
from contextlib import contextmanager

from cero.peticion import Rechazo
from cero.respuesta import Respuesta, como_respuesta, comprobar, error_interno, serializar, texto
from cero.sesion import id_de_cookie

TOLERANCIA = 300
TOPE_AVISO = 1 << 20
SECRETO_MINIMO = 16
CIFRAS = re.compile(r"[0-9]{1,15}")
HEX = re.compile(r"[0-9a-f]{64}")
CLAVE = re.compile(r"[A-Za-z0-9\-_.:]{1,255}")
RETENCION = 24 * 60 * 60
MAXIMO_CLAVES = 100_000
OCTETOS_CLAVES = 256 << 20
TOPE_GUARDADA = 64 << 10
ESPERA_LLENO = "60"
ESCRITURAS = {"POST", "PATCH"}
NO_CABE = "no cabe"
FALLO_ALMACEN = "el almacén de idempotencia falló"


def _firma_mala():
    return texto(401, "firma inválida", [("WWW-Authenticate", "Firma")])


def _leer_firma(valores):
    if len(valores) != 1:
        raise Rechazo(400, "hace falta una cabecera de firma")
    t, firmas = None, []
    for parte in valores[0].split(","):
        nombre, igual, dato = parte.strip(" \t").partition("=")
        if not igual or (nombre == "t" and (t is not None or not CIFRAS.fullmatch(dato))):
            raise Rechazo(400, "cabecera de firma ilegible")
        if nombre == "t":
            t = int(dato)
        elif nombre == "v1":
            firmas.append(bytes.fromhex(dato) if HEX.fullmatch(dato) else b"")
    if t is None or not firmas:
        raise Rechazo(400, "cabecera de firma ilegible")
    return t, firmas


class Aviso:

    def __init__(self, secreto, accion, cabecera="Firma", tolerancia=TOLERANCIA, tope=TOPE_AVISO):
        secreto = secreto.encode() if isinstance(secreto, str) else bytes(secreto)
        if len(secreto) < SECRETO_MINIMO:
            raise ValueError(f"el secreto de un aviso tiene que tener al menos {SECRETO_MINIMO} octetos")
        if not tolerancia > 0 or not tope > 0:
            raise ValueError("la tolerancia y el tope de un aviso tienen que ser mayores que 0")
        self._secreto = secreto
        self.accion = accion
        self.cabecera = cabecera
        self.tolerancia = tolerancia
        self.tope = tope
        self.vistos = {}
        self.vencen = []
        self.cerrojo = threading.Lock()

    def __call__(self, peticion):
        if len(peticion.cuerpo) > self.tope:
            raise Rechazo(413, "el aviso es demasiado grande")
        t, firmas = _leer_firma(peticion.todas(self.cabecera))
        ahora = time.time()
        if abs(ahora - t) > self.tolerancia:
            return _firma_mala()
        esperada = hmac.digest(self._secreto, str(t).encode() + b"." + bytes(peticion.cuerpo), "sha256")
        if not any([hmac.compare_digest(esperada, firma) for firma in firmas]):
            return _firma_mala()
        peticion.json()
        visto = (t, hashlib.sha256(peticion.cuerpo).digest())
        with self.cerrojo:
            while self.vencen and self.vencen[0][0] < ahora:
                vencido = heapq.heappop(self.vencen)[1]
                if self.vistos.get(vencido):
                    del self.vistos[vencido]
            if visto in self.vistos:
                return Respuesta(200) if self.vistos[visto] else texto(409, "el mismo aviso sigue en curso")
            self.vistos[visto] = False
        try:
            respuesta = como_respuesta(self.accion(peticion))
            comprobar(respuesta)
        except BaseException:
            self._terminar(visto, False)
            raise
        self._terminar(visto, 200 <= respuesta.estado < 300)
        return respuesta

    def _terminar(self, visto, bien):
        with self.cerrojo:
            if bien:
                self.vistos[visto] = True
                heapq.heappush(self.vencen, (visto[0] + self.tolerancia, visto))
            else:
                del self.vistos[visto]


class Lleno(Exception):
    pass


class Claves:

    def __init__(self, retencion=RETENCION, maximo=MAXIMO_CLAVES, octetos=OCTETOS_CLAVES):
        self.retencion = retencion
        self.maximo = maximo
        self.octetos = octetos
        self.usados = 0
        self.entradas = {}
        self.vencen = deque()
        self.cerrojo = threading.Lock()

    def reservar(self, clave, huella, ficha):
        ahora = time.time()
        with self.cerrojo:
            while self.vencen and self.vencen[0][0] <= ahora:
                self.usados -= _peso(self.entradas.pop(self.vencen.popleft()[1])[2])
            previa = self.entradas.get(clave)
            if previa is not None:
                return previa[1:]
            if len(self.entradas) >= self.maximo or self.usados + TOPE_GUARDADA > self.octetos:
                raise Lleno()
            self.entradas[clave] = (ficha, huella, None)
            self.usados += TOPE_GUARDADA
            return None

    def guardar(self, clave, ficha, respuesta):
        with self.cerrojo:
            duena, huella, guardada = self.entradas.get(clave, (None, None, None))
            if duena == ficha and guardada is None:
                self.entradas[clave] = (ficha, huella, respuesta)
                self.usados += _peso(respuesta) - TOPE_GUARDADA
                self.vencen.append((time.time() + self.retencion, clave))


def _peso(respuesta):
    if respuesta is None:
        return TOPE_GUARDADA
    if respuesta == NO_CABE:
        return 0
    return len(respuesta.cuerpo) + sum(len(n) + len(str(v)) for n, v in respuesta.cabeceras)


def _clave(valores):
    if len(valores) != 1:
        raise Rechazo(400, "Idempotency-Key repetida")
    clave = valores[0]
    if len(clave) >= 2 and clave[0] == clave[-1] == '"':
        clave = clave[1:-1]
    if not CLAVE.fullmatch(clave):
        raise Rechazo(400, "Idempotency-Key inválida")
    return clave


def _resumen(*partes):
    sha = hashlib.sha256()
    for parte in partes:
        sha.update(hashlib.sha256(parte).digest())
    return sha.hexdigest()


class Idempotencia:

    def __init__(self, almacen, registro):
        self.almacen = almacen
        self.registro = registro

    def atender(self, correr, peticion):
        valores = peticion.todas("idempotency-key")
        if peticion.verbo not in ESCRITURAS or not valores:
            return correr(peticion)
        identidad = _resumen((peticion.cabecera("authorization") or "").encode("latin-1", "replace"),
                             (id_de_cookie(peticion.todas("cookie")) or "").encode())
        llave = identidad + ":" + _clave(valores)
        huella = _resumen(peticion.verbo.encode(), (peticion.camino + "?" + peticion.consulta).encode(),
                          bytes(peticion.cuerpo))
        ficha = secrets.token_hex(16)
        try:
            previa = self.almacen.reservar(llave, huella, ficha)
        except Lleno:
            return texto(503, "demasiadas claves de idempotencia", [("Retry-After", ESPERA_LLENO)])
        except Exception as fallo:
            self._anotar(peticion, FALLO_ALMACEN, fallo)
            return texto(503, "el almacén de idempotencia no responde", [("Retry-After", ESPERA_LLENO)])
        if previa is not None:
            return self._repetir(huella, *previa)
        with self._latido(peticion, llave, ficha):
            try:
                respuesta = correr(peticion)
            except BaseException:
                self._guardar(peticion, llave, ficha, error_interno(peticion))
                raise
            try:
                comprobar(respuesta)
                serializar(respuesta, sin_cuerpo=True)
            except Exception as fallo:
                self._anotar(peticion, "respuesta imposible de enviar", fallo)
                respuesta = error_interno(peticion)
            self._guardar(peticion, llave, ficha, respuesta)
            return respuesta

    def _guardar(self, peticion, llave, ficha, respuesta):
        guardada = Respuesta(respuesta.estado, [(n, v) for n, v in respuesta.cabeceras
                                                if n.lower() != "set-cookie"], respuesta.cuerpo)
        if _peso(guardada) > TOPE_GUARDADA:
            self.registro.escribir("AVISO", "cero", "{} {}: la respuesta no cabe en el almacén de "
                                   "idempotencia y no se guarda", peticion.verbo, peticion.camino)
            guardada = NO_CABE
        else:
            guardada.cuerpo = bytes(guardada.cuerpo)
        self._tocar(peticion, self.almacen.guardar, llave, ficha, guardada)

    @contextmanager
    def _latido(self, peticion, llave, ficha):
        arriendo = getattr(self.almacen, "arriendo", None)
        parar = threading.Event()
        if arriendo:
            threading.Thread(target=self._latir, args=(peticion, llave, ficha, arriendo / 2, parar),
                             daemon=True).start()
        try:
            yield
        finally:
            parar.set()

    def _latir(self, peticion, llave, ficha, pausa, parar):
        while not parar.wait(pausa):
            self._tocar(peticion, self.almacen.renovar, llave, ficha)

    def _tocar(self, peticion, metodo, *argumentos):
        try:
            metodo(*argumentos)
        except Exception as fallo:
            self._anotar(peticion, FALLO_ALMACEN, fallo)

    def _anotar(self, peticion, motivo, fallo):
        self.registro.escribir("ERROR", "cero", "{} {}: {}", peticion.verbo, peticion.camino, motivo,
                               excepcion=fallo)

    def _repetir(self, huella, previa, guardada):
        if previa != huella:
            return texto(422, "la Idempotency-Key ya se usó con otra petición")
        if guardada is None:
            return texto(409, "la petición con esta Idempotency-Key sigue en curso")
        if guardada == NO_CABE:
            return texto(409, "la primera respuesta con esta Idempotency-Key no se pudo guardar")
        return Respuesta(guardada.estado, [*guardada.cabeceras, ("Idempotent-Replayed", "true")],
                         guardada.cuerpo)
