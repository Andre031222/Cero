import base64
import socket
import struct
import threading
import time
import unittest

from cero.hpack import CALMA, COMPRESION, Decodificador, codificar
from cero.http2 import (ACK, CANCELADO, CONTINUATION, CONTROL_DE_FLUJO, DATA, FIN_CABECERAS,
                        FIN_FLUJO, FLUJO_CERRADO, FLUJOS, GOAWAY, HEADERS, LISTA, NINGUNO, PING,
                        PREAMBULO, PRIORIDAD, PRIORITY, PROTOCOLO, PUSH_PROMISE, RECHAZADO,
                        RST_STREAM, SETTINGS, TAMANO, TRAMA, WINDOW_UPDATE, trama, peticion_de)
from cero.observabilidad import Metricas
from cero.peticion import Rechazo
from cero.respuesta import Respuesta
from cero.servidor import Servidor

VENTANA_INICIAL, MAX_FLUJOS, MAX_LISTA = 0x4, 0x3, 0x6
CONTADAS = []


def ajuste(id, valor):
    return struct.pack(">HI", id, valor)


def bloque(camino="/", verbo="GET", extra=()):
    return codificar([(":method", verbo), (":scheme", "http"), (":path", camino),
                      (":authority", "x"), *extra])


def cab(flujo, carga, banderas=FIN_FLUJO | FIN_CABECERAS):
    return trama(HEADERS, banderas, flujo, carga)


def datos(flujo, carga, banderas=FIN_FLUJO):
    return trama(DATA, banderas, flujo, carga)


def ventana(flujo, incremento):
    return trama(WINDOW_UPDATE, 0, flujo, struct.pack(">I", incremento))


def anular(flujo, codigo=CANCELADO):
    return trama(RST_STREAM, 0, flujo, struct.pack(">I", codigo))


def servidor_de_prueba(**ajustes):
    r = Servidor(**ajustes)
    r.ruta("GET", "/", lambda p: "ok")
    r.ruta("GET", "/eco", lambda p: p.cuerpo)
    r.ruta("POST", "/eco", lambda p: p.cuerpo)
    r.ruta("GET", "/grande", lambda p: b"x" * (1 << 20))
    r.ruta("GET", "/tres", lambda p: b"x" * (3 << 20))
    r.ruta("GET", "/lento", lambda p: time.sleep(float(p.consulta or "0.3")))
    r.ruta("POST", "/lento", lambda p: time.sleep(float(p.consulta or "0.3")))
    r.ruta("POST", "/contar", lambda p: CONTADAS.append(p.cuerpo))
    r.ruta("GET", "/cabeceras", lambda p: {n: v for n, v in p.cabeceras})
    r.ruta("GET", "/mayus", lambda p: Respuesta(200, [("X-Mayus", "1"), ("Connection", "close"),
                                                         ("Keep-Alive", "5"), ("Upgrade", "h2c"),
                                                         ("Transfer-Encoding", "chunked")], b"m"))
    r.ruta("GET", "/enorme", lambda p: Respuesta(200, [("x-enorme", "e" * 40000)], b"e"))
    r.ruta("GET", "/sesion", sesion)
    return r


def sesion(peticion):
    actual = peticion.sesion()
    if actual is not None:
        return "vista " + str(actual.leer("n"))
    peticion.abrir_sesion().poner("n", "7")
    return "nueva"


def arrancar(prueba, **ajustes):
    servidor = servidor_de_prueba(**ajustes)
    hilo = threading.Thread(target=servidor.escuchar, args=(0,), daemon=True)
    hilo.start()
    servidor.listo.wait(5)
    prueba.addCleanup(hilo.join, 5)
    prueba.addCleanup(servidor.cerrar)
    return servidor


class Flujo:

    def __init__(self):
        self.estado = None
        self.cabeceras = {}
        self.cuerpo = bytearray()
        self.fin = False
        self.corte = None
        self.tramas = []


class Cliente:

    def __init__(self, puerto, ajustes=b"", inicio=None, leer_settings=True):
        self.s = socket.create_connection(("127.0.0.1", puerto), timeout=5)
        self.buf = bytearray()
        self.hpack = Decodificador(4096, 1 << 20)
        self.flujos = {}
        self.adios = None
        self.cerrada = False
        self.tramas = []
        self.pendiente = None
        self.credito = False
        self.envio = {}
        self.s.sendall(PREAMBULO + trama(SETTINGS, 0, 0, ajustes) if inicio is None else inicio)
        if leer_settings:
            primera = self.leer(5)
            assert primera is not None and primera[0] == SETTINGS, primera
            self.ajustes = {struct.unpack(">H", primera[3][i:i + 2])[0]: struct.unpack(">I", primera[3][i + 2:i + 6])[0]
                            for i in range(0, len(primera[3]), 6)}
            self.mandar(trama(SETTINGS, ACK, 0))

    def mandar(self, *octetos):
        try:
            self.s.sendall(b"".join(octetos))
        except OSError:
            self.cerrada = True

    def flujo(self, id):
        return self.flujos.setdefault(id, Flujo())

    def leer(self, segundos=3):
        hasta = time.monotonic() + segundos
        while len(self.buf) < 9 or len(self.buf) < 9 + int.from_bytes(self.buf[:3]):
            queda = hasta - time.monotonic()
            if queda <= 0 or self.cerrada:
                return None
            self.s.settimeout(queda)
            try:
                trozo = self.s.recv(65536)
            except TimeoutError:
                return None
            except OSError:
                trozo = b""
            if not trozo:
                self.cerrada = True
                return None
            self.buf += trozo
        largo = int.from_bytes(self.buf[:3])
        t = (self.buf[3], self.buf[4], int.from_bytes(self.buf[5:9]) & 0x7FFFFFFF, bytes(self.buf[9:9 + largo]))
        del self.buf[:9 + largo]
        self.anotar(*t)
        return t

    def anotar(self, tipo, banderas, id, carga):
        self.tramas.append((tipo, banderas, id, carga))
        if tipo == GOAWAY:
            self.adios = struct.unpack(">I", carga[4:8])[0]
            return
        if tipo == WINDOW_UPDATE:
            self.envio[id] = self.envio.get(id, 65535) + struct.unpack(">I", carga)[0]
        if not id:
            return
        flujo = self.flujo(id)
        flujo.tramas.append(tipo)
        if tipo == RST_STREAM:
            flujo.corte = struct.unpack(">I", carga)[0]
        elif tipo in (HEADERS, CONTINUATION):
            self.pendiente = (self.pendiente or b"") + carga
            if banderas & FIN_CABECERAS:
                campos = dict(self.hpack.decodificar(self.pendiente))
                self.pendiente = None
                flujo.estado = int(campos.pop(":status"))
                flujo.cabeceras = campos
            flujo.fin = flujo.fin or bool(tipo == HEADERS and banderas & FIN_FLUJO)
        elif tipo == DATA:
            flujo.cuerpo += carga
            flujo.fin = bool(banderas & FIN_FLUJO)
            if self.credito and carga:
                self.mandar(ventana(0, len(carga)), ventana(id, len(carga)))

    def subir(self, id, cuerpo, segundos=10):
        flujo, mandados = self.flujo(id), 0
        hasta = time.monotonic() + segundos
        while mandados < len(cuerpo) and flujo.estado is None and flujo.corte is None and self.adios is None:
            n = min(TRAMA, len(cuerpo) - mandados, self.envio.get(0, 65535), self.envio.get(id, 65535))
            if not n:
                if time.monotonic() >= hasta or self.cerrada:
                    return mandados
                self.leer(0.2)
                continue
            fin = FIN_FLUJO if mandados + n == len(cuerpo) else 0
            self.mandar(datos(id, cuerpo[mandados:mandados + n], fin))
            mandados += n
            self.envio[0] = self.envio.get(0, 65535) - n
            self.envio[id] = self.envio.get(id, 65535) - n
        return mandados

    def esperar(self, condicion, segundos=3):
        hasta = time.monotonic() + segundos
        while not condicion():
            if self.cerrada or time.monotonic() >= hasta:
                return False
            self.leer(hasta - time.monotonic())
        return True

    def respuesta(self, id, segundos=5):
        flujo = self.flujo(id)
        self.esperar(lambda: flujo.fin or flujo.corte is not None or self.adios is not None, segundos)
        return flujo

    def goaway(self, segundos=3):
        self.esperar(lambda: self.adios is not None, segundos)
        return self.adios

    def corte(self, id, segundos=3):
        flujo = self.flujo(id)
        self.esperar(lambda: flujo.corte is not None or self.adios is not None, segundos)
        return flujo.corte

    def cerrar(self):
        self.s.close()


