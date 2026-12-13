import signal
import socket
import subprocess
import sys
import time
import unittest

from cero.hpack import codificar
from cero.http2 import DATA, FIN_CABECERAS, FIN_FLUJO, GOAWAY, HEADERS, PREAMBULO, SETTINGS, trama
from pruebas.test_hostil import PYTHON, puerto_libre
from pruebas.test_servidor import leer_respuesta

APLICACION = """
import sys, time
sys.path.insert(0, sys.argv[1])
from cero import servidor
servidor(margen_apagado=float(sys.argv[3])) \\
    .get("/", lambda p: "ok") \\
    .get("/lento", lambda p: time.sleep(float(p.consulta)) or "lento") \\
    .post("/eco", lambda p: p.cuerpo) \\
    .escuchar(int(sys.argv[2]))
"""


class Apagado(unittest.TestCase):

    def arrancar(self, margen=10):
        self.puerto = puerto_libre()
        proceso = subprocess.Popen([sys.executable, "-B", "-I", "-c", APLICACION, str(PYTHON),
                                    str(self.puerto), str(margen)])
        self.addCleanup(proceso.wait)
        self.addCleanup(proceso.kill)
        hasta = time.monotonic() + 15
        while time.monotonic() < hasta:
            try:
                self.conectar().close()
                return proceso
            except ConnectionRefusedError:
                time.sleep(0.05)
        self.fail("no llegó a escuchar")

    def conectar(self):
        return socket.create_connection(("127.0.0.1", self.puerto), timeout=8)

    def parar(self, proceso):
        proceso.send_signal(signal.SIGTERM)
        time.sleep(0.6)
        with self.assertRaises(ConnectionRefusedError):
            self.conectar()

    def test_http_032_termina_lo_empezado_cierra_lo_ocioso_y_sale_con_0(self):
        proceso = self.arrancar()
        with self.conectar() as muda, self.conectar() as ociosa, self.conectar() as media:
            ociosa.sendall(b"GET / HTTP/1.1\r\nHost: x\r\n\r\n")
            archivo = ociosa.makefile("rb")
            self.addCleanup(archivo.close)
            self.assertEqual(archivo.read(leer_respuesta(archivo)[2]), b"ok")
            media.sendall(b"POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 10\r\n\r\nhola,")
            time.sleep(0.2)
            self.parar(proceso)
            self.assertEqual(muda.recv(1), b"")
            self.assertEqual(archivo.read(), b"")
            media.sendall(b"adios")
            with media.makefile("rb") as respuesta:
                estado, cabeceras, largo = leer_respuesta(respuesta)
                self.assertEqual((estado, cabeceras["connection"]), (200, "close"))
                self.assertEqual(respuesta.read(), b"hola,adios")
        self.assertEqual(proceso.wait(5), 0)

    def test_http_032_agotado_el_margen_sale_con_0(self):
        proceso = self.arrancar(margen=1)
        with self.conectar() as conexion:
            conexion.sendall(b"GET /lento?20 HTTP/1.1\r\nHost: x\r\n\r\n")
            time.sleep(0.2)
            inicio = time.monotonic()
            self.parar(proceso)
            self.assertEqual(proceso.wait(6), 0)
            self.assertGreater(time.monotonic() - inicio, 0.9)

    def test_http_032_en_h2_avisa_con_goaway_y_termina_el_flujo(self):
        proceso = self.arrancar()
        campos = [(":method", "GET"), (":scheme", "http"), (":path", "/lento?1.5"), (":authority", "x")]
        with self.conectar() as conexion, self.conectar() as ociosa:
            ociosa.sendall(PREAMBULO + trama(SETTINGS, 0, 0, b""))
            conexion.sendall(PREAMBULO + trama(SETTINGS, 0, 0, b"")
                             + trama(HEADERS, FIN_CABECERAS | FIN_FLUJO, 1, codificar(campos)))
            time.sleep(0.2)
            self.parar(proceso)
            tipos = self.tramas(conexion)
            self.assertIn((GOAWAY, b"\0\0\0\1\0\0\0\0"), tipos)
            self.assertIn((DATA, b"lento"), tipos)
            self.assertIn((GOAWAY, bytes(8)), self.tramas(ociosa))
        self.assertEqual(proceso.wait(5), 0)

    def tramas(self, conexion):
        leidas = []
        with conexion.makefile("rb") as archivo:
            while len(cabeza := archivo.read(9)) == 9:
                leidas.append((cabeza[3], archivo.read(int.from_bytes(cabeza[:3]))))
        return leidas
