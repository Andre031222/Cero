import unittest

from cero.hpack import (CALMA, CAMPOS, CODIGOS, COMPRESION, ESTATICA, LARGOS, Decodificador,
                        FalloH2, codificar, comprimir, descomprimir)


def hexa(texto):
    return bytes.fromhex(texto.replace(" ", ""))


class Tablas(unittest.TestCase):

    def test_el_codigo_de_huffman_es_un_prefijo_completo(self):
        self.assertEqual(sum(2 ** -largo for largo in LARGOS), 1)
        self.assertEqual((len(LARGOS), len(ESTATICA)), (257, 61))
        self.assertEqual((CODIGOS[ord("0")], CODIGOS[256]), (0x0, 0x3FFFFFFF))
        self.assertEqual((ESTATICA[0], ESTATICA[60]), ((":authority", ""), ("www-authenticate", "")))

    def test_ningun_codigo_es_prefijo_de_otro(self):
        bits = {format(c, f"0{l}b") for c, l in zip(CODIGOS, LARGOS)}
        self.assertEqual(len(bits), 257)
        for codigo in bits:
            self.assertFalse(any(otro != codigo and otro.startswith(codigo) for otro in bits))


class ApendiceC(unittest.TestCase):

    def test_c2_representaciones_sueltas(self):
        d = Decodificador()
        self.assertEqual(d.decodificar(hexa("400a 6375 7374 6f6d 2d6b 6579 0d63 7573 746f 6d2d 6865 6164 6572")),
                         [("custom-key", "custom-header")])
        self.assertEqual(d.ocupado, 55)
        d = Decodificador()
        self.assertEqual(d.decodificar(hexa("040c 2f73 616d 706c 652f 7061 7468")), [(":path", "/sample/path")])
        self.assertEqual(d.decodificar(hexa("1008 7061 7373 776f 7264 0673 6563 7265 74")),
                         [("password", "secret")])
        self.assertEqual(list(d.tabla), [])
        self.assertEqual(d.decodificar(hexa("82")), [(":method", "GET")])

    def test_c3_peticiones_encadenadas_sin_huffman(self):
        d = Decodificador()
        base = [(":method", "GET"), (":scheme", "http"), (":path", "/"), (":authority", "www.example.com")]
        self.assertEqual(d.decodificar(hexa("8286 8441 0f77 7777 2e65 7861 6d70 6c65 2e63 6f6d")), base)
        self.assertEqual(d.ocupado, 57)
        self.assertEqual(d.decodificar(hexa("8286 84be 5808 6e6f 2d63 6163 6865")),
                         [*base, ("cache-control", "no-cache")])
        self.assertEqual(d.ocupado, 110)
        tres = d.decodificar(hexa("8287 85bf 400a 6375 7374 6f6d 2d6b 6579 0c63 7573 746f 6d2d 7661 6c75 65"))
        self.assertEqual(tres, [(":method", "GET"), (":scheme", "https"), (":path", "/index.html"),
                                (":authority", "www.example.com"), ("custom-key", "custom-value")])
        self.assertEqual((d.ocupado, len(d.tabla)), (164, 3))

    def test_c4_peticiones_encadenadas_con_huffman(self):
        d = Decodificador()
        self.assertEqual(d.decodificar(hexa("8286 8441 8cf1 e3c2 e5f2 3a6b a0ab 90f4 ff"))[3],
                         (":authority", "www.example.com"))
        self.assertEqual(d.decodificar(hexa("8286 84be 5886 a8eb 1064 9cbf"))[4], ("cache-control", "no-cache"))
        self.assertEqual(d.decodificar(hexa("8287 85bf 4088 25a8 49e9 5ba9 7d7f 8925 a849 e95b b8e8 b4bf"))[4],
                         ("custom-key", "custom-value"))
        self.assertEqual(d.ocupado, 164)
        self.assertEqual(comprimir(b"www.example.com"), hexa("f1e3 c2e5 f23a 6ba0 ab90 f4ff"))

    def test_c5_respuestas_con_tabla_pequena_desalojan(self):
        d = Decodificador(256)
        uno = d.decodificar(hexa(
            "4803 3330 3258 0770 7269 7661 7465 611d 4d6f 6e2c 2032 3120 4f63 7420 3230 3133 2032 303a "
            "3133 3a32 3120 474d 546e 1768 7474 7073 3a2f 2f77 7777 2e65 7861 6d70 6c65 2e63 6f6d"))
        self.assertEqual(uno, [(":status", "302"), ("cache-control", "private"),
                               ("date", "Mon, 21 Oct 2013 20:13:21 GMT"), ("location", "https://www.example.com")])
        self.assertEqual(d.ocupado, 222)
        self.assertEqual(d.decodificar(hexa("4803 3330 37c1 c0bf"))[0], (":status", "307"))
        self.assertEqual(d.ocupado, 222)
        tres = d.decodificar(hexa(
            "88c1 611d 4d6f 6e2c 2032 3120 4f63 7420 3230 3133 2032 303a 3133 3a32 3220 474d 54c0 5a04 "
            "677a 6970 7738 666f 6f3d 4153 444a 4b48 514b 425a 584f 5157 454f 5049 5541 5851 5745 4f49 "
            "553b 206d 6178 2d61 6765 3d33 3630 303b 2076 6572 7369 6f6e 3d31"))
        self.assertEqual(tres[5], ("set-cookie", "foo=ASDJKHQKBZXOQWEOPIUAXQWEOIU; max-age=3600; version=1"))
        self.assertEqual((d.ocupado, len(d.tabla)), (215, 3))

    def test_c6_respuestas_con_huffman_y_desalojo(self):
        d = Decodificador(256)
        d.decodificar(hexa("4882 6402 5885 aec3 771a 4b61 96d0 7abe 9410 54d4 44a8 2005 9504 0b81 66e0 82a6 "
                           "2d1b ff6e 919d 29ad 1718 63c7 8f0b 97c8 e9ae 82ae 43d3"))
        self.assertEqual(d.ocupado, 222)
        d.decodificar(hexa("4883 640e ffc1 c0bf"))
        self.assertEqual(d.ocupado, 222)
        tres = d.decodificar(hexa(
            "88c1 6196 d07a be94 1054 d444 a820 0595 040b 8166 e084 a62d 1bff c05a 839b d9ab 77ad 94e7 "
            "821d d7f2 e6c7 b335 dfdf cd5b 3960 d5af 2708 7f36 72c1 ab27 0fb5 291f 9587 3160 65c0 03ed "
            "4ee5 b106 3d50 07"))
        self.assertEqual(tres[5], ("set-cookie", "foo=ASDJKHQKBZXOQWEOPIUAXQWEOIU; max-age=3600; version=1"))
        self.assertEqual(d.ocupado, 215)


