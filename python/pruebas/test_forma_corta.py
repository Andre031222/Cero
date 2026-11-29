import os
import socket
import threading
import unittest
from unittest import mock

import cero
from cero import Peticion, json, servidor
from cero.peticion import LIMITE_JSON
from cero.respuesta import como_respuesta
from cero.servidor import puerto_del_entorno


def peticion(verbo, camino, cuerpo=b""):
    return Peticion(verbo, camino, camino, "", "HTTP/1.1", [("host", "x")], bytearray(cuerpo))


def eco():
    return servidor() \
        .get("/", lambda p: {"hola": "mundo"}) \
        .get("/saludo/{nombre}", lambda p: {"saludo": "hola, " + p.variable("nombre")}) \
        .post("/eco", lambda p: json(p.json()))


class FormaCorta(unittest.TestCase):

    def test_get_encadena_y_devuelve_el_servidor(self):
        app = servidor()
        self.assertIs(app.get("/", lambda p: "raíz"), app)
        self.assertEqual(app.responder(peticion("GET", "/")).cuerpo, "raíz".encode())

    def test_cada_verbo_registra_el_suyo(self):
        app = servidor()
        for verbo in ("get", "post", "put", "delete", "patch"):
            getattr(app, verbo)("/x", lambda p, v=verbo: v)
        app.ruta("OPTIONS", "/x", lambda p: "options")
        for verbo in ("GET", "POST", "PUT", "DELETE", "PATCH", "OPTIONS"):
            self.assertEqual(app.responder(peticion(verbo, "/x")).cuerpo, verbo.lower().encode())

    def test_como_decorador(self):
        app = servidor()

        @app.get("/d")
        def accion(p):
            return "decorada"

        self.assertEqual(accion(None), "decorada")
        self.assertEqual(app.responder(peticion("GET", "/d")).cuerpo, b"decorada")

    def test_ruta_duplicada_falla_al_registrar(self):
        app = servidor().get("/a", lambda p: "a")
        with self.assertRaises(ValueError):
            app.ruta("GET", "/a", lambda p: "otra")

    def test_patron_invalido_falla_al_registrar(self):
        with self.assertRaises(ValueError):
            servidor().get("sin-barra", lambda p: "x")

    def test_la_api_publica_sale_de_cero(self):
        for nombre in ("servidor", "Servidor", "Peticion", "Respuesta", "Rechazo", "json", "texto",
                       "redirigir", "descarga", "vincular", "Cabecera", "validado", "Campo"):
            self.assertTrue(hasattr(cero, nombre), nombre)

    def test_variable_ausente_es_none(self):
        self.assertIsNone(peticion("GET", "/").variable("nombre"))


