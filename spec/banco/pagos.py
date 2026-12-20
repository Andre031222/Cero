#!/usr/bin/env python3

from __future__ import annotations

import hashlib
import hmac
import json
import socket
import sys
import threading
import time
import uuid

SECRETO = b"cero-conformidad-pagos-no-es-un-secreto"
TOLERANCIA = 300
TOPE_AVISO = 1 << 20
AVISO = "/pagos/aviso"
COBRO = "/pagos/cobro"
CUENTA = "/pagos/cuenta"
PROTEGIDO = "/pagos/protegido"

HOST = "127.0.0.1"
PUERTO = 8777


def leer_todo(s: socket.socket) -> bytes:
    datos = b""
    while True:
        try:
            trozo = s.recv(65536)
        except socket.timeout:
            break
        except OSError:
            break
        if not trozo:
            break
        datos += trozo
    return datos


def sin_trozos(cuerpo: bytes) -> bytes:
    salida = b""
    while cuerpo:
        linea, _, resto = cuerpo.partition(b"\r\n")
        largo = int(linea.split(b";")[0] or b"0", 16)
        if largo == 0:
            break
        salida += resto[:largo]
        cuerpo = resto[largo + 2:]
    return salida


def pedir(metodo: str, camino: str, cabeceras: list[tuple[str, str]] = (), cuerpo: bytes = b"",
          trozos: bool = False, plazo: float = 10):
    cabeza = f"{metodo} {camino} HTTP/1.1\r\nHost: {HOST}\r\nConnection: close\r\n"
    for nombre, valor in cabeceras:
        cabeza += f"{nombre}: {valor}\r\n"
    if trozos:
        cabeza += "Transfer-Encoding: chunked\r\n\r\n"
        mitad = len(cuerpo) // 2
        envio = b"".join(f"{len(p):x}\r\n".encode() + p + b"\r\n" for p in (cuerpo[:mitad], cuerpo[mitad:]) if p)
        envio += b"0\r\n\r\n"
    elif metodo in ("POST", "PATCH", "PUT") or cuerpo:
        cabeza += f"Content-Length: {len(cuerpo)}\r\n\r\n"
        envio = cuerpo
    else:
        cabeza += "\r\n"
        envio = b""
    with socket.create_connection((HOST, PUERTO), timeout=plazo) as s:
        try:
            s.sendall(cabeza.encode("latin-1") + envio)
        except (BrokenPipeError, ConnectionResetError):
            pass
        return respuesta(leer_todo(s))


def respuesta(datos: bytes):
    cabeza, _, cuerpo = datos.partition(b"\r\n\r\n")
    lineas = cabeza.decode("latin-1").split("\r\n")
    partes = lineas[0].split(" ")
    estado = int(partes[1]) if len(partes) > 1 and partes[1].isdigit() else 0
    vistas: dict[str, list[str]] = {}
    for linea in lineas[1:]:
        nombre, _, valor = linea.partition(":")
        vistas.setdefault(nombre.strip().lower(), []).append(valor.strip())
    if "chunked" in ",".join(vistas.get("transfer-encoding", [])).lower():
        cuerpo = sin_trozos(cuerpo)
    return estado, vistas, cuerpo


def firma(t: int, cuerpo: bytes, secreto: bytes = SECRETO) -> str:
    return hmac.new(secreto, str(t).encode() + b"." + cuerpo, hashlib.sha256).hexdigest()


def evento(tipo: str = "pago.aprobado", espera: int = 0) -> bytes:
    datos = {"id": "evt_" + uuid.uuid4().hex, "tipo": tipo}
    if espera:
        datos["espera"] = espera
    return json.dumps(datos).encode()


def avisar(cuerpo: bytes, cabecera: str | None = None, t: int | None = None, trozos: bool = False,
           extra: list[tuple[str, str]] = ()):
    t = int(time.time()) if t is None else t
    valor = f"t={t},v1={firma(t, cuerpo)}" if cabecera is None else cabecera
    cabeceras = [("Content-Type", "application/json"), ("Firma", valor), *extra]
    return pedir("POST", AVISO, cabeceras, cuerpo, trozos)