class Base(unittest.TestCase):

    ajustes = {}

    def setUp(self):
        self.servidor = arrancar(self, **self.ajustes)

    def cliente(self, ajustes=b""):
        c = Cliente(self.servidor.puerto, ajustes)
        self.addCleanup(c.cerrar)
        return c

    def rompe(self, octetos, codigo, ajustes=b""):
        c = self.cliente(ajustes)
        c.mandar(octetos)
        self.assertEqual(c.goaway(), codigo, [t[0] for t in c.tramas])
        return c

    def corta(self, octetos, id, codigo, ajustes=b""):
        c = self.cliente(ajustes)
        c.mandar(octetos)
        self.assertEqual(c.corte(id), codigo)
        self.assertIsNone(c.adios)
        c.mandar(cab(id + 2, bloque()))
        self.assertEqual(c.respuesta(id + 2).estado, 200, "la conexión sigue atendiendo")
        return c


class ErroresDeConexion(Base):

    def test_h2_001_un_preambulo_que_no_es_no_se_atiende(self):
        with socket.create_connection(("127.0.0.1", self.servidor.puerto), timeout=5) as s:
            s.sendall(b"PRI * HTTP/2.0\r\n\r\nXX\r\n\r\n")
            self.assertTrue(s.recv(100).startswith(b"HTTP/1.1 505"))

    def test_h2_001_el_preambulo_solo_vale_al_principio_de_la_conexion(self):
        with socket.create_connection(("127.0.0.1", self.servidor.puerto), timeout=5) as s:
            s.sendall(b"GET / HTTP/1.1\r\nHost: x\r\n\r\n")
            self.assertTrue(s.recv(1000).startswith(b"HTTP/1.1 200"))
            s.sendall(PREAMBULO)
            self.assertTrue(s.recv(100).startswith(b"HTTP/1.1 505"))

    def test_h2_001_tras_el_ascenso_un_preambulo_malo_es_un_goaway(self):
        ascenso = (b"GET / HTTP/1.1\r\nHost: x\r\nConnection: Upgrade, HTTP2-Settings\r\nUpgrade: h2c\r\n"
                   b"HTTP2-Settings: AAQAAP__\r\n\r\n")
        c = Cliente(self.servidor.puerto, inicio=ascenso, leer_settings=False)
        self.addCleanup(c.cerrar)
        while b"\r\n\r\n" not in c.buf:
            c.buf += c.s.recv(4096)
        cabeza, _, resto = bytes(c.buf).partition(b"\r\n\r\n")
        self.assertTrue(cabeza.startswith(b"HTTP/1.1 101"))
        c.buf = bytearray(resto)
        c.mandar(b"PRI * HTTP/2.0\r\n\r\nSM\r\n\r\r")
        self.assertEqual(c.goaway(), PROTOCOLO)

    def test_h2_002_settings_sobre_un_flujo(self):
        self.rompe(trama(SETTINGS, 0, 1, b""), PROTOCOLO)

    def test_h2_003_settings_que_no_es_multiplo_de_seis(self):
        self.rompe(trama(SETTINGS, 0, 0, b"12345"), TAMANO)
        self.rompe(trama(SETTINGS, ACK, 0, ajuste(4, 1)), TAMANO)

    def test_h2_004_data_sobre_el_flujo_0(self):
        self.rompe(datos(0, b"x"), PROTOCOLO)

    def test_h2_005_headers_sobre_el_flujo_0(self):
        self.rompe(cab(0, bloque()), PROTOCOLO)

    def test_h2_006_headers_sobre_un_flujo_par(self):
        self.rompe(cab(2, bloque()), PROTOCOLO)

    def test_h2_007_un_identificador_que_no_avanza(self):
        self.rompe(cab(5, bloque()) + cab(3, bloque()), PROTOCOLO)

    def test_h2_008_continuation_sin_headers(self):
        self.rompe(trama(CONTINUATION, FIN_CABECERAS, 1, bloque()), PROTOCOLO)
        self.rompe(cab(1, bloque()) + trama(CONTINUATION, FIN_CABECERAS, 1, b""), PROTOCOLO)

    def test_h2_009_push_promise_de_un_cliente(self):
        self.rompe(trama(PUSH_PROMISE, FIN_CABECERAS, 1, struct.pack(">I", 2) + bloque()), PROTOCOLO)

    def test_h2_010_ping_que_no_mide_ocho(self):
        self.rompe(trama(PING, 0, 0, b"corto"), TAMANO)

    def test_h2_011_ping_sobre_un_flujo(self):
        self.rompe(trama(PING, 0, 1, b"12345678"), PROTOCOLO)

    def test_h2_012_window_update_que_no_mide_cuatro(self):
        self.rompe(trama(WINDOW_UPDATE, 0, 0, b"abc"), TAMANO)

    def test_h2_013_incremento_cero_sobre_la_conexion(self):
        self.rompe(ventana(0, 0), PROTOCOLO)
        self.corta(cab(1, bloque("/grande")) + ventana(1, 0), 1, PROTOCOLO, ajuste(VENTANA_INICIAL, 0))

    def test_h2_014_una_trama_mayor_que_el_maximo(self):
        self.rompe(trama(DATA, 0, 1, b"x" * (TRAMA + 1)), TAMANO)
        c = self.cliente()
        c.mandar(cab(1, bloque("/eco", "POST"), FIN_CABECERAS), datos(1, b"x" * TRAMA))
        self.assertEqual(len(c.respuesta(1).cuerpo), TRAMA)

    def test_h2_015_un_indice_fuera_de_la_tabla_rompe_la_conexion(self):
        self.rompe(cab(1, b"\x82\x86\x84\xbe"), COMPRESION)

    def test_h2_016_eos_en_una_cabecera_rompe_la_conexion(self):
        self.rompe(cab(1, b"\x82\x86\x84\x01\x84\xff\xff\xff\xff"), COMPRESION)

    def test_h2_017_un_segundo_bloque_sin_fin_de_flujo(self):
        self.rompe(cab(1, bloque("/eco", "POST"), FIN_CABECERAS) + cab(1, codificar([("x-a", "1")]), FIN_CABECERAS),
                   PROTOCOLO)

    def test_h2_045_window_update_sobre_un_flujo_que_no_ha_existido(self):
        self.rompe(ventana(7, 1), PROTOCOLO)

    def test_h2_049_priority_sobre_el_flujo_0(self):
        self.rompe(trama(PRIORITY, 0, 0, struct.pack(">IB", 1, 15)), PROTOCOLO)

    def test_h2_048_el_goaway_se_puede_leer_aunque_quede_entrada_sin_leer(self):
        c = self.cliente()
        c.mandar(trama(SETTINGS, 0, 1, b"") + trama(PING, 0, 0, b"12345678") * 20000)
        self.assertEqual(c.goaway(), PROTOCOLO)