class Json(unittest.TestCase):

    def test_diccionario_se_vuelve_json(self):
        respuesta = como_respuesta({"hola": "mundo"})
        self.assertEqual(respuesta.estado, 200)
        self.assertEqual(respuesta.cuerpo, b'{"hola":"mundo"}')
        self.assertIn(("Content-Type", "application/json"), respuesta.cabeceras)

    def test_lista_se_vuelve_json(self):
        self.assertEqual(como_respuesta([1, 2]).cuerpo, b"[1,2]")

    def test_cadena_es_texto_y_none_es_204(self):
        self.assertIn(("Content-Type", "text/plain; charset=utf-8"), como_respuesta("x").cabeceras)
        self.assertEqual(como_respuesta(None).estado, 204)

    def test_json_con_estado(self):
        respuesta = json({"a": 1}, 201)
        self.assertEqual(respuesta.estado, 201)
        self.assertEqual(respuesta.cuerpo, b'{"a":1}')

    def test_tildes_viajan_en_utf8(self):
        self.assertEqual(json({"s": "añá"}).cuerpo.decode(), '{"s":"añá"}')

    def test_otros_tipos_siguen_sin_valer(self):
        with self.assertRaises(TypeError):
            como_respuesta(3)

    def test_peticion_json_lee_el_cuerpo(self):
        self.assertEqual(peticion("POST", "/", b'{"a": [1]}').json(), {"a": [1]})

    def test_servidor_responde_json_sin_socket(self):
        app = eco()
        self.assertEqual(app.responder(peticion("GET", "/")).cuerpo, b'{"hola":"mundo"}')
        self.assertEqual(app.responder(peticion("GET", "/saludo/ana")).cuerpo,
                         b'{"saludo":"hola, ana"}')
        self.assertEqual(app.responder(peticion("POST", "/eco", b'{"x": 1}')).cuerpo, b'{"x":1}')

    def test_eco_devuelve_los_escalares_tal_cual(self):
        for enviado in (b'"hola"', b"null", b"3", b"true", b"[]"):
            respuesta = eco().responder(peticion("POST", "/eco", enviado))
            self.assertEqual((respuesta.estado, respuesta.cuerpo), (200, enviado))

    def test_un_json_de_mas_de_1_mib_es_413_sin_analizarlo(self):
        justo = b'"' + b"x" * (LIMITE_JSON - 2) + b'"'
        self.assertEqual(eco().responder(peticion("POST", "/eco", justo)).estado, 200)
        respuesta = eco().responder(peticion("POST", "/eco", b"[" + b"{}," * (LIMITE_JSON // 3) + b"{}]"))
        self.assertEqual(respuesta.estado, 413)

    def test_el_tope_del_json_se_ajusta(self):
        app = servidor(limite_json=8).post("/eco", lambda p: json(p.json()))
        self.assertEqual(app.responder(peticion("POST", "/eco", b"[1,2,3]")).estado, 200)
        self.assertEqual(app.responder(peticion("POST", "/eco", b"[1,2,3,4]")).estado, 413)

    def test_json_malo_en_el_cuerpo_es_400(self):
        for malo in (b"{no", b"", b"NaN", b'{"a":1,"a":2}'):
            self.assertEqual(eco().responder(peticion("POST", "/eco", malo)).estado, 400, malo)


class Puerto(unittest.TestCase):

    def con_puerto(self, valor):
        entorno = {k: v for k, v in os.environ.items() if k != "PUERTO"}
        if valor is not None:
            entorno["PUERTO"] = valor
        return mock.patch.dict(os.environ, entorno, clear=True)

    def test_sin_puerto_es_8080(self):
        for valor in (None, ""):
            with self.con_puerto(valor):
                self.assertEqual(puerto_del_entorno(), 8080)

    def test_puerto_valido(self):
        for valor, numero in (("1", 1), ("45123", 45123), ("65535", 65535)):
            with self.con_puerto(valor):
                self.assertEqual(puerto_del_entorno(), numero)

    def test_puerto_malo_falla_nombrando_puerto(self):
        for malo in ("0", "65536", "abc", "-1", "80 ", " 80", "+80", "١٢٣", "123456", "8080\n"):
            with self.con_puerto(malo), self.assertRaisesRegex(ValueError, "PUERTO"):
                puerto_del_entorno()

    def test_escuchar_sin_argumentos_toma_puerto_en_127_0_0_1(self):
        with socket.create_server(("127.0.0.1", 0)) as libre:
            puerto = libre.getsockname()[1]
        app = eco()
        with self.con_puerto(str(puerto)):
            hilo = threading.Thread(target=app.escuchar, daemon=True)
            hilo.start()
            self.assertTrue(app.listo.wait(5))
        try:
            self.assertEqual(app.puerto, puerto)
            with socket.create_connection(("127.0.0.1", puerto), timeout=5) as conexion:
                conexion.sendall(b"GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
                recibido = b""
                while trozo := conexion.recv(4096):
                    recibido += trozo
            self.assertTrue(recibido.startswith(b"HTTP/1.1 200"))
            self.assertTrue(recibido.endswith(b'{"hola":"mundo"}'))
        finally:
            app.cerrar()
            hilo.join(5)

    def test_escuchar_con_puerto_malo_no_abre_nada(self):
        with self.con_puerto("70000"), self.assertRaisesRegex(ValueError, "PUERTO"):
            servidor().escuchar()


if __name__ == "__main__":
    unittest.main()
