#!/usr/bin/env python3

from __future__ import annotations

import os
import random
import socket
import subprocess
import sys

from ataques import AZAR, espera_escucha, libre

ALFABETO = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789._~-"
METODOS = ("GET", "POST", "PUT", "PATCH", "DELETE", "OPTIONS")
CUPO = 5
VENTANA = 60


def pedir(puerto: int, metodo: str, destino: str, extra: bytes = b"") -> tuple[int, dict[str, str]]:
    cab = f"{metodo} {destino} HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n".encode()
    with socket.create_connection(("127.0.0.1", puerto), timeout=5) as s:
        s.sendall(cab + extra + b"\r\n")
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


def seg_021(puerto: int) -> tuple[bool, str]:
    vistos = []
    for esperado in ("4", "3", "2", "1", "0"):
        estado, cab = pedir(puerto, "GET", "/")
        limite = cab.get("x-ratelimit-limit")
        queda = cab.get("x-ratelimit-remaining")
        if (estado, limite, queda) != (200, str(CUPO), esperado):
            return False, f"esperaba 200 con límite {CUPO} y resto {esperado}; llegó {estado}, límite {limite!r}, resto {queda!r}"
        vistos.append(queda)
    return True, f"5 × GET /: 200 con límite {CUPO} y resto {', '.join(vistos)}"


def seg_020(puerto: int) -> tuple[bool, str]:
    estado, cab = pedir(puerto, "GET", "/")
    queda = cab.get("x-ratelimit-remaining")
    espera = cab.get("retry-after", "")
    ok_espera = espera.isdigit() and 1 <= int(espera) <= VENTANA
    ok = estado == 429 and queda == "0" and ok_espera
    return ok, f"6ª GET /: {estado}, resto {queda!r}, Retry-After {espera!r}"


def camino_al_azar(azar: random.Random) -> str:
    n = azar.randint(1, 4)
    partes = ["".join(azar.choice(ALFABETO) for _ in range(azar.randint(1, 12))) for _ in range(n)]
    camino = "/" + "/".join(partes)
    if azar.random() < 0.3:
        consulta = "".join(azar.choice(ALFABETO) for _ in range(azar.randint(1, 10)))
        camino += f"?q={consulta}"
    return camino


def seg_022(puerto: int) -> tuple[bool, str]:
    fijos = [
        ("GET", "/eco", b""),
        ("POST", "/eco", b"Content-Length: 0\r\n"),
        ("GET", "/nada", b""),
        ("GET", "/OTRA", b""),
        ("GET", "/grande?x=1", b""),
        ("OPTIONS", "*", b""),
        ("POST", "/pagos/aviso", b"Content-Length: 0\r\n"),
    ]
    for metodo, destino, extra in fijos:
        estado, _ = pedir(puerto, metodo, destino, extra)
        if estado != 429:
            return False, f"{metodo} {destino} devolvió {estado} en vez de 429"
    azar = random.Random(20261219)
    for _ in range(AZAR):
        metodo = azar.choice(METODOS)
        destino = camino_al_azar(azar)
        extra = b"Content-Length: 0\r\n" if metodo in ("POST", "PUT", "PATCH", "DELETE") else b""
        estado, _ = pedir(puerto, metodo, destino, extra)
        if estado != 429:
            return False, f"{metodo} {destino} devolvió {estado} en vez de 429"
    return True, f"{len(fijos)} rutas fijas y {AZAR} al azar devolvieron 429"


VECTORES = [
    ("SEG-021", "las respuestas anuncian el límite y lo que queda", seg_021),
    ("SEG-020", "al alcanzar el límite: 429 con Retry-After y resto 0", seg_020),
    ("SEG-022", "cambiar de ruta o verbo no da cupo nuevo", seg_022),
]


def main() -> int:
    orden = sys.argv[1:]
    if not orden:
        print("uso: limite.py <orden que arranca el servidor de conformidad>; ver spec/banco/LEEME.md")
        return 2
    puerto = libre()
    proceso = subprocess.Popen(
        orden + [str(puerto), "1000"],
        env={**os.environ, "CERO_CUPO": str(CUPO)},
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
