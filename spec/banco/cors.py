#!/usr/bin/env python3

from __future__ import annotations

import os
import subprocess
import sys

from ataques import espera_escucha, libre
from limite import pedir

ORIGEN = "https://app.pe"
AJENO = "https://malo.pe"


def de_cors(cab: dict[str, str]) -> dict[str, str]:
    return {k: v for k, v in cab.items() if k.startswith("access-control-")}


def seg_008(puerto: int) -> tuple[bool, str]:
    estado, cab = pedir(puerto, "GET", "/", f"Origin: {ORIGEN}\r\n".encode())
    ok = estado == 200 and cab.get("access-control-allow-origin") == ORIGEN
    return ok, f"GET / ({ORIGEN}): {estado}, allow-origin={cab.get('access-control-allow-origin')!r}"


def seg_009(puerto: int) -> tuple[bool, str]:
    for origen in (ORIGEN, AJENO):
        _, cab = pedir(puerto, "GET", "/", f"Origin: {origen}\r\n".encode())
        vary = cab.get("vary", "")
        if "origin" not in vary.lower():
            return False, f"GET / ({origen}) sin Vary: Origin (vary={vary!r})"
    return True, "permitido y ajeno llevan Vary: Origin"


def seg_010(puerto: int) -> tuple[bool, str]:
    estado, cab = pedir(puerto, "GET", "/", f"Origin: {AJENO}\r\n".encode())
    cors = de_cors(cab)
    ok = estado == 200 and not cors
    return ok, f"GET / ({AJENO}): {estado}, cors={cors!r}"


def seg_011(puerto: int) -> tuple[bool, str]:
    estado, cab = pedir(puerto, "GET", "/")
    cors = de_cors(cab)
    ok = estado == 200 and not cors
    return ok, f"GET / sin Origin: {estado}, cors={cors!r}"


def seg_012(puerto: int) -> tuple[bool, str]:
    extra = f"Origin: {ORIGEN}\r\nAccess-Control-Request-Method: POST\r\n".encode()
    estado, cab = pedir(puerto, "OPTIONS", "/", extra)
    max_age = cab.get("access-control-max-age", "")
    ok_ok = (
        estado == 204
        and cab.get("access-control-allow-origin") == ORIGEN
        and "POST" in cab.get("access-control-allow-methods", "")
        and "Content-Type" in cab.get("access-control-allow-headers", "")
        and max_age.isdigit()
        and int(max_age) > 0
    )
    if not ok_ok:
        return False, f"preflight POST: {estado}, cab={de_cors(cab)!r}"
    extra_malo = f"Origin: {ORIGEN}\r\nAccess-Control-Request-Method: PROPFIND\r\n".encode()
    estado_malo, _ = pedir(puerto, "OPTIONS", "/", extra_malo)
    if estado_malo != 403:
        return False, f"preflight PROPFIND dio {estado_malo} en vez de 403"
    return True, "preflight POST 204 con métodos, cabeceras y max-age; PROPFIND 403"


def seg_013(puerto: int) -> tuple[bool, str]:
    extra = f"Origin: {AJENO}\r\nAccess-Control-Request-Method: POST\r\n".encode()
    estado, cab = pedir(puerto, "OPTIONS", "/", extra)
    cors = de_cors(cab)
    ok = estado == 403 and not cors
    return ok, f"preflight ajeno: {estado}, cors={cors!r}"


VECTORES = [
    ("SEG-008", "origen permitido recibe permiso", seg_008),
    ("SEG-009", "respuesta dependiente del origen lleva Vary: Origin", seg_009),
    ("SEG-010", "origen ajeno sin permiso pero no bloqueado", seg_010),
    ("SEG-011", "sin Origin no hay cabeceras CORS", seg_011),
    ("SEG-012", "preflight admitido 204 y método no admitido 403", seg_012),
    ("SEG-013", "preflight de origen ajeno responde 403", seg_013),
]


def main() -> int:
    orden = sys.argv[1:]
    if not orden:
        print("uso: cors.py <orden que arranca el servidor de conformidad>; ver spec/banco/LEEME.md")
        return 2
    puerto = libre()
    proceso = subprocess.Popen(
        orden + [str(puerto), "1000"],
        env={**os.environ, "CERO_CORS": ORIGEN},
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