class ErroresDeFlujo(Base):

    def test_h2_018_un_metodo_no_implementado_corta_el_flujo(self):
        c = self.cliente()
        c.mandar(cab(1, bloque("/", "BREW")))
        self.assertEqual(c.respuesta(1).estado, 501)
        c.mandar(cab(3, bloque()))
        self.assertEqual((c.respuesta(3).estado, bytes(c.respuesta(3).cuerpo)), (200, b"ok"))
        self.assertIsNone(c.adios)

    def test_h2_019_un_nombre_con_mayusculas_es_malformado(self):
        self.corta(cab(1, bloque(extra=[("X-Grande", "1")])), 1, PROTOCOLO)

    def test_h2_020_faltan_pseudo_campos(self):
        for falta in (":method", ":scheme", ":path"):
            with self.subTest(falta=falta):
                campos = [(":method", "GET"), (":scheme", "http"), (":path", "/")]
                self.corta(cab(1, codificar([c for c in campos if c[0] != falta])), 1, PROTOCOLO)

    def test_h2_021_un_path_vacio_es_malformado(self):
        self.corta(cab(1, bloque("")), 1, PROTOCOLO)

    def test_h2_022_un_pseudo_campo_repetido_es_malformado(self):
        self.corta(cab(1, bloque(extra=[]) + codificar([(":path", "/")])), 1, PROTOCOLO)

    def test_h2_023_un_pseudo_campo_tras_uno_normal_es_malformado(self):
        self.corta(cab(1, codificar([(":method", "GET"), ("x-a", "1"), (":scheme", "http"), (":path", "/")])),
                   1, PROTOCOLO)

    def test_h2_024_un_pseudo_campo_desconocido_es_malformado(self):
        self.corta(cab(1, codificar([(":method", "GET"), (":scheme", "http"), (":path", "/"), (":inventado", "1")])),
                   1, PROTOCOLO)

    def test_h2_025_una_cabecera_de_conexion_es_malformada(self):
        for nombre in ("connection", "keep-alive", "proxy-connection", "transfer-encoding", "upgrade"):
            with self.subTest(nombre=nombre):
                self.corta(cab(1, bloque(extra=[(nombre, "x")])), 1, PROTOCOLO)

    def test_h2_026_te_que_no_es_trailers_es_malformado(self):
        self.corta(cab(1, bloque(extra=[("te", "gzip")])), 1, PROTOCOLO)
        c = self.cliente()
        c.mandar(cab(1, bloque(extra=[("te", "trailers")])))
        self.assertEqual(c.respuesta(1).estado, 200)

    def test_h2_043_un_content_length_que_no_cuadra(self):
        de_mas = cab(1, bloque("/eco", "POST", [("content-length", "2")]), FIN_CABECERAS) + datos(1, b"abc")
        self.corta(de_mas, 1, PROTOCOLO)
        de_menos = cab(1, bloque("/eco", "POST", [("content-length", "5")]), FIN_CABECERAS) + datos(1, b"abc")
        self.corta(de_menos, 1, PROTOCOLO)
        c = self.cliente()
        c.mandar(cab(1, bloque("/eco", "POST", [("content-length", "3")]), FIN_CABECERAS), datos(1, b"abc"))
        self.assertEqual(bytes(c.respuesta(1).cuerpo), b"abc")

    def test_h2_044_un_flujo_que_depende_de_si_mismo(self):
        prioridad = struct.pack(">IB", 1, 15)
        self.corta(cab(1, prioridad + bloque(), FIN_FLUJO | FIN_CABECERAS | PRIORIDAD), 1, PROTOCOLO)
        self.corta(trama(PRIORITY, 0, 1, prioridad), 1, PROTOCOLO)

    def test_h2_047_cabeceras_tras_el_fin_de_flujo(self):
        self.corta(cab(1, bloque("/lento")) + cab(1, bloque()), 1, FLUJO_CERRADO)