def cuenta() -> tuple[int, int]:
    estado, _, cuerpo = pedir("GET", CUENTA)
    if estado != 200:
        raise ConnectionError(f"GET {CUENTA} dio {estado}")
    datos = json.loads(cuerpo)
    return datos["avisos"], datos["cobros"]


def avisos() -> int:
    return cuenta()[0]


def cobros() -> int:
    return cuenta()[1]


def id_de(cuerpo: bytes) -> str:
    return json.loads(cuerpo)["id"]


def aviso_legitimo():
    cuerpo = evento()
    antes = avisos()
    estado, _, vuelta = avisar(cuerpo)
    despues = avisos()
    ok = estado == 200 and json.loads(vuelta or b"{}").get("id") == id_de(cuerpo) and despues == antes + 1
    return ok, f"estado {estado}, avisos {antes} → {despues}"


def cuerpo_crudo():
    marca = "evt_" + uuid.uuid4().hex
    cuerpo = ('{\n  "tipo" : "pago.aprobado",\n\t"nota":"cami\\u00f3n \\/ caf\\u00e9",   "id":"' + marca + '"  }\n').encode()
    estado, _, vuelta = avisar(cuerpo)
    return estado == 200 and json.loads(vuelta or b"{}").get("id") == marca, f"estado {estado}"


def por_trozos():
    cuerpo = evento()
    estado, _, _ = avisar(cuerpo, trozos=True)
    return estado == 200, f"estado {estado}"


def rechazos(casos: list[tuple[str, tuple]], esperado: int):
    antes = avisos()
    vistos = []
    for nombre, (cuerpo, cabecera, t) in casos:
        estado, _, _ = avisar(cuerpo, cabecera, t)
        vistos.append(f"{nombre} {estado}")
    despues = avisos()
    ok = all(v.endswith(f" {esperado}") for v in vistos) and despues == antes
    return ok, ", ".join(vistos) + f"; avisos {antes} → {despues}"


def firma_ausente():
    cuerpo = evento()
    antes = avisos()
    estado, _, _ = pedir("POST", AVISO, [("Content-Type", "application/json")], cuerpo)
    despues = avisos()
    return estado == 400 and despues == antes, f"estado {estado}, avisos {antes} → {despues}"


def firma_ilegible():
    cuerpo = evento()
    t = int(time.time())
    buena = firma(t, cuerpo)
    casos = [
        ("basura", (cuerpo, "basura", None)),
        ("sin t", (cuerpo, f"v1={buena}", None)),
        ("sin v1", (cuerpo, f"t={t}", None)),
        ("solo v0", (cuerpo, f"t={t},v0={buena}", None)),
        ("t con letras", (cuerpo, f"t={t}a,v1={buena}", None)),
        ("t con signo", (cuerpo, f"t=+{t},v1={buena}", None)),
    ]
    ok, detalle = rechazos(casos, 400)
    antes = avisos()
    valor = f"t={t},v1={buena}"
    estado, _, _ = pedir("POST", AVISO, [("Content-Type", "application/json"), ("Firma", valor), ("Firma", valor)], cuerpo)
    despues = avisos()
    return ok and estado == 400 and despues == antes, detalle + f"; dos cabeceras {estado}"


def firma_mala():
    cuerpo = evento()
    t = int(time.time())
    estado, cabeceras, _ = avisar(cuerpo, f"t={t},v1={uuid.uuid4().hex * 2}")
    reto = cabeceras.get("www-authenticate", [""])[0]
    ok, detalle = rechazos([("otro secreto", (cuerpo, f"t={t},v1={firma(t, cuerpo, b'otro-secreto-de-16-octetos')}", None)),
                            ("otra t", (cuerpo, f"t={t},v1={firma(t - 1, cuerpo)}", None))], 401)
    return ok and estado == 401 and reto.split(" ")[0].lower() == "firma", f"al azar {estado}, WWW-Authenticate {reto!r}; {detalle}"


