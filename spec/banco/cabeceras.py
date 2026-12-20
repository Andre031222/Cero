#!/usr/bin/env python3

from __future__ import annotations

import os
import random
import socket
import subprocess
import sys

from ataques import AZAR, espera_escucha, libre
from limite import camino_al_azar, pedir

METODOS = ("GET", "POST", "PUT", "PATCH", "DELETE", "OPTIONS")


def pedir_crudo(puerto: int, crudo: bytes) -> tuple[int, dict[str, str]]:
    with socket.create_connection(("127.0.0.1", puerto), timeout=5) as s:
        s.sendall(crudo)
        datos = bytearray()
        while trozo := s.recv(65536):
            datos.extend(trozo)
    cabeza = bytes(datos).split(b"\r\n\r\n", 1)[0].decode("latin-1")
    lineas = cabeza.split("\r\n")
    estado = int(lineas[0].split(" ", 2)[1])
    cabeceras: dict[str, str] = {}
    for linea in lineas[1:]:
        if ":" in linea:
            k, v = linea.split(":", 1)
            cabeceras[k.strip().lower()] = v.strip()
    return estado, cabeceras


def seg_001(puerto: int) -> tuple[bool, str]:
    fijos = [
        ("GET", "/", b""),
        ("GET", "/nada", b""),
        ("OPTIONS", "*", b""),
    ]
    for metodo, destino, extra in fijos:
        estado, cab = pedir(puerto, metodo, destino, extra)
        if cab.get("x-content-type-options", "").lower() != "nosniff":
            return False, f"{metodo} {destino} ({estado}) sin nosniff: {cab.get('x-content-type-options')!r}"
    estado, cab = pedir_crudo(puerto, b"GET / HTTP/1.1\r\nConnection: close\r\n\r\n")
    if estado != 400 or cab.get("x-content-type-options", "").lower() != "nosniff":
        return False, f"400 del parser ({estado}) sin nosniff: {cab.get('x-content-type-options')!r}"
    azar = random.Random(20261219)
    for _ in range(AZAR):
        metodo = azar.choice(METODOS)
        destino = camino_al_azar(azar)
        extra = b"Content-Length: 0\r\n" if metodo in ("POST", "PUT", "PATCH", "DELETE") else b""
        estado, cab = pedir(puerto, metodo, destino, extra)
        if cab.get("x-content-type-options", "").lower() != "nosniff":
            return False, f"{metodo} {destino} ({estado}) sin nosniff: {cab.get('x-content-type-options')!r}"
    return True, f"200, 404, OPTIONS *, 400 del parser y {AZAR} al azar llevan nosniff"


def seg_002(puerto: int) -> tuple[bool, str]:
    _, cab = pedir(puerto, "GET", "/")
    valor = cab.get("x-frame-options", "")
    ok = valor.upper() in ("DENY", "SAMEORIGIN")
    return ok, f"X-Frame-Options: {valor!r}"


def seg_003(puerto: int) -> tuple[bool, str]:
    _, cab = pedir(puerto, "GET", "/")
    valor = cab.get("referrer-policy", "")
    return bool(valor), f"Referrer-Policy: {valor!r}"


def seg_004(puerto: int) -> tuple[bool, str]:
    _, cab = pedir(puerto, "GET", "/")
    politica = cab.get("permissions-policy", "")
    faltan = [p for p in ("camera=()", "microphone=()", "geolocation=()") if p not in politica]
    return not faltan, f"Permissions-Policy: {politica!r}" + (f" (faltan {faltan})" if faltan else "")


def seg_005(puerto: int) -> tuple[bool, str]:
    _, cab = pedir(puerto, "GET", "/")
    valor = cab.get("strict-transport-security")
    return valor is None, f"sin TLS Strict-Transport-Security={valor!r}"


def seg_006(puerto: int) -> tuple[bool, str]:
    _, cab = pedir(puerto, "GET", "/")
    valor = cab.get("content-security-policy")
    return valor is None, f"sin CSP declarada Content-Security-Policy={valor!r}"


VECTORES = [
    ("SEG-001", "toda respuesta lleva X-Content-Type-Options: nosniff", seg_001),
    ("SEG-002", "impide el enmarcado por defecto", seg_002),
    ("SEG-003", "declara una política de referente", seg_003),
    ("SEG-004", "deniega cámara, micrófono y ubicación", seg_004),
    ("SEG-005", "sin TLS no envía HSTS", seg_005),
    ("SEG-006", "sin CSP declarada no inventa una", seg_006),
]


def main() -> int:
    orden = sys.argv[1:]
    if not orden:
        print("uso: cabeceras.py <orden que arranca el servidor de conformidad>; ver spec/banco/LEEME.md")
        return 2
    puerto = libre()
    proceso = subprocess.Popen(
        orden + [str(puerto), "1000"],
        env=dict(os.environ),
        stdout=subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
    )
    fallos = 0
    try:
        if not espera_escucha(proceso, puerto):
            print(f"el servidor no llegó a escuchar en :{puerto}")
            return 1
        for req, desc, vector in VECTORES:
            try:
                ok, detalle = vector(puerto)
            except (OSError, ConnectionError, ValueError, IndexError) as fallo:
                ok, detalle = False, f"{fallo.__class__.__name__}: {fallo}"
            print(f'  {"ok  " if ok else "FALLA"} {req:<9} {desc}')
            print(f"        {detalle}")
            fallos += not ok
    finally:
        proceso.kill()
        proceso.wait()
    total = len(VECTORES)
    print(f"\n{total} vectores · {total - fallos} pasan · {fallos} fallan")
    return 1 if fallos else 0


if __name__ == "__main__":
    raise SystemExit(main())
