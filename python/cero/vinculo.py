import dataclasses
import inspect
import math
import re
import types
import typing
from urllib.parse import parse_qs

from cero.peticion import Peticion, Rechazo
from cero.validacion import NOMBRES, _es

ENTERO = re.compile(r"[+-]?[0-9]{1,18}")
DECIMAL = re.compile(r"[+-]?([0-9]{1,300}(\.[0-9]{0,300})?|\.[0-9]{1,300})([eE][+-]?[0-9]{1,3})?")
VERDADES = {"true": True, "1": True, "false": False, "0": False}


class Cabecera:

    def __init__(self, nombre):
        self.nombre = nombre.lower()


def _entero(texto):
    if not ENTERO.fullmatch(texto):
        raise ValueError(texto)
    return int(texto)


def _decimal(texto):
    if not DECIMAL.fullmatch(texto) or not math.isfinite(valor := float(texto)):
        raise ValueError(texto)
    return valor


CONVERSORES = {str: str, int: _entero, float: _decimal, bool: lambda t: VERDADES[t.lower()]}


def _sin_none(tipo):
    if typing.get_origin(tipo) in (typing.Union, types.UnionType):
        resto = [t for t in typing.get_args(tipo) if t is not type(None)]
        if len(resto) == 1:
            return resto[0]
    return tipo


def _convertir(nombre, tipo, texto):
    try:
        return CONVERSORES[tipo](texto)
    except (ValueError, KeyError) as fallo:
        raise Rechazo(400, f"{nombre} debe ser {NOMBRES[tipo]}") from fallo


def _sitio(ruta, nombre):
    return nombre if ruta == "el cuerpo" else f"{ruta}.{nombre}"


def _comprobador(tipo, vistos):
    opcional = typing.get_origin(tipo) in (typing.Union, types.UnionType)
    if opcional:
        resto = [t for t in typing.get_args(tipo) if t is not type(None)]
        if len(resto) != 1 or len(resto) == len(typing.get_args(tipo)):
            raise TypeError(f"no se sabe comprobar {tipo!r}")
        tipo = resto[0]
    base = _base(tipo, vistos)

    def comprobar(valor, ruta):
        if valor is not None:
            return base(valor, ruta)
        if opcional:
            return None
        raise Rechazo(400, f"{ruta} no puede ser null")
    return comprobar


def _de_tipo(tipo):
    def comprobar(valor, ruta):
        if not _es(valor, tipo):
            raise Rechazo(400, f"{ruta} debe ser {NOMBRES[tipo]}")
        return float(valor) if tipo is float else valor
    return comprobar


def _cuerpo(comprobar):
    def leer(peticion, consulta):
        datos = peticion.json()
        try:
            return comprobar(datos, "el cuerpo")
        except RecursionError as fallo:
            raise Rechazo(400, "el cuerpo anida demasiado") from fallo
    return leer


def _base(tipo, vistos):
    if tipo in NOMBRES:
        return _de_tipo(tipo)
    origen, argumentos = typing.get_origin(tipo), typing.get_args(tipo)
    if origen is list and len(argumentos) == 1:
        lista, elemento = _de_tipo(list), _comprobador(argumentos[0], vistos)
        return lambda valor, ruta: [elemento(v, f"{ruta}[{i}]")
                                    for i, v in enumerate(lista(valor, ruta))]
    if origen is dict and len(argumentos) == 2 and argumentos[0] is str:
        objeto, elemento = _de_tipo(dict), _comprobador(argumentos[1], vistos)
        return lambda valor, ruta: {k: elemento(v, _sitio(ruta, k))
                                    for k, v in objeto(valor, ruta).items()}
    if dataclasses.is_dataclass(tipo) and isinstance(tipo, type):
        return _clase(tipo, vistos)
    raise TypeError(f"no se sabe comprobar {tipo!r}")


def _clase(tipo, vistos):
    if tipo in vistos:
        return lambda valor, ruta: vistos[tipo](valor, ruta)
    vistos[tipo] = None
    pistas = typing.get_type_hints(tipo)
    campos = [(c.name, c.init, _comprobador(pistas[c.name], vistos) if c.init else None,
               c.default is dataclasses.MISSING and c.default_factory is dataclasses.MISSING)
              for c in dataclasses.fields(tipo)]

    def comprobar(valor, ruta):
        if not isinstance(valor, dict):
            raise Rechazo(400, f"{ruta} debe ser un objeto")
        valores = {}
        for nombre, init, campo, requerido in campos:
            sitio = _sitio(ruta, nombre)
            if nombre not in valor:
                if init and requerido:
                    raise Rechazo(400, f"falta {sitio}")
                continue
            if not init:
                raise Rechazo(400, f"{sitio} no se puede fijar")
            valores[nombre] = campo(valor[nombre], sitio)
        try:
            return tipo(**valores)
        except (TypeError, ValueError) as fallo:
            raise Rechazo(400, f"{ruta} no es válido") from fallo
    vistos[tipo] = comprobar
    return comprobar


def _paso(parametro):
    nombre, defecto = parametro.name, parametro.default
    if parametro.kind not in (parametro.POSITIONAL_OR_KEYWORD, parametro.KEYWORD_ONLY):
        raise TypeError(f"no se puede vincular {nombre}: tiene que poder pasarse por nombre")
    tipo = _sin_none(parametro.annotation)
    if tipo is Peticion or (tipo is inspect.Parameter.empty and nombre == "peticion"):
        return lambda peticion, consulta: peticion
    if tipo is inspect.Parameter.empty:
        tipo = str
    if isinstance(defecto, Cabecera):
        if tipo not in CONVERSORES:
            raise TypeError(f"la cabecera {nombre} no puede ser {tipo!r}")
        def cabecera(peticion, consulta):
            valor = peticion.cabecera(defecto.nombre)
            return None if valor is None else _convertir(nombre, tipo, valor)
        return cabecera
    if dataclasses.is_dataclass(tipo):
        return _cuerpo(_comprobador(parametro.annotation, {}))
    if tipo not in CONVERSORES:
        raise TypeError(f"no se puede vincular {nombre}: {tipo!r}")
    ausente = None if defecto is inspect.Parameter.empty else defecto

    def valor(peticion, consulta):
        if nombre in peticion.variables:
            return _convertir(nombre, tipo, peticion.variables[nombre])
        if nombre in consulta:
            return _convertir(nombre, tipo, consulta[nombre][0])
        return ausente
    return valor


def vincular(funcion):
    pasos = [(p.name, _paso(p)) for p in inspect.signature(funcion, eval_str=True).parameters.values()]

    def accion(peticion):
        try:
            consulta = parse_qs(peticion.consulta, keep_blank_values=True, max_num_fields=100)
        except ValueError as fallo:
            raise Rechazo(400, "la consulta tiene demasiados campos") from fallo
        return funcion(**{nombre: sacar(peticion, consulta) for nombre, sacar in pasos})
    return accion