def cuerpo_alterado():
    cuerpo = evento()
    t = int(time.time())
    valor = f"t={t},v1={firma(t, cuerpo)}"
    alterado = cuerpo.replace(b"aprobado", b"aprobadO")
    return rechazos([("un octeto", (alterado, valor, None))], 401)


def varias_firmas():
    cuerpo = evento()
    t = int(time.time())
    valor = f"t={t},v1={'0' * 64},v0={firma(t, cuerpo)},v1={firma(t, cuerpo)}"
    estado, _, _ = avisar(cuerpo, valor)
    return estado == 200, f"estado {estado}"


def vieja():
    cuerpo = evento()
    t = int(time.time()) - 2 * TOLERANCIA
    return rechazos([("hace 600 s", (cuerpo, f"t={t},v1={firma(t, cuerpo)}", None))], 401)


def futura():
    cuerpo = evento()
    t = int(time.time()) + 2 * TOLERANCIA
    return rechazos([("dentro de 600 s", (cuerpo, f"t={t},v1={firma(t, cuerpo)}", None))], 401)


def dentro_de_tolerancia():
    vistos = []
    for desvio in (-(TOLERANCIA - 60), TOLERANCIA - 60):
        cuerpo = evento()
        estado, _, _ = avisar(cuerpo, t=int(time.time()) + desvio)
        vistos.append(estado)
    return vistos == [200, 200], f"−240 s {vistos[0]}, +240 s {vistos[1]}"


def repeticion():
    cuerpo = evento()
    t = int(time.time())
    antes = avisos()
    primero, _, _ = avisar(cuerpo, t=t)
    segundo, _, _ = avisar(cuerpo, t=t)
    despues = avisos()
    ok = primero == 200 and 200 <= segundo < 300 and despues == antes + 1
    return ok, f"{primero} y {segundo}, avisos {antes} → {despues}"


def cuerpo_grande():
    relleno = b'{"id":"evt_grande","tipo":"pago.aprobado","relleno":"' + b"a" * TOPE_AVISO + b'"}'
    estado, _, _ = avisar(relleno)
    return estado == 413, f"{len(relleno)} octetos: estado {estado}"


def anunciado_grande():
    t = int(time.time())
    cabeza = (f"POST {AVISO} HTTP/1.1\r\nHost: {HOST}\r\nContent-Type: application/json\r\n"
              f"Firma: t={t},v1={'0' * 64}\r\nContent-Length: {TOPE_AVISO + 1}\r\n\r\n")
    inicio = time.monotonic()
    with socket.create_connection((HOST, PUERTO), timeout=5) as s:
        s.sendall(cabeza.encode())
        estado, _, _ = respuesta(leer_todo(s))
    tardo = time.monotonic() - inicio
    return estado == 413 and tardo < 4, f"estado {estado} en {tardo:.1f} s, sin mandar el cuerpo"


def firmado_no_json():
    return rechazos([("no es JSON", (b"tipo=pago.aprobado&id=1", None, None))], 400)


def fallo_y_reintento():
    cuerpo = evento("falla")
    t = int(time.time())
    primero, _, _ = avisar(cuerpo, t=t)
    segundo, _, _ = avisar(cuerpo, t=t)
    return primero == 500 and segundo == 500, f"{primero} y, al reintentar, {segundo}"


def sin_csrf():
    estado, cabeceras, _ = avisar(evento())
    galletas = cabeceras.get("set-cookie", [])
    return estado == 200 and not galletas, f"estado {estado}, Set-Cookie {galletas or 'ninguna'}"


def en_paralelo(primera, duplicada):
    salida = {}

    def correr():
        salida["r"] = primera()
        salida["fin"] = time.monotonic()

    hilo = threading.Thread(target=correr)
    hilo.start()
    time.sleep(0.4)
    otra = duplicada()
    llego = time.monotonic()
    hilo.join(10)
    return salida.get("r", (0, {}, b"")), salida.get("fin", float("inf")), otra, llego