def codigo_de(funcion):
    try:
        funcion()
    except FalloH2 as fallo:
        return fallo.codigo
    return None


class Decodificacion(unittest.TestCase):

    def test_lo_codificado_se_decodifica_igual(self):
        campos = [(":status", "200"), (":status", "413"), ("content-type", "text/plain; charset=utf-8"),
                  ("x-propia", "ñ" * 200), ("", "")]
        self.assertEqual(Decodificador().decodificar(codificar(campos)), campos)
        self.assertEqual(codificar([(":status", "413")]), b"\x08\x03413")
        self.assertEqual(descomprimir(comprimir(bytes(range(256)))), bytes(range(256)).decode("latin-1"))

    def test_h2_015_indice_fuera_de_la_tabla(self):
        self.assertEqual(codigo_de(lambda: Decodificador().decodificar(b"\xbe")), COMPRESION)
        self.assertEqual(codigo_de(lambda: Decodificador().decodificar(b"\x80")), COMPRESION)
        self.assertEqual(codigo_de(lambda: Decodificador().decodificar(b"\x7e\x01a")), COMPRESION)

    def test_h2_016_eos_dentro_de_una_cadena(self):
        self.assertEqual(codigo_de(lambda: Decodificador().decodificar(b"\x00\x01a\x84\xff\xff\xff\xff")),
                         COMPRESION)
        self.assertEqual(codigo_de(lambda: descomprimir(hexa("f1e3c2e5f23a6ba0ab90f4ffff"))), COMPRESION)
        self.assertEqual(codigo_de(lambda: descomprimir(b"\x00")), COMPRESION)

    def test_h2_039_la_lista_que_se_expande_al_descomprimirse(self):
        bloque = b"\x40\x03big\x7f\xe9\x06" + b"a" * 1000 + b"\xbe" * 100
        self.assertEqual(codigo_de(lambda: Decodificador(4096, 2048).decodificar(bloque)), CALMA)

    def test_h2_039_una_cadena_mayor_que_la_lista_no_se_descomprime(self):
        bloque = b"\x00\x01a\xff\x81\x7f" + b"\xff" * 16384
        self.assertEqual(codigo_de(lambda: Decodificador(4096, 2048).decodificar(bloque)), CALMA)

    def test_h2_050_mas_de_256_campos_con_cookies_partidas(self):
        def bloque(campos):
            return b"\x40\x06cookie\x03a=1" + b"\xbe" * (campos - 1)
        self.assertEqual(len(Decodificador(4096, 1 << 20).decodificar(bloque(256))), CAMPOS)
        self.assertEqual(codigo_de(lambda: Decodificador(4096, 1 << 20).decodificar(bloque(257))), CALMA)

    def test_h2_051_el_tope_de_lista_se_mira_campo_a_campo(self):
        d = Decodificador(4096, 3 * 34)
        self.assertEqual(len(d.decodificar(b"\x40\x01a\x01b\xbe\xbe")), 3)
        self.assertEqual(codigo_de(lambda: d.decodificar(b"\xbe\xbe\xbe\xbe")), CALMA)

    def test_las_actualizaciones_de_tabla_tienen_su_sitio_y_su_tope(self):
        self.assertEqual(Decodificador().decodificar(b"\x20\x82"), [(":method", "GET")])
        self.assertEqual(Decodificador().decodificar(b"\x20\x3f\xe1\x1f\x82"), [(":method", "GET")])
        self.assertEqual(codigo_de(lambda: Decodificador(256).decodificar(b"\x3f\xe1\x1f")), COMPRESION)
        self.assertEqual(codigo_de(lambda: Decodificador().decodificar(b"\x82\x20")), COMPRESION)
        d = Decodificador()
        d.decodificar(hexa("8286 8441 0f77 7777 2e65 7861 6d70 6c65 2e63 6f6d"))
        d.decodificar(b"\x20")
        self.assertEqual((d.ocupado, list(d.tabla)), (0, []))

    def test_un_entero_o_una_cadena_cortados_no_cuelgan(self):
        for bloque in (b"\x7f" + b"\xff" * 20, b"\x7f", b"\x00\x05ab", b"\x00"):
            with self.subTest(bloque=bloque):
                self.assertEqual(codigo_de(lambda: Decodificador().decodificar(bloque)), COMPRESION)


if __name__ == "__main__":
    unittest.main()
