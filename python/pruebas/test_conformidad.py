import unittest

from cero.peticion import Rechazo

from pruebas.test_hostil import leer


def estado(crudo):
    try:
        leer(crudo)
    except Rechazo as rechazo:
        return rechazo.estado
    return 200


class LineaInicial(unittest.TestCase):

    def test_http_001_a_003_las_tres_formas_del_destino(self):
        self.assertEqual(estado(b"GET /ruta?q=1 HTTP/1.1\r\nHost: x\r\n\r\n"), 200)
        self.assertEqual(estado(b"GET http://x/ruta HTTP/1.1\r\nHost: x\r\n\r\n"), 200)
        self.assertEqual(estado(b"OPTIONS * HTTP/1.1\r\nHost: x\r\n\r\n"), 200)

    def test_http_001_el_camino_y_la_consulta_se_separan(self):
        peticion = leer(b"GET /ruta?q=1 HTTP/1.1\r\nHost: x\r\n\r\n")
        self.assertEqual((peticion.camino, peticion.consulta), ("/ruta", "q=1"))

    def test_http_002_la_forma_absoluta_se_reduce_a_su_camino(self):
        self.assertEqual(leer(b"GET http://x/ruta?q=1 HTTP/1.1\r\nHost: x\r\n\r\n").camino, "/ruta")
        self.assertEqual(leer(b"GET http://x HTTP/1.1\r\nHost: x\r\n\r\n").camino, "/")

    def test_http_003_el_asterisco_solo_para_options(self):
        self.assertEqual(estado(b"GET * HTTP/1.1\r\nHost: x\r\n\r\n"), 400)

    def test_http_004_sin_version_no_se_atiende(self):
        self.assertEqual(estado(b"GET /ruta\r\nHost: x\r\n\r\n"), 400)
        self.assertEqual(estado(b"GET /a b HTTP/1.1\r\nHost: x\r\n\r\n"), 400)

    def test_http_005_una_version_que_no_existe(self):
        self.assertEqual(estado(b"GET /ruta HTTP/9.9\r\nHost: x\r\n\r\n"), 505)

    def test_http_006_metodo_desconocido_es_501(self):
        self.assertEqual(estado(b"INVENTADO / HTTP/1.1\r\nHost: x\r\n\r\n"), 501)

    def test_http_007_get_en_minusculas_no_es_get(self):
        self.assertEqual(estado(b"get / HTTP/1.1\r\nHost: x\r\n\r\n"), 501)

    def test_http_023_una_linea_desmedida(self):
        self.assertEqual(estado(b"GET /" + b"a" * 20000 + b" HTTP/1.1\r\nHost: x\r\n\r\n"), 431)


class Cabeceras(unittest.TestCase):

    def test_http_008_espacio_antes_de_los_dos_puntos(self):
        self.assertEqual(estado(b"GET / HTTP/1.1\r\nHost : x\r\n\r\n"), 400)

    def test_http_009_cabecera_plegada(self):
        self.assertEqual(estado(b"GET / HTTP/1.1\r\nHost: x\r\nX-A: uno\r\n dos\r\n\r\n"), 400)

    def test_http_010_nombre_fuera_del_token(self):
        self.assertEqual(estado(b"GET / HTTP/1.1\r\nHost: x\r\nX@raro: v\r\n\r\n"), 400)

    def test_http_011_byte_nulo_en_el_valor(self):
        self.assertEqual(estado(b"GET / HTTP/1.1\r\nHost: x\r\nX-A: a\0b\r\n\r\n"), 400)

    def test_http_012_el_blanco_alrededor_no_es_el_valor(self):
        peticion = leer(b"GET / HTTP/1.1\r\nHost:    x   \r\nX-A: \t v \t\r\n\r\n")
        self.assertEqual((peticion.cabecera("host"), peticion.cabecera("x-a")), ("x", "v"))

    def test_http_013_http_1_1_sin_host(self):
        self.assertEqual(estado(b"GET / HTTP/1.1\r\n\r\n"), 400)

    def test_http_014_host_duplicado(self):
        self.assertEqual(estado(b"GET / HTTP/1.1\r\nHost: x\r\nHost: y\r\n\r\n"), 400)

    def test_http_015_http_1_0_sin_host_se_atiende(self):
        self.assertEqual(estado(b"GET / HTTP/1.0\r\n\r\n"), 200)


class Cuerpo(unittest.TestCase):

    def test_http_016_content_length_y_transfer_encoding_juntos(self):
        crudo = (b"POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 3\r\n"
                 b"Transfer-Encoding: chunked\r\n\r\n0\r\n\r\n")
        self.assertEqual(estado(crudo), 400)

    def test_http_017_dos_content_length_distintos(self):
        crudo = b"POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 3\r\nContent-Length: 4\r\n\r\nabcd"
        self.assertEqual(estado(crudo), 400)

    def test_http_018_content_length_negativo(self):
        self.assertEqual(estado(b"POST / HTTP/1.1\r\nHost: x\r\nContent-Length: -1\r\n\r\n"), 400)

    def test_http_019_content_length_que_no_es_numero(self):
        self.assertEqual(estado(b"POST / HTTP/1.1\r\nHost: x\r\nContent-Length: tres\r\n\r\n"), 400)

    def test_http_020_chunked_que_no_va_al_final(self):
        crudo = b"POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked, gzip\r\n\r\n0\r\n\r\n"
        self.assertEqual(estado(crudo), 400)

    def test_http_021_tamano_de_trozo_no_hexadecimal(self):
        crudo = b"POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\nzz\r\nab\r\n0\r\n\r\n"
        self.assertEqual(estado(crudo), 400)

    def test_http_022_chunked_bien_formado(self):
        crudo = (b"POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n"
                 b"3\r\nhol\r\n1\r\na\r\n0\r\n\r\n")
        self.assertEqual(bytes(leer(crudo).cuerpo), b"hola")


if __name__ == "__main__":
    unittest.main()