class Comportamiento(Base):

    def test_h2_027_el_servidor_abre_con_sus_settings(self):
        c = self.cliente()
        self.assertEqual(c.tramas[0][0], SETTINGS)
        self.assertEqual((c.ajustes[2], c.ajustes[MAX_FLUJOS], c.ajustes[MAX_LISTA]), (0, FLUJOS, LISTA))

    def test_h2_028_ping_vuelve_con_la_misma_carga(self):
        c = self.cliente()
        c.mandar(trama(PING, 0, 0, b"cero1234"))
        self.assertTrue(c.esperar(lambda: c.tramas[-1][0] == PING))
        self.assertEqual(c.tramas[-1][1:], (ACK, 0, b"cero1234"))

    def test_h2_029_los_flujos_se_atienden_en_paralelo(self):
        c = self.cliente()
        inicio = time.monotonic()
        c.mandar(*(cab(id, bloque("/lento?0.4")) for id in range(1, 17, 2)))
        for id in range(1, 17, 2):
            self.assertEqual(c.respuesta(id).estado, 204)
        self.assertLess(time.monotonic() - inicio, 1.5)

    def test_h2_030_un_flujo_anulado_no_afecta_a_los_demas(self):
        c = self.cliente()
        c.mandar(cab(1, bloque("/lento?0.3")), cab(3, bloque("/lento?0.3")), anular(1))
        self.assertEqual(c.respuesta(3).estado, 204)
        self.assertEqual(c.flujo(1).tramas, [])
        self.assertIsNone(c.adios)

    def test_h2_031_la_ventana_de_un_flujo_nuevo_es_la_negociada(self):
        c = self.cliente(ajuste(VENTANA_INICIAL, 100))
        c.mandar(cab(1, bloque("/grande")))
        self.assertTrue(c.esperar(lambda: len(c.flujo(1).cuerpo) >= 100))
        c.leer(0.3)
        self.assertEqual(len(c.flujo(1).cuerpo), 100)

    def test_h2_032_un_bloque_que_no_cabe_continua_en_continuation(self):
        c = self.cliente()
        c.mandar(cab(1, bloque("/enorme")))
        flujo = c.respuesta(1)
        self.assertEqual(flujo.estado, 200)
        self.assertIn(CONTINUATION, flujo.tramas)
        self.assertEqual(flujo.cabeceras["x-enorme"], "e" * 40000)
        self.assertTrue(all(len(t[3]) <= TRAMA for t in c.tramas))

    def test_h2_032_un_bloque_de_peticion_en_continuation_se_atiende(self):
        c = self.cliente()
        pedazo = bloque("/cabeceras", extra=[(f"x-{i}", "v" * 30) for i in range(200)])
        trozos = [pedazo[i:i + 1000] for i in range(0, len(pedazo), 1000)]
        c.mandar(cab(1, trozos[0], FIN_FLUJO),
                 *(trama(CONTINUATION, FIN_CABECERAS if i == len(trozos) - 1 else 0, 1, t)
                   for i, t in enumerate(trozos[1:], 1)))
        self.assertEqual(c.respuesta(1).estado, 200)

    def test_h2_033_los_nombres_de_la_respuesta_van_en_minuscula(self):
        c = self.cliente()
        c.mandar(cab(1, bloque("/mayus")))
        cabeceras = c.respuesta(1).cabeceras
        self.assertEqual(cabeceras["x-mayus"], "1")
        self.assertTrue(all(n == n.lower() for n in cabeceras))

    def test_h2_034_las_cabeceras_de_conexion_no_salen(self):
        c = self.cliente()
        c.mandar(cab(1, bloque("/mayus")))
        cabeceras = c.respuesta(1).cabeceras
        for nombre in ("connection", "keep-alive", "upgrade", "transfer-encoding"):
            self.assertNotIn(nombre, cabeceras)
        self.assertEqual(cabeceras["content-length"], "1")

    def test_h2_035_los_trailers_se_decodifican_aunque_se_descarten(self):
        c = self.cliente()
        trailers = b"\x40\x03x-t\x01v"
        c.mandar(cab(1, bloque("/eco", "POST"), FIN_CABECERAS), datos(1, b"hola", 0), cab(1, trailers))
        self.assertEqual(bytes(c.respuesta(1).cuerpo), b"hola")
        c.mandar(cab(3, bloque("/cabeceras") + b"\xbe"))
        self.assertIn('"x-t":"v"', c.respuesta(3).cuerpo.decode())

    def test_h2_035_unos_trailers_con_pseudo_campos_cortan_el_flujo(self):
        c = self.cliente()
        c.mandar(cab(1, bloque("/eco", "POST"), FIN_CABECERAS), cab(1, codificar([(":path", "/")])))
        self.assertEqual(c.corte(1), PROTOCOLO)

    def test_h2_040_no_se_manda_mas_que_la_ventana(self):
        c = self.cliente(ajuste(VENTANA_INICIAL, 1 << 20))
        c.mandar(cab(1, bloque("/grande")))
        self.assertTrue(c.esperar(lambda: len(c.flujo(1).cuerpo) >= 65535))
        c.leer(0.3)
        self.assertEqual(len(c.flujo(1).cuerpo), 65535, "la ventana de la conexión es 65 535")
        c.mandar(ventana(0, 10))
        self.assertTrue(c.esperar(lambda: len(c.flujo(1).cuerpo) >= 65545))
        c.leer(0.3)
        self.assertEqual(len(c.flujo(1).cuerpo), 65545)

    def test_h2_041_una_ventana_por_encima_de_2_31(self):
        self.rompe(ventana(0, 0x7FFFFFFF), CONTROL_DE_FLUJO)
        self.corta(cab(1, bloque("/grande")) + ventana(1, 0x7FFFFFFF), 1, CONTROL_DE_FLUJO,
                   ajuste(VENTANA_INICIAL, 1))

    def test_h2_042_los_ajustes_del_cliente_no_mueven_los_topes(self):
        c = self.rompe(cab(1, bloque(extra=[("x-a", "v" * 9000), ("x-b", "v" * 9000)])), CALMA,
                       ajuste(MAX_LISTA, 0xFFFFFFFF) + ajuste(MAX_FLUJOS, 0xFFFFFFFF))
        self.assertEqual(c.ajustes[MAX_LISTA], LISTA)

    def test_h2_046_el_tope_de_flujos_cuenta_los_que_esperan_respuesta(self):
        c = self.cliente()
        c.mandar(*(cab(id, bloque("/lento?1")) for id in range(1, 2 * FLUJOS, 2)))
        c.mandar(cab(2 * FLUJOS + 1, bloque()))
        self.assertEqual(c.corte(2 * FLUJOS + 1), RECHAZADO)
        self.assertEqual(c.respuesta(1).estado, 204)

    def test_la_peticion_llega_como_en_http1(self):
        c = self.cliente()
        c.mandar(cab(1, bloque("/cabeceras?a=1", extra=[("cookie", "a=1"), ("cookie", "b=2"), ("x-a", "z")])))
        cuerpo = c.respuesta(1).cuerpo.decode()
        self.assertIn('"cookie":"a=1; b=2"', cuerpo)
        self.assertIn('"host":"x"', cuerpo)
        c.mandar(cab(3, bloque("/eco", "HEAD")))
        flujo = c.respuesta(3)
        self.assertEqual((flujo.estado, bytes(flujo.cuerpo), flujo.cabeceras["content-length"]), (200, b"", "0"))

    def test_una_descarga_de_un_mib_llega_entera(self):
        c = self.cliente()
        c.credito = True
        c.mandar(cab(1, bloque("/grande")))
        self.assertEqual(len(c.respuesta(1).cuerpo), 1 << 20)

    def test_una_subida_mayor_que_la_ventana_llega_entera(self):
        c = self.cliente()
        cuerpo = bytes(range(256)) * 1024
        c.mandar(cab(1, bloque("/eco", "POST"), FIN_CABECERAS))
        self.assertEqual(c.subir(1, cuerpo), len(cuerpo))
        c.credito = True
        self.assertEqual(bytes(c.respuesta(1).cuerpo), cuerpo)


