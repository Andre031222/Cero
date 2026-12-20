import contextlib
import errno
import io
import os
import re
import selectors
import signal
import socket
import ssl
import struct
import threading
import time
from functools import partial

from cero.http2 import AVANCE, PREAMBULO, Conexion, ascenso
from cero.observabilidad import Registro
from cero.pagos import Aviso, Claves, Idempotencia
from cero.peticion import (LIMITE_CUERPO, LIMITE_JSON, METODOS, Preambulo, Rechazo, encuadre,
                           leer_cabecera, leer_cuerpo)
from cero.respuesta import Respuesta, como_respuesta, comprobar, error_interno, serializar, texto
from cero.ruta import NoEncontrado, NoPermitido, Router
from cero.seguridad import Cabeceras, anadir
from cero.sesion import Memoria, cabecera_cookie

SIN_RECURSOS = {errno.EMFILE, errno.ENFILE, errno.ENOBUFS, errno.ENOMEM}


class _Plazo(io.RawIOBase):

    def __init__(self, conexion, espera):
        self.conexion = conexion
        self.espera = espera
        self.limite = time.monotonic() + espera
        self.drenado = False

    def readable(self):
        return True

    def readinto(self, destino):
        if self.drenado:
            return 0
        resta = self.limite - time.monotonic()
        if resta <= 0:
            raise TimeoutError("plazo agotado")
        self.conexion.settimeout(min(resta, self.espera))
        return self.conexion.recv_into(destino)