def duplicada_valida(primera, fin: float, otra, llego: float) -> bool:
    estado = otra[0]
    if estado == 409:
        return True
    return 200 <= primera[0] < 300 and 200 <= estado < 300 and llego + 0.25 >= fin


def aviso_en_curso():
    cuerpo = evento(espera=1500)
    t = int(time.time())
    antes = avisos()
    primera, fin, otra, llego = en_paralelo(lambda: avisar(cuerpo, t=t), lambda: avisar(cuerpo, t=t))
    despues, _, _ = avisar(cuerpo, t=t)
    cuantos = avisos() - antes
    fallida = evento("falla", espera=1500)
    f1, ffin, f2, fllego = en_paralelo(lambda: avisar(fallida, t=t), lambda: avisar(fallida, t=t))
    ok = (primera[0] == 200 and duplicada_valida(primera, fin, otra, llego) and 200 <= despues < 300 and cuantos == 1
          and f1[0] == 500 and not 200 <= f2[0] < 300)
    return ok, (f"primero {primera[0]}, duplicado {otra[0]}{' antes de que terminara' if otra[0] != 409 and llego < fin else ''}, "
                f"después {despues}; la acción corrió {cuantos} veces; con la acción que falla: {f1[0]} y {f2[0]}")


def sin_pistas():
    cuerpo = evento()
    t = int(time.time())
    esperada = firma(t, cuerpo)
    cuerpos = []
    for valor in (f"t={t},v1={'0' * 64}", f"t={t - 2 * TOLERANCIA},v1={firma(t - 2 * TOLERANCIA, cuerpo)}"):
        estado, cabeceras, vuelta = avisar(cuerpo, valor)
        todo = vuelta + json.dumps(cabeceras).encode()
        if estado != 401 or esperada.encode() in todo or SECRETO in todo:
            return False, f"estado {estado}, cuerpo {vuelta[:80]!r}"
        cuerpos.append(vuelta)
    return cuerpos[0] == cuerpos[1], f"los dos 401 dicen {cuerpos[0][:60]!r}" + ("" if cuerpos[0] == cuerpos[1] else f" y {cuerpos[1][:60]!r}")


def cobrar(clave: str | None, cuerpo: dict | bytes, identidad: str = "Bearer cero-a", metodo: str = "POST",
           galletas: list[str] = ()):
    cabeceras = [("Content-Type", "application/json"), ("Authorization", identidad)]
    cabeceras += [("Cookie", g) for g in galletas]
    if clave is not None:
        cabeceras.append(("Idempotency-Key", clave))
    datos = cuerpo if isinstance(cuerpo, bytes) else json.dumps(cuerpo).encode()
    return pedir(metodo, COBRO, cabeceras, datos)


def clave() -> str:
    return "cero-" + uuid.uuid4().hex


def metodo_seguro():
    estado, _, _ = pedir("GET", CUENTA, [("Idempotency-Key", "no vale: tiene espacios")])
    return estado == 200, f"GET con una clave inválida: {estado}"


def sin_clave():
    antes = cobros()
    a, _, _ = cobrar(None, {"monto": 10})
    b, _, _ = cobrar(None, {"monto": 10})
    despues = cobros()
    return a == 200 and b == 200 and despues == antes + 2, f"{a} y {b}, cobros {antes} → {despues}"


def clave_mala():
    antes = cobros()
    vistos = []
    for nombre, valor in (("vacía", ""), ("256 caracteres", "a" * 256), ("con espacio", "a b"),
                          ("con ñ", "añ".encode().decode("latin-1")), ("con barra", "a/b")):
        estado, _, _ = cobrar(valor, {"monto": 10})
        vistos.append(f"{nombre} {estado}")
    estado, _, _ = pedir("POST", COBRO, [("Content-Type", "application/json"), ("Idempotency-Key", clave()),
                                         ("Idempotency-Key", clave())], b'{"monto":10}')
    vistos.append(f"dos cabeceras {estado}")
    largo, _, _ = cobrar(uuid.uuid4().hex.ljust(255, "b"), {"monto": 10, "nota": uuid.uuid4().hex})
    despues = cobros()
    ok = all(v.endswith(" 400") for v in vistos) and largo == 200 and despues == antes + 1
    return ok, ", ".join(vistos) + f", 255 caracteres {largo}; cobros {antes} → {despues}"