class Inundaciones(Base):

    def test_h2_036_un_bloque_de_cabeceras_sin_fin(self):
        relleno = trama(CONTINUATION, 0, 1, b"\x40\x01a\x01b" * 1000)
        self.rompe(cab(1, bloque(), FIN_FLUJO) + relleno * 20, CALMA)

    def test_h2_036_continuation_vacios_en_bucle(self):
        self.rompe(cab(1, bloque(), FIN_FLUJO) + trama(CONTINUATION, 0, 1, b"") * 200, CALMA)

    def test_h2_037_abrir_y_anular_en_bucle(self):
        self.rompe(b"".join(cab(id, bloque()) + anular(id) for id in range(1, 500, 2)), CALMA)

    def test_h2_038_control_sin_abrir_flujos(self):
        self.rompe(trama(PING, 0, 0, b"12345678") * 1100, CALMA)
        self.rompe(trama(SETTINGS, 0, 0, b"") * 1100, CALMA)
        self.rompe(trama(0xEE, 0, 0, b"") * 1100, CALMA)

    def test_h2_038_el_credito_que_no_mueve_datos_es_control_aunque_haya_un_flujo_vivo(self):
        c = self.cliente(ajuste(VENTANA_INICIAL, 0))
        c.mandar(cab(1, bloque("/grande")))
        self.assertTrue(c.esperar(lambda: c.flujo(1).estado == 200))
        c.mandar(ventana(0, 1) * 1500)
        self.assertEqual(c.goaway(), CALMA)

    def test_h2_038_el_credito_de_una_descarga_no_es_control(self):
        c = self.cliente(ajuste(VENTANA_INICIAL, 1))
        c.mandar(cab(1, bloque("/grande")))
        while c.adios is None and not c.flujo(1).fin and len(c.flujo(1).cuerpo) < 1500:
            c.mandar(ventana(0, 1), ventana(1, 1))
            c.leer(1)
        self.assertIsNone(c.adios)
        self.assertGreaterEqual(len(c.flujo(1).cuerpo), 1500)

    def test_h2_038_los_flujos_rechazados_no_reinician_el_control(self):
        c = self.cliente()
        c.mandar(*(cab(id, bloque("/lento?1")) for id in range(1, 2 * FLUJOS, 2)))
        siguiente = 2 * FLUJOS + 1
        for _ in range(3):
            c.mandar(trama(PING, 0, 0, b"12345678") * 400, cab(siguiente, bloque()))
            siguiente += 2
        self.assertEqual(c.goaway(), CALMA)

    def test_h2_039_una_lista_que_se_expande_rompe_la_conexion(self):
        bloque_grande = bloque() + b"\x40\x03big\x7f\xe9\x06" + b"a" * 1000 + b"\xbe" * 100
        self.rompe(cab(1, bloque_grande), CALMA)

    def test_h2_050_mas_de_256_campos_rompen_la_conexion(self):
        c = self.cliente()
        c.mandar(cab(1, bloque() + b"\x40\x06cookie\x03a=1" + b"\xbe" * 251))
        self.assertEqual(c.respuesta(1).estado, 200)
        self.rompe(cab(1, bloque() + b"\x40\x06cookie\x03a=1" + b"\xbe" * 252), CALMA)

    def test_h2_051_la_lista_anunciada_es_la_que_se_aplica(self):
        c = self.cliente()
        coste_base = sum(len(n) + len(v) + 32 for n, v in Decodificador().decodificar(bloque()))
        valor = "v" * 4000
        caben = (c.ajustes[MAX_LISTA] - coste_base) // (3 + len(valor) + 32)
        c.mandar(cab(1, bloque() + b"\x40" + codificar([("x-a", valor)])[1:] + b"\xbe" * (caben - 1)))
        self.assertEqual(c.respuesta(1).estado, 200)
        self.rompe(cab(1, bloque() + b"\x40" + codificar([("x-a", valor)])[1:] + b"\xbe" * caben), CALMA)


