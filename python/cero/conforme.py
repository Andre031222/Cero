import os
import sys
import threading
import time
from urllib.parse import parse_qs

from cero import Acceso, Cors, Csrf, Limitador, Metricas, Registro, Respuesta, Salud, servidor
from cero.observabilidad import interpolar

IGNORADAS = ["/salud", "/metricas", "/control"]
SECRETO_PAGOS = "cero-conformidad-pagos-no-es-un-secreto"


def eco(peticion):
    return peticion.cuerpo


def consulta(peticion, nombre, defecto=""):
    return parse_qs(peticion.consulta).get(nombre, [defecto])[0]


class Interruptor:

    def __init__(self, nombre):
        self.nombre = nombre
        self.estado = "bien"

    def __call__(self):
        if self.estado == "lanza":
            raise ConnectionError(f"la comprobación {self.nombre} no responde")
        return self.estado == "bien"


def plazos(argumentos):
    if not argumentos:
        return {}
    plazo = int(argumentos[0]) / 1000
    return {"espera": plazo, "inactividad": 2 * plazo}


def fallar(peticion):
    raise RuntimeError("SECRETO-7f3")


class Caja:

    def __init__(self):
        self.avisos = 0
        self.cobros = 0
        self.cerrojo = threading.Lock()

    def avisar(self, peticion):
        evento = peticion.json()
        if evento.get("tipo") == "falla":
            raise RuntimeError("el aviso de prueba falla a propósito")
        time.sleep(min(int(evento.get("espera", 0)), 10_000) / 1000)
        with self.cerrojo:
            self.avisos += 1
        return {"id": evento.get("id")}

    def cobrar(self, peticion):
        datos = peticion.json()
        with self.cerrojo:
            self.cobros += 1
            numero = self.cobros
        time.sleep(min(int(datos.get("espera", 0)), 10_000) / 1000)
        if datos.get("falla"):
            raise RuntimeError("el cobro de prueba falla a propósito")
        if datos.get("irrepresentable"):
            return {"monto": float("nan")}
        cobro = {"cobro": numero, "monto": datos.get("monto")}
        if "relleno" in datos:
            cobro["relleno"] = "a" * datos["relleno"]
        return cobro

    def cuenta(self, peticion):
        return {"avisos": self.avisos, "cobros": self.cobros}


def con_sesion(peticion, siguiente):
    if peticion.camino == "/pagos/protegido":
        peticion.abrir_sesion()
    return siguiente(peticion)


def main():
    entorno = os.environ
    registro = Registro(entorno.get("CERO_CONF_LOG") or None, entorno.get("CERO_CONF_NIVEL") or "INFO")
    salud = Salud(publico=entorno.get("CERO_CONF_SALUD_PUBLICA") == "1")
    interruptores = {nombre: Interruptor(nombre) for nombre in ("uno", "dos")}
    for nombre, interruptor in interruptores.items():
        salud.comprobacion(nombre, interruptor)
    metricas = Metricas(ignoradas=IGNORADAS)

    def control(peticion):
        interruptores[peticion.variable("n")].estado = consulta(peticion, "estado", "bien")

    def registrar(peticion):
        registro.escribir(consulta(peticion, "nivel", "INFO"), "conforme", "valor={} y {}",
                          consulta(peticion, "valor"))

    def interpolado(peticion):
        return interpolar("a={} b={}", 1) if consulta(peticion, "caso") == "menos" \
            else interpolar("a={}", 1, 2)

    try:
        limitador = Limitador(int(entorno["CERO_CUPO"]), 60) if "CERO_CUPO" in entorno else None
        cors = Cors([o.strip() for o in entorno["CERO_CORS"].split(",") if o.strip()]) if entorno.get("CERO_CORS") else None
        app = servidor(registro=registro, metricas=metricas,
                       acceso=Acceso(entorno.get("CERO_CONF_ACCESO") or None, ignoradas=IGNORADAS),
                       csrf=Csrf(exentas=["/eco", "/cabecera", "/control", "/pagos/cobro"]),
                       limitador=limitador,
                       cors=cors,
                       **plazos(sys.argv[2:3]))
    except ValueError as fallo:
        print(f"cero no arranca: plazo inválido: {fallo}", file=sys.stderr, flush=True)
        raise SystemExit(2)
    caja = Caja()
    app.idempotente() \
        .aviso("/pagos/aviso", SECRETO_PAGOS, caja.avisar) \
        .post("/pagos/cobro", caja.cobrar) \
        .post("/pagos/protegido", caja.cobrar) \
        .get("/pagos/cuenta", caja.cuenta) \
        .get("/", lambda peticion: "cero, conforme\n") \
        .get("/eco", eco) \
        .post("/eco", eco) \
        .post("/cabecera", lambda peticion: Respuesta(200, [("X-Valor", peticion.cuerpo.decode())], b"ok")) \
        .get("/texto", lambda peticion: "texto") \
        .get("/grande", lambda peticion: b"x" * (1 << 20)) \
        .get("/descarga", lambda peticion: b"x" * (32 << 20)) \
        .get("/lento", lambda peticion: time.sleep(
            min(int(consulta(peticion, "ms", "0") or 0), 10_000) / 1000)) \
        .get("/rut/a/{x}", lambda peticion: "x=" + peticion.variable("x")) \
        .get("/falla/excepcion", fallar) \
        .get("/falla/vista", lambda peticion: Respuesta(200, [("X-Vista", "\n")])) \
        .get("/salud/vida", salud.vivo) \
        .get("/salud/lista", salud.listo) \
        .post("/control/salud/{n}", control) \
        .get("/metricas", metricas.exponer) \
        .get("/registrar", registrar) \
        .get("/registrar/interpolar", interpolado)
    app.usar(con_sesion)
    app.escuchar(*map(int, sys.argv[1:2]))


if __name__ == "__main__":
    main()