def clave_entre_comillas():
    k = clave()
    cuerpo = {"monto": 15}
    a, _, primera = cobrar(f'"{k}"', cuerpo)
    b, cabeceras, segunda = cobrar(k, cuerpo)
    repetida = cabeceras.get("idempotent-replayed", [""])[0]
    return a == 200 and b == 200 and primera == segunda and repetida == "true", f"{a} y {b}, Idempotent-Replayed {repetida!r}"


def repeticion_idempotente():
    k = clave()
    cuerpo = {"monto": 20}
    antes = cobros()
    a, ca, primera = cobrar(k, cuerpo)
    b, cb, segunda = cobrar(k, cuerpo)
    despues = cobros()
    ok = (a == b == 200 and primera == segunda and ca.get("content-type") == cb.get("content-type")
          and "idempotent-replayed" not in ca and cb.get("idempotent-replayed") == ["true"] and despues == antes + 1)
    return ok, f"{a} y {b}, cuerpos {'iguales' if primera == segunda else 'distintos'}, cobros {antes} → {despues}"


def otro_cuerpo():
    k = clave()
    a, _, primera = cobrar(k, {"monto": 30})
    antes = cobros()
    b, _, _ = cobrar(k, {"monto": 31})
    c, _, tercera = cobrar(k, {"monto": 30})
    despues = cobros()
    ok = a == 200 and b == 422 and c == 200 and tercera == primera and despues == antes
    return ok, f"original {a}, otro cuerpo {b}, original otra vez {c}; cobros {antes} → {despues}"


def concurrente():
    k = clave()
    cuerpo = {"monto": 40, "espera": 1500}
    antes = cobros()
    primera, fin, otra, llego = en_paralelo(lambda: cobrar(k, cuerpo), lambda: cobrar(k, cuerpo))
    despues, cabeceras, repetida = cobrar(k, cuerpo)
    cuantos = cobros() - antes
    copia = otra[0] == 409 or (otra[2] == primera[2] and otra[1].get("idempotent-replayed") == ["true"])
    ok = (primera[0] == 200 and duplicada_valida(primera, fin, otra, llego) and copia and despues == 200
          and repetida == primera[2] and cabeceras.get("idempotent-replayed") == ["true"] and cuantos == 1)
    return ok, f"primera {primera[0]}, la otra {otra[0]}, después {despues}; la acción corrió {cuantos} veces"


def otra_identidad():
    k = clave()
    cuerpo = {"monto": 50}
    antes = cobros()
    a, _, primera = cobrar(k, cuerpo, "Bearer cero-a")
    b, cb, segunda = cobrar(k, cuerpo, "Bearer cero-b")
    despues = cobros()
    ok = a == b == 200 and primera != segunda and "idempotent-replayed" not in cb and despues == antes + 2
    return ok, f"{a} y {b}, cobros {antes} → {despues}"


def falla_se_guarda():
    return repite_500({"monto": 60, "falla": True})


def repite_500(cuerpo):
    k = clave()
    antes = cobros()
    a, _, primera = cobrar(k, cuerpo)
    b, cb, segunda = cobrar(k, cuerpo)
    despues = cobros()
    ok = a == b == 500 and primera == segunda and cb.get("idempotent-replayed") == ["true"] and despues == antes + 1
    return ok, f"{a} y {b} (Idempotent-Replayed {cb.get('idempotent-replayed')}), cobros {antes} → {despues}"