class Plazos(Base):

    ajustes = {"espera": 0.5, "inactividad": 0.6, "plazo_cabecera": 0.5, "plazo_cuerpo": 0.5,
               "en_vuelo": 1536 * 1024, "limite_cuerpo": 100_000}

    def test_h2_052_ventana_a_cero_y_goteo(self):
        c = self.cliente(ajuste(VENTANA_INICIAL, 0))
        c.mandar(cab(1, bloque("/grande")))
        inicio = time.monotonic()
        self.assertTrue(c.esperar(lambda: c.flujo(1).estado == 200))
        while c.flujo(1).corte is None and time.monotonic() - inicio < 3:
            c.mandar(ventana(1, 1))
            c.esperar(lambda: c.flujo(1).corte is not None, 0.1)
        self.assertEqual(c.flujo(1).corte, CANCELADO)
        self.assertGreaterEqual(time.monotonic() - inicio, 0.4)

    def test_h2_052_quien_da_credito_para_1_mib_por_plazo_no_se_corta(self):
        c = self.cliente(ajuste(VENTANA_INICIAL, 0))
        c.mandar(cab(1, bloque("/tres")))
        self.assertTrue(c.esperar(lambda: c.flujo(1).estado == 200))
        for _ in range(6):
            c.mandar(ventana(0, 1 << 19), ventana(1, 1 << 19))
            c.esperar(lambda: False, 0.15)
        self.assertIsNone(c.flujo(1).corte)
        self.assertEqual(len(c.flujo(1).cuerpo), 3 << 20)

    def test_http_030_una_trama_por_plazo_no_sostiene_la_respuesta(self):
        c = self.cliente(ajuste(VENTANA_INICIAL, 0))
        c.mandar(cab(1, bloque("/grande")))
        self.assertTrue(c.esperar(lambda: c.flujo(1).estado == 200))
        for _ in range(6):
            c.mandar(ventana(0, TRAMA), ventana(1, TRAMA))
            c.esperar(lambda: False, 0.2)
        self.assertEqual(c.flujo(1).corte, CANCELADO)

    def test_h2_053_lo_que_no_pide_trabajo_no_reinicia_la_inactividad(self):
        c = self.cliente()
        inicio = time.monotonic()
        sin_trabajo = (trama(PING, 0, 0, b"latido!!") + ventana(0, 1) + trama(SETTINGS, 0, 0, b"")
                       + trama(PRIORITY, 0, 3, struct.pack(">IB", 0, 15)))
        while c.adios is None and time.monotonic() - inicio < 3:
            c.mandar(sin_trabajo)
            c.esperar(lambda: c.adios is not None, 0.1)
        self.assertEqual(c.adios, NINGUNO)
        self.assertGreaterEqual(time.monotonic() - inicio, 0.5)

    def test_h2_053_una_respuesta_en_marcha_no_es_inactividad(self):
        c = self.cliente()
        c.mandar(cab(1, bloque("/lento?1.2")))
        self.assertEqual(c.respuesta(1).estado, 204)
        self.assertIsNone(c.adios)

    def test_h2_054_el_presupuesto_de_respuestas_en_vuelo(self):
        sola = self.cliente(ajuste(VENTANA_INICIAL, 0))
        sola.mandar(cab(1, bloque("/grande")))
        self.assertTrue(sola.esperar(lambda: sola.flujo(1).estado == 200))
        self.assertIsNone(sola.adios)
        c = self.cliente(ajuste(VENTANA_INICIAL, 0))
        c.mandar(*(cab(id, bloque("/grande")) for id in (1, 3, 5)))
        self.assertEqual(c.goaway(), CALMA)

    def test_h2_055_un_cuerpo_de_mas(self):
        c = self.cliente()
        c.mandar(cab(1, bloque("/eco", "POST", [("content-length", "200000")]), FIN_CABECERAS))
        self.assertEqual(c.respuesta(1).estado, 413)
        self.assertEqual(c.corte(1), NINGUNO)
        c.mandar(cab(3, bloque("/eco", "POST"), FIN_CABECERAS))
        for _ in range(8):
            c.mandar(datos(3, b"x" * TRAMA, 0))
        self.assertEqual(c.respuesta(3).estado, 413)
        self.assertEqual(c.corte(3), NINGUNO)
        c.mandar(cab(5, bloque("/eco", "POST"), FIN_CABECERAS), datos(5, b"sigue"))
        self.assertEqual(bytes(c.respuesta(5).cuerpo), b"sigue")

    def test_un_cuerpo_que_no_termina_recibe_408(self):
        c = self.cliente()
        c.mandar(cab(1, bloque("/eco", "POST"), FIN_CABECERAS), datos(1, b"a", 0))
        self.assertEqual(c.respuesta(1).estado, 408)

    def test_un_bloque_de_cabeceras_que_no_termina_rompe_la_conexion(self):
        c = self.cliente()
        c.mandar(cab(1, bloque(), FIN_FLUJO))
        self.assertEqual(c.goaway(), CALMA)


class Presupuestos(Base):

    ajustes = {"en_vuelo": 1536 * 1024, "limite_cuerpo": 400_000}

    def test_h2_054_lo_ya_mandado_no_cuenta_en_el_presupuesto(self):
        c = self.cliente(ajuste(VENTANA_INICIAL, 0))
        c.mandar(cab(1, bloque("/grande")))
        self.assertTrue(c.esperar(lambda: c.flujo(1).estado == 200))
        c.mandar(ventana(0, 800_000), ventana(1, 800_000))
        self.assertTrue(c.esperar(lambda: len(c.flujo(1).cuerpo) >= 800_000, 5))
        c.mandar(cab(3, bloque("/grande")))
        self.assertTrue(c.esperar(lambda: c.flujo(3).estado == 200 or c.adios is not None))
        self.assertIsNone(c.adios)

    def test_el_cuerpo_que_retiene_un_hilo_sigue_contando_tras_anular_su_flujo(self):
        c = self.cliente()
        cuerpo = b"x" * 390_000
        for id in (1, 3, 5, 7):
            c.mandar(cab(id, bloque("/lento?1", "POST"), FIN_CABECERAS))
            self.assertEqual(c.subir(id, cuerpo), len(cuerpo))
            c.mandar(anular(id))
        c.mandar(cab(9, bloque("/eco", "POST"), FIN_CABECERAS))
        c.subir(9, cuerpo)
        self.assertEqual(c.respuesta(9).estado, 503)
        time.sleep(1.2)
        c.mandar(cab(11, bloque("/eco", "POST"), FIN_CABECERAS))
        c.subir(11, cuerpo)
        c.credito = True
        self.assertEqual(len(c.respuesta(11).cuerpo), len(cuerpo))

    def test_h2_046_los_hilos_de_flujos_anulados_cuentan_en_el_tope(self):
        c = self.cliente()
        c.mandar(*(cab(id, bloque("/lento?1")) + anular(id) for id in range(1, 2 * FLUJOS, 2)))
        c.mandar(cab(2 * FLUJOS + 1, bloque()))
        self.assertEqual(c.corte(2 * FLUJOS + 1), RECHAZADO)
        time.sleep(1.2)
        c.mandar(cab(2 * FLUJOS + 3, bloque()))
        self.assertEqual(c.respuesta(2 * FLUJOS + 3).estado, 200)


