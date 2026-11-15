import dataclasses
import inspect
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
    if not DECIMAL.fullmatch(texto):
        raise ValueError(texto)
    return float(texto)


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


def _estructura(tipo, datos, ruta="el cuerpo"):
    if not isinstance(datos, dict):
        raise Rechazo(400, f"{ruta} debe ser un objeto")
    pistas = typing.get_type_hints(tipo)
    valores = {}
    for campo in dataclasses.fields(tipo):
        if campo.name not in datos:
            continue
        valor, esperado = datos[campo.name], _sin_none(pistas.get(campo.name))
        if dataclasses.is_dataclass(esperado):
            valor = _estructura(esperado, valor, campo.name)
        elif esperado in NOMBRES and valor is not None and not _es(valor, esperado):
            raise Rechazo(400, f"{campo.name} debe ser {NOMBRES[esperado]}")
        valores[campo.name] = valor
    try:
        return tipo(**valores)
    except TypeError as fallo:
        raise Rechazo(400, f"a {ruta} le faltan campos obligatorios") from fallo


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
        return lambda peticion, consulta: _estructura(tipo, peticion.json())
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