class Servidor:

    def __init__(self, *, maximo_conexiones=256, espera=30, plazo_cabecera=10,
                 plazo_cuerpo=60, inactividad=10, limite_cuerpo=LIMITE_CUERPO, limite_json=LIMITE_JSON,
                 margen_apagado=10, en_vuelo=32 * 1024 * 1024, sesiones=None, cabeceras=None, cors=None, csrf=None,
                 limitador=None, registro=None, metricas=None, acceso=None, tls=None):
        _positivos(maximo_conexiones=maximo_conexiones, espera=espera,
                   plazo_cabecera=plazo_cabecera, plazo_cuerpo=plazo_cuerpo,
                   inactividad=inactividad, limite_cuerpo=limite_cuerpo, limite_json=limite_json,
                   margen_apagado=margen_apagado, en_vuelo=en_vuelo)
        self._router = Router()
        self.sesiones = Memoria() if sesiones is None else sesiones
        self.cabeceras = Cabeceras() if cabeceras is None else cabeceras
        self.cors = cors
        self.csrf = csrf
        self.limitador = limitador
        self.registro = Registro() if registro is None else registro
        self.metricas = metricas
        self.acceso = acceso
        self.tls = tls
        self.espera = espera
        self.plazo_cabecera = plazo_cabecera
        self.plazo_cuerpo = plazo_cuerpo
        self.inactividad = inactividad
        self.limite_cuerpo = limite_cuerpo
        self.limite_json = limite_json
        self.en_vuelo = en_vuelo
        self.listo = threading.Event()
        self.parado = threading.Event()
        self.puerto = None
        self.margen_apagado = margen_apagado
        self.maximo_conexiones = maximo_conexiones
        self.ociosas = set()
        self.multiples = set()
        self.cupo = threading.BoundedSemaphore(maximo_conexiones)
        self.obreros = threading.BoundedSemaphore(4 * maximo_conexiones)
        self.rechazos = threading.BoundedSemaphore(16)
        self.capas = []
        self.cadena = self._despachar
        self.manejadores = {}
        self.defecto = None
        self.avisos = False
        self.idempotencia = None

    def ruta(self, verbo, patron, accion=None):
        if accion is None:
            def decorar(funcion):
                self._router.agregar(verbo, patron, funcion)
                return funcion
            return decorar
        self._router.agregar(verbo, patron, accion)
        return self

    def get(self, patron, accion=None):
        return self.ruta("GET", patron, accion)

    def post(self, patron, accion=None):
        return self.ruta("POST", patron, accion)

    def put(self, patron, accion=None):
        return self.ruta("PUT", patron, accion)

    def delete(self, patron, accion=None):
        return self.ruta("DELETE", patron, accion)

    def patch(self, patron, accion=None):
        return self.ruta("PATCH", patron, accion)

    def aviso(self, camino, secreto, accion, **ajustes):
        self.avisos = True
        return self.ruta("POST", camino, Aviso(secreto, accion, **ajustes))

    def idempotente(self, almacen=None):
        self.idempotencia = Idempotencia(Claves() if almacen is None else almacen, self.registro)
        return self

    def tope(self, peticion):
        if self.avisos:
            accion = getattr(self._router.resolver(peticion.verbo, peticion.camino), "accion", None)
            if isinstance(accion, Aviso):
                return min(self.limite_cuerpo, accion.tope)
        return self.limite_cuerpo

    def usar(self, capa):
        self.capas.append(capa)
        self.cadena = self._despachar
        for externa in reversed(self.capas):
            self.cadena = _envolver(externa, self.cadena)
        return capa

    def manejar(self, tipo, manejador):
        self.manejadores[tipo] = manejador
        return manejador

    def por_defecto(self, accion):
        self.defecto = accion
        return accion

    def responder(self, peticion):
        corte, extra = self._antes(peticion)
        respuesta = self._con_sesion(peticion) if corte is None else corte
        return self._blindar(anadir(respuesta, extra), peticion.segura)

    def _antes(self, peticion):
        corte, extra = None, []
        if self.limitador is not None:
            admitida, cabeceras = self.limitador.pedir(peticion.cliente)
            extra += cabeceras
            if not admitida:
                corte = texto(429, "demasiadas peticiones")
        if self.cors is not None:
            estado, cabeceras = self.cors.decidir(
                peticion.verbo, peticion.cabecera("origin"),
                peticion.cabecera("access-control-request-method"),
                peticion.cabecera("access-control-request-headers"))
            extra += cabeceras
            if corte is None and estado is not None:
                corte = Respuesta(estado)
        return corte, extra

    def _blindar(self, respuesta, segura=False):
        if not self.cabeceras:
            return respuesta
        return anadir(respuesta, self.cabeceras.para(segura))

    def _con_sesion(self, peticion):
        peticion.almacen = self.sesiones
        peticion.limite_json = self.limite_json
        try:
            try:
                respuesta = self.cadena(peticion)
            except Exception as fallo:
                respuesta = self._recuperar(peticion, fallo)
        except Exception as fallo:
            if isinstance(fallo, _Agotado):
                fallo = fallo.__cause__
            self.registro.escribir("ERROR", "cero", "{} {} falló", peticion.verbo, peticion.camino,
                                   excepcion=fallo)
            return error_interno(peticion)
        sesion = peticion.abierta
        if sesion is None:
            return respuesta
        try:
            sesion.almacen.guardar(sesion)
        except Exception as fallo:
            self.registro.escribir("ERROR", "cero", "{} {}: no se pudo guardar la sesión",
                                   peticion.verbo, peticion.camino, excepcion=fallo)
            return texto(500, "error interno al guardar la sesión")
        id = sesion.cookie_pendiente()
        if id is None:
            return respuesta
        galleta = ("Set-Cookie", cabecera_cookie(id, peticion.segura))
        return Respuesta(respuesta.estado, [*respuesta.cabeceras, galleta], respuesta.cuerpo)

    def _despachar(self, peticion):
        if peticion.destino == "*":
            return Respuesta(200, [("Allow", ", ".join(sorted(METODOS)))])
        resultado = self._router.resolver(peticion.verbo, peticion.camino)
        if isinstance(resultado, NoPermitido):
            return texto(405, "método no permitido", [("Allow", ", ".join(resultado.verbos))])
        if isinstance(resultado, NoEncontrado):
            if self.defecto is None:
                return texto(404, "no encontrado")
            accion = self.defecto
        else:
            peticion.patron, peticion.variables = resultado.patron, resultado.variables
            accion = resultado.accion
        if self.csrf is not None and not isinstance(accion, Aviso) and not self.csrf.admite(peticion):
            return texto(403, "token CSRF ausente o inválido")
        if self.idempotencia is not None and not isinstance(accion, Aviso):
            accion = partial(self.idempotencia.atender, partial(self._correr, accion))
        return self._correr(accion, peticion)

    def _correr(self, accion, peticion):
        try:
            return como_respuesta(accion(peticion))
        except Exception as fallo:
            return self._recuperar(peticion, fallo)

    def _recuperar(self, peticion, fallo):
        manejador = next((self.manejadores[t] for t in type(fallo).__mro__
                          if t in self.manejadores), None)
        if isinstance(fallo, _Agotado):
            raise fallo
        if manejador is not None:
            try:
                return como_respuesta(manejador(peticion, fallo))
            except Exception as otro:
                raise _Agotado() from otro
        if isinstance(fallo, Rechazo):
            return texto(fallo.estado, fallo.motivo)
        raise fallo

    def escuchar(self, puerto=None, anfitrion="127.0.0.1"):
        if puerto is None:
            puerto = puerto_del_entorno()
        try:
            oyente = socket.create_server((anfitrion, puerto))
        except OSError as fallo:
            if fallo.errno == errno.EADDRINUSE:
                raise OSError(fallo.errno, f"no se puede escuchar en {anfitrion}:{puerto}: "
                                           "el puerto está ocupado") from fallo
            raise
        principal = threading.current_thread() is threading.main_thread()
        if principal:
            anterior = signal.signal(signal.SIGTERM, lambda *_: self.parado.set())
        try:
            self._aceptar(oyente)
            if principal:
                self._terminar()
        finally:
            if principal:
                signal.signal(signal.SIGTERM, anterior or signal.SIG_DFL)

    def _aceptar(self, oyente):
        with oyente:
            oyente.settimeout(0.2)
            self.puerto = oyente.getsockname()[1]
            self.listo.set()
            while not self.parado.is_set():
                try:
                    conexion, _ = oyente.accept()
                except TimeoutError:
                    continue
                except OSError as fallo:
                    if fallo.errno in SIN_RECURSOS:
                        time.sleep(0.1)
                    continue
                self._repartir(conexion)

    def _terminar(self):
        limite = time.monotonic() + self.margen_apagado
        for conexion in list(self.ociosas):
            _soltar(conexion)
        for conexion in list(self.multiples):
            conexion.avisar()
        for _ in range(self.maximo_conexiones):
            if not self.cupo.acquire(timeout=max(0, limite - time.monotonic())):
                break
        self.cerrar()

    def cerrar(self):
        self.parado.set()
        for sumidero in (self.registro, self.acceso):
            if sumidero is not None:
                sumidero.cerrar()

    def _repartir(self, conexion):
        if not self.cupo.acquire(blocking=False):
            self._despedir(conexion)
            return
        try:
            threading.Thread(target=self._atender, args=(conexion,), daemon=True).start()
        except RuntimeError:
            self.cupo.release()
            conexion.close()

    def _despedir(self, conexion):
        if not self.rechazos.acquire(blocking=False):
            conexion.close()
            return
        respuesta = self._blindar(texto(503, "demasiadas conexiones"))

        def despedida():
            try:
                _rechazar(conexion, respuesta)
            finally:
                self.rechazos.release()
        try:
            threading.Thread(target=despedida, daemon=True).start()
        except RuntimeError:
            self.rechazos.release()
            conexion.close()

    def _atender(self, conexion):
        segura = False
        try:
            cliente = conexion.getpeername()[0]
            if self.tls is not None:
                conexion = self.tls.wrap_socket(conexion, server_side=True, do_handshake_on_connect=False)
                conexion.settimeout(self.plazo_cabecera)
                conexion.do_handshake()
                segura = True
                if conexion.selected_alpn_protocol() == "h2":
                    self._h2(conexion, None, None, cliente, segura=True, esperar_preambulo=True)
                    return
            reloj = _Plazo(conexion, self.espera)
            with io.BufferedReader(reloj) as entrada:
                seguir = self._una(conexion, reloj, entrada, cliente, True, segura)
                while seguir and self._ociosa(conexion, reloj, entrada):
                    seguir = self._una(conexion, reloj, entrada, cliente, False, segura)
        except TimeoutError:
            _abortar(conexion)
        except (OSError, ssl.SSLError):
            pass
        finally:
            conexion.close()
            self.cupo.release()

    def _ociosa(self, conexion, reloj, entrada):
        reloj.espera = self.inactividad
        reloj.limite = time.monotonic() + self.inactividad
        try:
            return self._aguardar(conexion, entrada)
        except TimeoutError:
            return False
        finally:
            reloj.espera = self.espera

    def _aguardar(self, conexion, entrada):
        self.ociosas.add(conexion)
        try:
            if self.parado.is_set():
                _soltar(conexion)
            return bool(entrada.peek(1))
        finally:
            self.ociosas.discard(conexion)

    def _una(self, conexion, reloj, entrada, cliente, primera, segura=False):
        reloj.limite = time.monotonic() + self.plazo_cabecera
        peticion, inicio = None, time.monotonic()
        try:
            if primera and not self._aguardar(conexion, entrada):
                return False
            peticion = leer_cabecera(entrada)
            if peticion is None:
                return False
            inicio = time.monotonic()
            peticion.cliente = cliente
            peticion.segura = segura
            tope = self.tope(peticion)
            forma = encuadre(peticion, tope)
            reloj.limite = time.monotonic() + self.plazo_cuerpo
            expect = peticion.cabecera("expect")
            if expect is not None:
                if expect.lower() != "100-continue":
                    raise Rechazo(417, "Expect no admitido")
                if peticion.version == "HTTP/1.1" and forma != 0:
                    conexion.settimeout(self.espera)
                    conexion.sendall(b"HTTP/1.1 100 Continue\r\n\r\n")
            leer_cuerpo(entrada, peticion, forma, tope)
        except Rechazo as rechazo:
            if isinstance(rechazo, Preambulo) and primera and not segura and entrada.read(8) == PREAMBULO[16:]:
                self._h2(conexion, reloj, entrada, cliente)
            else:
                self._cortar(conexion, peticion, inicio, texto(rechazo.estado, rechazo.motivo))
            return False
        except TimeoutError:
            self._cortar(conexion, peticion, inicio, texto(408, "la petición tardó demasiado"))
            return False
        ajustes = None if segura else ascenso(peticion)
        if ajustes is not None:
            self._h2(conexion, reloj, entrada, cliente, peticion, ajustes)
            return False
        seguir = peticion.persistente() and not self.parado.is_set()
        modo = "close" if not seguir else "keep-alive" if peticion.version == "HTTP/1.0" else None
        respuesta, datos = self._contestar(peticion, inicio, lambda respuesta, sin_cuerpo: serializar(
            respuesta, sin_cuerpo, modo))
        if datos is None:
            datos, seguir = serializar(respuesta, conexion="close"), False
        with memoryview(datos) as vista:
            for desde in range(0, len(vista), AVANCE):
                conexion.settimeout(self.espera)
                conexion.sendall(vista[desde:desde + AVANCE])
        return seguir

    def _contestar(self, peticion, inicio, preparar):
        sin_cuerpo = peticion.verbo == "HEAD"
        try:
            respuesta = self.responder(peticion)
            comprobar(respuesta)
            datos = preparar(respuesta, sin_cuerpo)
        except Exception as fallo:
            self.registro.escribir("ERROR", "cero", "{} {}: respuesta imposible de enviar",
                                   peticion.verbo, peticion.camino, excepcion=fallo)
            respuesta, datos = self._blindar(texto(500, "error interno")), None
        self._observar(peticion, inicio, respuesta, sin_cuerpo and datos is not None)
        return respuesta, datos

    def _h2(self, conexion, reloj, entrada, cliente, primera=None, ajustes=b"",
            segura=False, esperar_preambulo=False):
        if reloj is not None:
            reloj.drenado = True
        resto = b"" if entrada is None else entrada.read1()
        multiple = Conexion(self, conexion, cliente, resto, primera, ajustes,
                            segura=segura, esperar_preambulo=esperar_preambulo)
        self.multiples.add(multiple)
        try:
            multiple.correr()
        finally:
            self.multiples.discard(multiple)

    def _cortar(self, conexion, peticion, inicio, respuesta):
        respuesta = self._blindar(respuesta)
        if peticion is not None:
            self._observar(peticion, inicio, respuesta, False)
        _rechazar(conexion, respuesta)

    def _observar(self, peticion, inicio, respuesta, sin_cuerpo):
        enviados = 0 if sin_cuerpo or respuesta.estado in (204, 304) else len(respuesta.cuerpo)
        if self.metricas is not None:
            milisegundos = (time.monotonic() - inicio) * 1000
            self.metricas.anotar(peticion.patron, peticion.camino, respuesta.estado, milisegundos)
        if self.acceso is not None:
            self.acceso.anotar(peticion, respuesta.estado, enviados)