class TrailersTardios(Base):

    ajustes = {"plazo_cuerpo": 0.3, "plazo_cabecera": 3}

    def test_unos_trailers_que_terminan_tras_el_408_no_corren_la_accion(self):
        CONTADAS.clear()
        c = self.cliente()
        trailers = codificar([("x-t", "v")])
        c.mandar(cab(1, bloque("/contar", "POST"), FIN_CABECERAS), datos(1, b"a", 0),
                 cab(1, trailers[:1], FIN_FLUJO))
        self.assertEqual(c.respuesta(1).estado, 408)
        c.mandar(trama(CONTINUATION, FIN_CABECERAS, 1, trailers[1:]))
        c.mandar(cab(3, bloque()))
        self.assertEqual(c.respuesta(3).estado, 200)
        self.assertIsNone(c.adios)
        self.assertEqual(CONTADAS, [])


class Validacion(Base):

    def test_h2_019_un_valor_con_espacio_alrededor_es_malformado(self):
        self.corta(cab(1, bloque(extra=[("x-a", " 1")])), 1, PROTOCOLO)
        self.corta(cab(1, bloque(extra=[("x-a", "1\t")])), 1, PROTOCOLO)

    def test_h2_022_dos_host_son_malformados(self):
        self.corta(cab(1, bloque(extra=[("host", "a"), ("host", "b")])), 1, PROTOCOLO)

    def test_h2_045_un_flujo_par_no_ha_existido(self):
        self.rompe(cab(3, bloque("/lento")) + anular(2), PROTOCOLO)
        self.rompe(cab(3, bloque("/lento")) + ventana(2, 1), PROTOCOLO)


class Autoridad(unittest.TestCase):

    def leer(self, *campos):
        return peticion_de([(":method", "GET"), (":scheme", "http"), (":path", "/"), *campos], "")

    def test_la_autoridad_manda_sobre_host_y_se_valida(self):
        leida = self.leer((":authority", "a.pe:80"), ("host", "otro"))
        self.assertEqual(leida.todas("host"), ["a.pe:80"])
        for campos in ([(":authority", "")], [(":authority", "a b")], [("host", "a b")]):
            with self.subTest(campos=campos):
                rechazo = self.leer(*campos)
                self.assertIsInstance(rechazo, Rechazo)
                self.assertEqual(rechazo.estado, 400)


class Ascenso(Base):

    def ascender(self, peticion):
        c = Cliente(self.servidor.puerto, inicio=peticion, leer_settings=False)
        self.addCleanup(c.cerrar)
        while b"\r\n\r\n" not in c.buf:
            trozo = c.s.recv(4096)
            if not trozo:
                break
            c.buf += trozo
        cabeza, _, resto = bytes(c.buf).partition(b"\r\n\r\n")
        c.buf = bytearray(resto)
        return cabeza, c

    def test_h2c_responde_la_primera_peticion_en_el_flujo_1(self):
        ajustes = base64.urlsafe_b64encode(ajuste(VENTANA_INICIAL, 1 << 20)).rstrip(b"=")
        cabeza, c = self.ascender(b"POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 4\r\n"
                                  b"Connection: Upgrade, HTTP2-Settings\r\nUpgrade: h2c\r\n"
                                  b"HTTP2-Settings: " + ajustes + b"\r\n\r\nhola")
        self.assertTrue(cabeza.startswith(b"HTTP/1.1 101"))
        c.mandar(PREAMBULO + trama(SETTINGS, 0, 0, b""))
        self.assertEqual(bytes(c.respuesta(1).cuerpo), b"hola")
        c.mandar(cab(3, bloque()))
        self.assertEqual(bytes(c.respuesta(3).cuerpo), b"ok")

    def cambio(self, cuerpo=b"", upgrade=b"Upgrade: h2c", conexion=b"Upgrade, HTTP2-Settings",
               ajustes=b"HTTP2-Settings: AAQAAP__", troceado=False, detras=b""):
        marco = b"Transfer-Encoding: chunked" if troceado else b"Content-Length: %d" % len(cuerpo)
        if troceado:
            cuerpo = b"%x\r\n%b\r\n0\r\n\r\n" % (len(cuerpo), cuerpo)
        lineas = [b"POST /eco HTTP/1.1", b"Host: x", marco, upgrade, b"Connection: " + conexion, ajustes]
        return self.ascender(b"\r\n".join(filter(None, lineas)) + b"\r\n\r\n" + cuerpo + detras)

    def test_h2_056_el_cuerpo_y_lo_que_llega_detras_en_la_misma_escritura(self):
        for troceado in (False, True):
            with self.subTest(troceado=troceado):
                cabeza, c = self.cambio(b"hola", troceado=troceado, detras=PREAMBULO
                                        + trama(SETTINGS, 0, 0, b"") + cab(3, bloque()))
                self.assertTrue(cabeza.startswith(b"HTTP/1.1 101"), cabeza)
                self.assertEqual(bytes(c.respuesta(1).cuerpo), b"hola")
                self.assertEqual(bytes(c.respuesta(3).cuerpo), b"ok")

    def test_h2_057_solo_cambia_con_upgrade_h2c_y_connection_que_lo_nombre(self):
        self.assertTrue(self.cambio(upgrade=b"Upgrade: H2C")[0].startswith(b"HTTP/1.1 101"))
        for caso in ({"upgrade": b"Upgrade: h2c, websocket"}, {"upgrade": b"Upgrade: h2c, h2c"},
                     {"upgrade": b"Upgrade: h2c\r\nUpgrade: websocket"}, {"upgrade": b"Upgrade: h2"},
                     {"conexion": b"Upgrade"}, {"conexion": b"HTTP2-Settings"}):
            with self.subTest(caso=caso):
                self.assertTrue(self.cambio(b"hola", **caso)[0].startswith(b"HTTP/1.1 200"))

    def test_h2_058_sin_un_http2_settings_valido_no_cambia(self):
        for valor in (b"", b"AAQAAP__AAQ=", b"AAQAAA==", b"AAQAAP_+", b"AAQAAP__A", b"AAQA", b"AAQA AP_"):
            with self.subTest(valor=valor):
                cabeza, _ = self.cambio(b"hola", ajustes=b"HTTP2-Settings: " + valor)
                self.assertTrue(cabeza.startswith(b"HTTP/1.1 200"), cabeza)
        for ajustes in (b"", b"HTTP2-Settings: AAQAAP__\r\nHTTP2-Settings: AAQAAP__"):
            with self.subTest(ajustes=ajustes):
                cabeza, _ = self.cambio(b"hola", ajustes=ajustes)
                self.assertTrue(cabeza.startswith(b"HTTP/1.1 200"), cabeza)

    def test_h2_060_un_cuerpo_de_mas_de_65535_octetos_no_cambia(self):
        for troceado in (False, True):
            for largo, estado in ((65535, b"101"), (65536, b"200")):
                with self.subTest(troceado=troceado, largo=largo):
                    cabeza, c = self.cambio(b"a" * largo, troceado=troceado)
                    self.assertTrue(cabeza.startswith(b"HTTP/1.1 " + estado), cabeza)
                    if estado == b"200":
                        while len(c.buf) < largo and (trozo := c.s.recv(65536)):
                            c.buf += trozo
                        self.assertEqual(bytes(c.buf), b"a" * largo)

    def test_h2_061_un_ajuste_imposible_cierra_con_protocol_error_tras_el_preambulo(self):
        contadas = len(CONTADAS)
        for id, valor in ((2, 2), (VENTANA_INICIAL, 1 << 31), (5, 1)):
            with self.subTest(id=id):
                carga = base64.urlsafe_b64encode(ajuste(id, valor))
                cabeza, c = self.ascender(b"POST /contar HTTP/1.1\r\nHost: x\r\nContent-Length: 1\r\n"
                                          b"Connection: Upgrade, HTTP2-Settings\r\nUpgrade: h2c\r\n"
                                          b"HTTP2-Settings: " + carga + b"\r\n\r\na")
                self.assertTrue(cabeza.startswith(b"HTTP/1.1 101"), cabeza)
                c.mandar(PREAMBULO + trama(SETTINGS, 0, 0, b""))
                self.assertEqual(c.goaway(), PROTOCOLO)
        self.assertEqual(len(CONTADAS), contadas)

    def test_h2c_sin_ajustes_validos_o_desde_http10_no_asciende(self):
        for peticion in (
                b"GET / HTTP/1.1\r\nHost: x\r\nConnection: Upgrade, HTTP2-Settings\r\nUpgrade: h2c\r\n\r\n",
                b"GET / HTTP/1.1\r\nHost: x\r\nConnection: Upgrade, HTTP2-Settings\r\nUpgrade: h2c\r\n"
                b"HTTP2-Settings: AAQ\r\n\r\n",
                b"GET / HTTP/1.1\r\nHost: x\r\nConnection: Upgrade\r\nUpgrade: h2c\r\nHTTP2-Settings: \r\n\r\n",
                b"GET / HTTP/1.0\r\nConnection: Upgrade, HTTP2-Settings\r\nUpgrade: h2c\r\nHTTP2-Settings: \r\n\r\n"):
            with self.subTest(peticion=peticion):
                cabeza, _ = self.ascender(peticion)
                self.assertTrue(cabeza.startswith(b"HTTP/1.1 200"), cabeza)