def rechazo_no_gasta():
    k = clave()
    estado, _, _ = pedir("POST", PROTEGIDO, [("Content-Type", "application/json"), ("Authorization", "Bearer cero-a"),
                                             ("Idempotency-Key", k)], b'{"monto":70}')
    if estado == 404:
        return None, f"{PROTEGIDO} da 404: la implementación no tiene CSRF"
    antes = cobros()
    b, cb, _ = cobrar(k, {"monto": 70})
    despues = cobros()
    ok = estado == 403 and b == 200 and "idempotent-replayed" not in cb and despues == antes + 1
    return ok, f"CSRF {estado}, después {b}; cobros {antes} → {despues}"


def cuatrocientos_se_guarda():
    k = clave()
    a, _, primera = cobrar(k, b"{no es json")
    b, cb, segunda = cobrar(k, b"{no es json")
    antes = cobros()
    c, _, _ = cobrar(k, {"monto": 75})
    despues = cobros()
    ok = a == b == 400 and primera == segunda and cb.get("idempotent-replayed") == ["true"] and c == 422 and despues == antes
    return ok, f"JSON roto {a}, otra vez {b} (Idempotent-Replayed {cb.get('idempotent-replayed')}), otro cuerpo {c}"


def sin_forma():
    return repite_500({"monto": 85, "irrepresentable": True})


def no_cabe():
    antes = cobros()
    cabe, pasa = clave(), clave()
    a, _, primera = cobrar(cabe, {"monto": 90, "relleno": 60000})
    b, cb, segunda = cobrar(cabe, {"monto": 90, "relleno": 60000})
    c, _, entera = cobrar(pasa, {"monto": 95, "relleno": 70000})
    d, _, _ = cobrar(pasa, {"monto": 95, "relleno": 70000})
    despues = cobros()
    ok = (a == b == c == 200 and len(primera) > 60000 and primera == segunda and cb.get("idempotent-replayed") == ["true"]
          and len(entera) > 70000 and d == 409 and despues == antes + 2)
    return ok, f"60 000: {a} y {b}; 70 000: {c} y {d}; cobros {antes} → {despues}"


def aviso_sin_idempotencia():
    k = clave()
    cuerpo = evento()
    t = int(time.time())
    a, ca, _ = avisar(cuerpo, f"t={t},v1={'0' * 64}", extra=[("Idempotency-Key", k)])
    b, cb, _ = avisar(cuerpo, t=t, extra=[("Idempotency-Key", k)])
    ok = a == 401 and b == 200 and "idempotent-replayed" not in cb
    return ok, f"firma mala {a}, buena con la misma clave {b}"


def sesion() -> str | None:
    estado, cabeceras, _ = pedir("POST", PROTEGIDO, [("Content-Type", "application/json")], b"{}")
    if estado == 404:
        raise LookupError
    for linea in cabeceras.get("set-cookie", []):
        par = linea.split(";")[0].strip()
        if "=" in par:
            return par
    return None


def cookies_partidas():
    try:
        una, otra = sesion(), sesion()
    except LookupError:
        return None, f"{PROTEGIDO} da 404: la implementación no tiene sesiones"
    if not una or not otra or una == otra:
        return False, f"POST {PROTEGIDO} sin token no abrió dos sesiones distintas: {una!r}, {otra!r}"
    k = clave()
    cuerpo = {"monto": 80}
    antes = cobros()
    a, _, primera = cobrar(k, cuerpo, galletas=["preferencia=1", una])
    b, cb, segunda = cobrar(k, cuerpo, galletas=["preferencia=1", otra])
    despues = cobros()
    ok = a == b == 200 and primera != segunda and "idempotent-replayed" not in cb and despues == antes + 2
    return ok, f"{a} y {b}, cobros {antes} → {despues}"