def contexto_tls(certificado, clave):
    ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    ctx.minimum_version = ssl.TLSVersion.TLSv1_2
    ctx.load_cert_chain(certfile=certificado, keyfile=clave)
    ctx.set_alpn_protocols(["h2", "http/1.1"])
    return ctx


def servidor(**ajustes):
    return Servidor(**ajustes)


def puerto_del_entorno():
    valor = os.environ.get("PUERTO", "8080")
    if not re.fullmatch("[0-9]{1,5}", valor) or not 0 < int(valor) <= 65535:
        raise ValueError(f"PUERTO tiene que ser un número de 1 a 65535, y es {valor!r}")
    return int(valor)


class _Agotado(Exception):
    pass


def _envolver(capa, siguiente):
    return lambda peticion: como_respuesta(capa(peticion, siguiente))


def _positivos(**ajustes):
    for nombre, valor in ajustes.items():
        if not valor > 0:
            raise ValueError(f"{nombre} tiene que ser mayor que 0, y es {valor}")


def _abortar(conexion):
    with contextlib.suppress(OSError):
        conexion.setsockopt(socket.SOL_SOCKET, socket.SO_LINGER, struct.pack("ii", 1, 0))


def _soltar(conexion):
    try:
        with selectors.DefaultSelector() as selector:
            selector.register(conexion, selectors.EVENT_READ)
            if not selector.select(0):
                conexion.shutdown(socket.SHUT_RD)
    except (OSError, ValueError):
        pass


def _rechazar(conexion, respuesta, espera=1):
    limite = time.monotonic() + espera
    try:
        conexion.settimeout(espera)
        conexion.sendall(serializar(respuesta, conexion="close"))
        try:
            conexion.shutdown(socket.SHUT_WR)
        except (OSError, ValueError):
            pass
        while (resta := limite - time.monotonic()) > 0:
            conexion.settimeout(resta)
            if not conexion.recv(65536):
                break
    except OSError:
        pass
    finally:
        conexion.close()
