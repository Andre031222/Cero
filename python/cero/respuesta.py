import re
from dataclasses import asdict, dataclass, field, is_dataclass
from email.utils import formatdate
from http import HTTPStatus
from json import dumps
from urllib.parse import quote


@dataclass
class Respuesta:
    estado: int
    cabeceras: list = field(default_factory=list)
    cuerpo: bytes = b""


def texto(estado, contenido, cabeceras=()):
    return Respuesta(estado, [("Content-Type", "text/plain; charset=utf-8"), *cabeceras],
                     contenido.encode())


def error_interno(peticion):
    return texto(500, f"error interno en {peticion.verbo} {peticion.camino}")


def json(valor, estado=200):
    cuerpo = dumps(valor, ensure_ascii=False, separators=(",", ":"), allow_nan=False).encode()
    return Respuesta(estado, [("Content-Type", "application/json")], cuerpo)


TOKEN = re.compile(r"[!#$%&'*+\-.^_`|~0-9A-Za-z]+")
VISIBLES = "".join(map(chr, range(0x21, 0x7f)))


def redirigir(destino, estado=302):
    return Respuesta(estado, [("Location", quote(destino, safe=VISIBLES))])


def _nombres(nombre):
    base = nombre.replace("\\", "/").rsplit("/", 1)[-1]
    limpio = "".join(c if c.isascii() and (c.isalnum() or c in "._- ") else "_" for c in base)
    return limpio.strip(" ._") or "descarga", "".join(c for c in base if c.isprintable())


def descarga(datos, nombre, tipo="application/octet-stream"):
    seguro, base = _nombres(nombre)
    disposicion = f'attachment; filename="{seguro}"'
    if not base.isascii():
        disposicion += f"; filename*=UTF-8''{quote(base, safe='')}"
    return Respuesta(200, [("Content-Type", tipo), ("Content-Disposition", disposicion)], bytes(datos))


def como_respuesta(valor):
    if isinstance(valor, Respuesta):
        return valor
    if valor is None:
        return Respuesta(204)
    if isinstance(valor, str):
        return texto(200, valor)
    if isinstance(valor, (bytes, bytearray)):
        return Respuesta(200, [("Content-Type", "application/octet-stream")], bytes(valor))
    if isinstance(valor, (dict, list)):
        return json(valor)
    if is_dataclass(valor) and not isinstance(valor, type):
        return json(asdict(valor))
    raise TypeError(f"una acción no puede devolver {type(valor).__name__}")


ENCUADRE = {"content-length", "transfer-encoding", "connection"}


def visibles(respuesta):
    for nombre, valor in respuesta.cabeceras:
        if not TOKEN.fullmatch(nombre):
            raise ValueError(f"nombre de cabecera de respuesta mal formado: {nombre!r}")
        if any(c in str(valor) for c in "\r\n\0"):
            raise ValueError(f"cabecera de respuesta con un salto de línea: {nombre!r}")
        if nombre.lower() not in ENCUADRE:
            yield nombre, valor


def comprobar(respuesta):
    if not isinstance(respuesta.estado, int) or not 200 <= respuesta.estado <= 599:
        raise ValueError(f"estado de respuesta imposible: {respuesta.estado!r}")
    if not isinstance(respuesta.cuerpo, (bytes, bytearray, memoryview)):
        raise TypeError(f"el cuerpo son bytes, no {type(respuesta.cuerpo).__name__}")


def serializar(respuesta, sin_cuerpo=False, conexion=None):
    try:
        frase = HTTPStatus(respuesta.estado).phrase
    except ValueError:
        frase = ""
    lineas = [f"HTTP/1.1 {respuesta.estado} {frase}", f"Date: {formatdate(usegmt=True)}"]
    lineas += [f"{nombre}: {valor}" for nombre, valor in visibles(respuesta)]
    lleva_cuerpo = respuesta.estado not in (204, 304)
    if lleva_cuerpo:
        lineas.append(f"Content-Length: {len(respuesta.cuerpo)}")
    if conexion:
        lineas.append(f"Connection: {conexion}")
    cabeza = ("\r\n".join(lineas) + "\r\n\r\n").encode("latin-1")
    return cabeza + respuesta.cuerpo if lleva_cuerpo and not sin_cuerpo else cabeza


def comprobar_envio(respuesta):
    comprobar(respuesta)
    serializar(respuesta, sin_cuerpo=True)