VECTORES = [
    ("PAG-001", "un aviso firmado y vigente ejecuta la acción una vez", aviso_legitimo),
    ("PAG-002", "la firma es sobre el cuerpo crudo, no sobre el JSON reescrito", cuerpo_crudo),
    ("PAG-003", "un aviso en trozos verifica igual", por_trozos),
    ("PAG-004", "sin cabecera de firma: 400", firma_ausente),
    ("PAG-004", "cabecera ilegible o repetida: 400", firma_ilegible),
    ("PAG-005", "firma que no coincide: 401 con WWW-Authenticate", firma_mala),
    ("PAG-005", "un octeto cambiado en el cuerpo: 401", cuerpo_alterado),
    ("PAG-006", "varios v1: basta uno; v0 no cuenta", varias_firmas),
    ("PAG-008", "marca de tiempo vieja: 401", vieja),
    ("PAG-008", "marca de tiempo futura: 401", futura),
    ("PAG-008", "dentro de la tolerancia pasa", dentro_de_tolerancia),
    ("PAG-009", "el mismo aviso dos veces: 2xx y la acción una sola vez", repeticion),
    ("PAG-009", "el mismo aviso mientras el primero corre: 409 o esperar, y una sola vez", aviso_en_curso),
    ("PAG-011", "cuerpo de más de 1 MiB: 413", cuerpo_grande),
    ("PAG-011", "Content-Length de más de 1 MiB: 413 sin esperar el cuerpo", anunciado_grande),
    ("PAG-012", "firmado pero no JSON: 400", firmado_no_json),
    ("PAG-013", "la acción falla: 500, y el reintento vuelve a ejecutarla", fallo_y_reintento),
    ("PAG-014", "sin token CSRF y sin Set-Cookie", sin_csrf),
    ("PAG-016", "los 401 no dan pistas y dicen lo mismo", sin_pistas),
    ("PAG-017", "en GET la clave se ignora", metodo_seguro),
    ("PAG-018", "sin clave, la acción corre cada vez", sin_clave),
    ("PAG-019", "clave vacía, larga, con otros caracteres o repetida: 400", clave_mala),
    ("PAG-019", "entre comillas es la misma clave", clave_entre_comillas),
    ("PAG-020", "misma clave y mismo cuerpo: la respuesta guardada", repeticion_idempotente),
    ("PAG-021", "misma clave y otro cuerpo: 422 sin tocar lo guardado", otro_cuerpo),
    ("PAG-022", "misma clave en curso: 409 o la copia al terminar, y una sola vez", concurrente),
    ("PAG-023", "misma clave desde otra identidad: otra operación", otra_identidad),
    ("PAG-024", "un 500 de la acción se guarda y se repite", falla_se_guarda),
    ("PAG-024", "un 403 de CSRF, antes de la acción, no gasta la clave", rechazo_no_gasta),
    ("PAG-024", "un 400 que da la acción se guarda y se repite", cuatrocientos_se_guarda),
    ("PAG-030", "una respuesta de 60 000 octetos se repite; una de 70 000 se entrega y después 409", no_cabe),
    ("PAG-031", "la acción terminó pero la respuesta no se pudo formar: 500, y se repite sin otra acción", sin_forma),
    ("PAG-032", "un aviso no pasa por idempotente(): el 401 no queda guardado", aviso_sin_idempotencia),
    ("PAG-023", "cookies en dos cabeceras: la sesión cuenta y no hay repetición cruzada", cookies_partidas),
]


def main() -> int:
    global HOST, PUERTO
    HOST = sys.argv[1] if len(sys.argv) > 1 else HOST
    PUERTO = int(sys.argv[2]) if len(sys.argv) > 2 else PUERTO
    fallos = no_aplican = 0
    for req, desc, vector in VECTORES:
        try:
            ok, detalle = vector()
        except (OSError, ConnectionError, ValueError, KeyError) as fallo:
            ok, detalle = False, f"{fallo.__class__.__name__}: {fallo}"
        print(f'  {"n/a " if ok is None else "ok  " if ok else "FALLA"} {req:<9} {desc}')
        print(f"        {detalle}")
        no_aplican += ok is None
        fallos += ok is False
    pasan = len(VECTORES) - fallos - no_aplican
    extra = f" · {no_aplican} no aplican" if no_aplican else ""
    print(f"\n{len(VECTORES)} vectores · {pasan} pasan · {fallos} fallan{extra}")
    return 1 if fallos else 0


if __name__ == "__main__":
    raise SystemExit(main())
