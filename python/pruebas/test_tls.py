import shutil
import socket
import ssl
import subprocess
import tempfile
import threading
import unittest
from pathlib import Path

from cero import contexto_tls, servidor, texto
from cero.http2 import PREAMBULO, SETTINGS, HEADERS, FIN_CABECERAS, FIN_FLUJO, trama
from cero.hpack import codificar


def _generar_certificado(carpeta):
    cert = Path(carpeta) / "cert.pem"
    clave = Path(carpeta) / "key.pem"
    subprocess.run(
        [
            "openssl", "req", "-x509", "-newkey", "rsa:2048",
            "-keyout", str(clave), "-out", str(cert),
            "-days", "1", "-nodes", "-subj", "/CN=127.0.0.1",
        ],
        check=True,
        stdout=subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
    )
    return str(cert), str(clave)


class TestTls(unittest.TestCase):

    def test_tls_http1_y_alpn_h2(self):
        if shutil.which("openssl") is None:
            self.skipTest("openssl no disponible")
        with tempfile.TemporaryDirectory() as carpeta:
            cert, clave = _generar_certificado(carpeta)
            app = servidor(tls=contexto_tls(cert, clave))
            app.get("/seguro", lambda p: texto(200, f"{p.version}:{p.segura}"))
            hilo = threading.Thread(target=app.escuchar, args=(0,), daemon=True)
            hilo.start()
            self.assertTrue(app.listo.wait(5))
            try:
                ctx1 = ssl.SSLContext(ssl.PROTOCOL_TLS_CLIENT)
                ctx1.check_hostname = False
                ctx1.verify_mode = ssl.CERT_NONE
                ctx1.set_alpn_protocols(["http/1.1"])
                with socket.create_connection(("127.0.0.1", app.puerto), timeout=5) as crudo:
                    with ctx1.wrap_socket(crudo, server_hostname="127.0.0.1") as s:
                        self.assertEqual(s.selected_alpn_protocol(), "http/1.1")
                        s.sendall(b"GET /seguro HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
                        datos = b""
                        while trozo := s.recv(4096):
                            datos += trozo
                texto_resp = datos.decode("latin-1")
                self.assertIn("200 OK", texto_resp)
                self.assertIn("strict-transport-security", texto_resp.lower())
                self.assertIn("HTTP/1.1:True", texto_resp)

                ctx2 = ssl.SSLContext(ssl.PROTOCOL_TLS_CLIENT)
                ctx2.check_hostname = False
                ctx2.verify_mode = ssl.CERT_NONE
                ctx2.set_alpn_protocols(["h2", "http/1.1"])
                with socket.create_connection(("127.0.0.1", app.puerto), timeout=5) as crudo:
                    with ctx2.wrap_socket(crudo, server_hostname="127.0.0.1") as s:
                        self.assertEqual(s.selected_alpn_protocol(), "h2")
                        s.sendall(PREAMBULO + trama(SETTINGS, 0, 0))
                        bloque = codificar([(":method", "GET"), (":scheme", "https"), (":path", "/seguro")])
                        s.sendall(trama(HEADERS, FIN_CABECERAS | FIN_FLUJO, 1, bloque))
                        recibido = b""
                        for _ in range(10):
                            trozo = s.recv(4096)
                            if not trozo:
                                break
                            recibido += trozo
                            if b"HTTP/2:True" in recibido:
                                break
                        self.assertIn(b"HTTP/2:True", recibido)

                if shutil.which("h2spec"):
                    res = subprocess.run(
                        ["h2spec", "-t", "-k", "-h", "127.0.0.1", "-p", str(app.puerto), "-o", "5"],
                        capture_output=True, text=True, timeout=30,
                    )
                    self.assertIn("146 tests, 146 passed, 0 skipped, 0 failed", res.stdout)
            finally:
                app.cerrar()
                hilo.join(timeout=5)
