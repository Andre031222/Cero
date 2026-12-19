import hashlib
import heapq
import hmac
import re
import threading
import time

from cero.peticion import Rechazo
from cero.respuesta import Respuesta, como_respuesta, comprobar, texto
from cero.sesion import id_de_cookie

TOLERANCIA = 300
TOPE_AVISO = 1 << 20
SECRETO_MINIMO = 16
CIFRAS = re.compile(r"[0-9]{1,15}")
HEX = re.compile(r"[0-9a-f]{64}")
CLAVE = re.compile(r"[A-Za-z0-9\-_.:]{1,255}")
RETENCION = 24 * 60 * 60
MAXIMO_CLAVES = 100_000
OCTETOS_CLAVES = 64 << 20
TOPE_GUARDADA = 1 << 20
ESPERA_LLENO = "60"
ESCRITURAS = {"POST", "PATCH"}
NO_CABE = "no cabe"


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
        self.vistos = set()
        self.en_curso = set()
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
                self.vistos.discard(heapq.heappop(self.vencen)[1])
            if visto in self.vistos:
                return Respuesta(200)
            if visto in self.en_curso:
                return texto(409, "el mismo aviso sigue en curso")
            self.en_curso.add(visto)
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
            self.en_curso.discard(visto)
            if bien:
                self.vistos.add(visto)
                heapq.heappush(self.vencen, (visto[0] + self.tolerancia, visto))


class Lleno(Exception):
    pass


class Claves:

    def __init__(self, retencion=RETENCION, maximo=MAXIMO_CLAVES, octetos=OCTETOS_CLAVES):
        self.retencion = retencion
        self.maximo = maximo
        self.octetos = octetos
        self.usados = 0
        self.entradas = {}
        self.cerrojo = threading.Lock()

    def _purgar(self, ahora):
        while self.entradas:
            clave, (vence, _, _) = next(iter(self.entradas.items()))
            if vence > ahora:
                return
            self._quitar(clave)

    def _quitar(self, clave):
        _, _, guardada = self.entradas.pop(clave)
        self.usados -= _peso(guardada)

    def reservar(self, clave, huella):
        ahora = time.time()
        with self.cerrojo:
            self._purgar(ahora)
            previa = self.entradas.get(clave)
            if previa is not None:
                return previa[1], previa[2]
            if len(self.entradas) >= self.maximo or self.usados + TOPE_GUARDADA > self.octetos:
                raise Lleno()
            self.entradas[clave] = (ahora + self.retencion, huella, None)
            self.usados += TOPE_GUARDADA
            return None

    def guardar(self, clave, huella, respuesta):
        peso = _peso(respuesta)
        with self.cerrojo:
            if clave in self.entradas:
                self._quitar(clave)
            cabe = self.usados + peso <= self.octetos
            self.entradas[clave] = (time.time() + self.retencion, huella, respuesta if cabe else NO_CABE)
            self.usados += peso if cabe else 0
            return cabe

    def liberar(self, clave):
        with self.cerrojo:
            if clave in self.entradas:
                self._quitar(clave)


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

    def atender(self, peticion, accion):
        valores = peticion.todas("idempotency-key")
        if peticion.verbo not in ESCRITURAS or not valores:
            return como_respuesta(accion(peticion))
        identidad = _resumen((peticion.cabecera("authorization") or "").encode("latin-1", "replace"),
                             (id_de_cookie(peticion.todas("cookie")) or "").encode())
        llave = identidad + ":" + _clave(valores)
        huella = _resumen(peticion.verbo.encode(), (peticion.camino + "?" + peticion.consulta).encode(),
                          bytes(peticion.cuerpo))
        try:
            previa = self.almacen.reservar(llave, huella)
        except Lleno:
            return texto(503, "demasiadas claves de idempotencia", [("Retry-After", ESPERA_LLENO)])
        if previa is not None:
            return self._repetir(huella, *previa)
        try:
            valor = accion(peticion)
        except Rechazo as rechazo:
            if rechazo.estado >= 500:
                self.almacen.liberar(llave)
                raise
            valor = texto(rechazo.estado, rechazo.motivo)
        except BaseException:
            self.almacen.liberar(llave)
            raise
        try:
            respuesta = como_respuesta(valor)
            comprobar(respuesta)
        except BaseException:
            self.almacen.guardar(llave, huella, NO_CABE)
            raise
        guardada = Respuesta(respuesta.estado, [(n, v) for n, v in respuesta.cabeceras
                                                if n.lower() != "set-cookie"], bytes(respuesta.cuerpo))
        if respuesta.estado >= 500:
            self.almacen.liberar(llave)
        elif len(guardada.cuerpo) > TOPE_GUARDADA or not self.almacen.guardar(llave, huella, guardada):
            self.almacen.guardar(llave, huella, NO_CABE)
            self.registro.escribir("AVISO", "cero", "{} {}: la respuesta no cabe en el almacén de "
                                   "idempotencia y no se guarda", peticion.verbo, peticion.camino)
        return respuesta

    def _repetir(self, huella, previa, guardada):
        if previa != huella:
            return texto(422, "la Idempotency-Key ya se usó con otra petición")
        if guardada is None:
            return texto(409, "la petición con esta Idempotency-Key sigue en curso")
        if guardada == NO_CABE:
            return texto(409, "la primera respuesta con esta Idempotency-Key no se pudo guardar")
        return Respuesta(guardada.estado, [*guardada.cabeceras, ("Idempotent-Replayed", "true")],
                         guardada.cuerpo)
