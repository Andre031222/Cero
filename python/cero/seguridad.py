import hmac
import ipaddress
import math
import secrets
import threading
import time
from urllib.parse import parse_qs

from cero.respuesta import Respuesta
from cero.ruta import trozos
from cero.sesion import CLAVE_CSRF

SEGUROS = {"GET", "HEAD", "OPTIONS", "TRACE"}
FORMULARIO = "application/x-www-form-urlencoded"


class Cabeceras:

    def __init__(self, enmarcado="DENY", csp=None, hsts="max-age=31536000; includeSubDomains"):
        self.enmarcado = enmarcado
        self.csp = csp
        self.hsts = hsts

    def para(self, segura):
        lista = [("X-Content-Type-Options", "nosniff"),
                 ("Referrer-Policy", "strict-origin-when-cross-origin"),
                 ("Permissions-Policy", "camera=(), microphone=(), geolocation=()")]
        if self.enmarcado:
            lista.append(("X-Frame-Options", self.enmarcado))
        if segura and self.hsts:
            lista.append(("Strict-Transport-Security", self.hsts))
        if self.csp:
            lista.append(("Content-Security-Policy", self.csp))
        return lista


def anadir(respuesta, extra):
    lista = list(respuesta.cabeceras)
    for nombre, valor in extra:
        puesta = next((i for i, (n, _) in enumerate(lista) if n.lower() == nombre.lower()), None)
        if puesta is None:
            lista.append((nombre, valor))
        elif nombre.lower() == "vary":
            lista[puesta] = (lista[puesta][0], f"{lista[puesta][1]}, {valor}")
    return Respuesta(respuesta.estado, lista, respuesta.cuerpo)


class Cors:

    def __init__(self, origenes, *, credenciales=False,
                 metodos=("GET", "HEAD", "POST", "PUT", "PATCH", "DELETE"),
                 cabeceras=("Content-Type", "X-CSRF-Token"), max_age=600):
        self.origenes = {origenes} if isinstance(origenes, str) else set(origenes)
        self.todos = "*" in self.origenes
        if credenciales and self.todos:
            raise ValueError("CORS con credenciales necesita una lista de orígenes, no el comodín")
        self.credenciales = credenciales
        self.metodos = list(metodos)
        self.cabeceras = list(cabeceras)
        self.max_age = max_age

    def admite(self, metodo, cabeceras):
        pedidas = {c.strip().lower() for c in (cabeceras or "").split(",") if c.strip()}
        return metodo in self.metodos and pedidas <= {c.lower() for c in self.cabeceras}

    def decidir(self, verbo, origen, metodo_pedido, cabeceras_pedidas=None):
        extra = [("Vary", "Origin")]
        preflight = verbo == "OPTIONS" and origen is not None and metodo_pedido is not None
        if origen is None:
            return None, extra
        if not (self.todos or origen in self.origenes):
            return (403 if preflight else None), extra
        if preflight and not self.admite(metodo_pedido, cabeceras_pedidas):
            return 403, extra
        extra.append(("Access-Control-Allow-Origin", "*" if self.todos else origen))
        if self.credenciales:
            extra.append(("Access-Control-Allow-Credentials", "true"))
        if not preflight:
            return None, extra
        extra += [("Access-Control-Allow-Methods", ", ".join(self.metodos)),
                  ("Access-Control-Allow-Headers", ", ".join(self.cabeceras)),
                  ("Access-Control-Max-Age", str(self.max_age))]
        return 204, extra


class Csrf:

    def __init__(self, exentas=()):
        self.exentas = [trozos(e) for e in exentas]
        if not all(self.exentas):
            raise ValueError("eximir la raíz eximiría todos los caminos")

    def exenta(self, camino):
        partes = trozos(camino)
        return any(partes[:len(e)] == e for e in self.exentas)

    def admite(self, peticion):
        if peticion.verbo in SEGUROS or self.exenta(peticion.camino):
            return True
        sesion = peticion.sesion()
        esperado = sesion.leer(CLAVE_CSRF) if sesion else None
        dado = peticion.cabecera("x-csrf-token") or _campo(peticion, "_csrf")
        if esperado is None or dado is None:
            return False
        return hmac.compare_digest(esperado.encode(), dado.encode())


def _campo(peticion, nombre):
    tipo = (peticion.cabecera("content-type") or "").split(";")[0].strip().lower()
    if tipo != FORMULARIO:
        return None
    try:
        campos = parse_qs(peticion.cuerpo.decode("utf-8", "replace"), max_num_fields=1000)
    except ValueError:
        return None
    valores = campos.get(nombre, [])
    return valores[0] if len(valores) == 1 else None


def token_csrf(sesion):
    token = sesion.leer(CLAVE_CSRF)
    if token is None:
        token = secrets.token_urlsafe(32)
        sesion.poner(CLAVE_CSRF, token)
    return token


class Limitador:

    def __init__(self, cupo, ventana, maximo=100_000):
        self.cupo = cupo
        self.ventana = ventana
        self.maximo = maximo
        self.cuentas = {}
        self.candado = threading.Lock()
        self.barrido = time.monotonic()

    def pedir(self, cliente):
        cliente = clave_de_cliente(cliente)
        ahora = time.monotonic()
        with self.candado:
            if ahora - self.barrido > self.ventana:
                self.cuentas = {k: c for k, c in self.cuentas.items()
                                if ahora - c[1] <= self.ventana}
                self.barrido = ahora
            cuenta = self.cuentas.get(cliente)
            if cuenta is None or ahora - cuenta[1] > self.ventana:
                self.cuentas.pop(cliente, None)
                while len(self.cuentas) >= self.maximo:
                    del self.cuentas[next(iter(self.cuentas))]
                cuenta = self.cuentas[cliente] = [0, ahora]
            cuenta[0] += 1
            usadas, desde = cuenta
        cabeceras = [("X-RateLimit-Limit", str(self.cupo)),
                     ("X-RateLimit-Remaining", str(max(self.cupo - usadas, 0)))]
        if usadas <= self.cupo:
            return True, cabeceras
        espera = max(math.ceil(desde + self.ventana - ahora), 1)
        return False, [*cabeceras, ("Retry-After", str(espera))]


def clave_de_cliente(cliente):
    try:
        direccion = ipaddress.ip_address(cliente)
    except ValueError:
        return cliente
    if direccion.version == 6 and direccion.ipv4_mapped is not None:
        return str(direccion.ipv4_mapped)
    if direccion.version == 6:
        return str(ipaddress.ip_network(f"{direccion}/64", strict=False))
    return str(direccion)