class Pipeline(Base):

    def test_ses_010_por_http2_la_sesion_se_guarda_y_la_cookie_sale_igual(self):
        c = self.cliente()
        c.mandar(cab(1, bloque("/sesion")))
        flujo = c.respuesta(1)
        self.assertEqual(bytes(flujo.cuerpo), b"nueva")
        galleta = flujo.cabeceras["set-cookie"].split(";")[0]
        c.mandar(cab(3, bloque("/sesion", extra=[("cookie", galleta)])))
        self.assertEqual(bytes(c.respuesta(3).cuerpo), b"vista 7")

    def test_cada_flujo_se_observa_como_en_http1(self):
        metricas = Metricas()
        self.servidor.metricas = metricas
        c = self.cliente()
        c.mandar(cab(1, bloque()), cab(3, bloque("/nada")))
        c.respuesta(1)
        c.respuesta(3)
        texto = metricas.exponer(None).cuerpo.decode()
        self.assertIn("cero_all_requests_total 2", texto)
        self.assertIn("cero_all_request_errors_total 1", texto)

    def test_las_cabeceras_de_seguridad_salen_por_h2(self):
        c = self.cliente()
        c.mandar(cab(1, bloque("/nada")))
        flujo = c.respuesta(1)
        self.assertEqual((flujo.estado, flujo.cabeceras["x-content-type-options"]), (404, "nosniff"))

    def test_un_cliente_que_no_lee_no_retiene_la_conexion(self):
        self.servidor.espera = 0.5
        c = self.cliente()
        c.s.setsockopt(socket.SOL_SOCKET, socket.SO_RCVBUF, 4096)
        c.mandar(*(cab(id, bloque("/grande")) for id in range(1, 9, 2)))
        c.mandar(ventana(0, 1 << 30), *(ventana(id, 1 << 30) for id in range(1, 9, 2)))
        time.sleep(1.5)
        self.assertTrue(c.esperar(lambda: False, 5) is False and c.cerrada)


class CaminoMalFormado(unittest.TestCase):

    def setUp(self):
        servidor = Servidor()
        servidor.get("/admin", lambda p: "secreto")
        servidor.get("/libre", lambda p: p.camino + "?" + p.consulta)
        servidor.usar(lambda p, siguiente: Respuesta(403) if p.camino.startswith("/admin") else siguiente(p))
        hilo = threading.Thread(target=servidor.escuchar, args=(0,), daemon=True)
        hilo.start()
        servidor.listo.wait(5)
        self.addCleanup(hilo.join, 5)
        self.addCleanup(servidor.cerrar)
        self.puerto = servidor.puerto

    def h1(self, verbo, destino):
        with socket.create_connection(("127.0.0.1", self.puerto), timeout=5) as conexion:
            conexion.sendall(f"{verbo} {destino} HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n".encode())
            return int(conexion.makefile("rb").readline().split()[1])

    def h2(self, verbo, destino):
        c = Cliente(self.puerto)
        self.addCleanup(c.cerrar)
        c.mandar(cab(1, bloque(destino, verbo)))
        return c.respuesta(1).estado

    def test_rut_038_las_barras_de_mas_no_esquivan_un_guardia(self):
        casos = [("GET", "/admin", 403), ("GET", "/admin/", 403), ("GET", "//admin", 400),
                 ("GET", "admin", 400), ("GET", "/x//admin", 400), ("GET", "http://x//admin", 400),
                 ("GET", "/libre?x=//y", 200), ("OPTIONS", "*", 200)]
        for verbo, destino, estado in casos:
            for pedir in (self.h1, self.h2):
                with self.subTest(destino=destino, via=pedir.__name__):
                    self.assertEqual(pedir(verbo, destino), estado)


if __name__ == "__main__":
    unittest.main()
