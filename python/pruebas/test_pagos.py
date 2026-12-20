import hashlib
import hmac
import json
import threading
import time
import unittest
from unittest import mock

from cero.hpack import codificar
from cero.http2 import FIN_CABECERAS
from cero.observabilidad import Registro
from cero.pagos import Claves, Lleno
from cero.peticion import Peticion, Rechazo
from cero.respuesta import Respuesta, redirigir
from cero.seguridad import Csrf
from cero.servidor import Servidor
from pruebas.test_http2 import Cliente, cab, datos
from pruebas.test_servidor import pedir

SECRETO = "secreto-de-prueba-de-pagos"


def firmar(cuerpo, t=None, secreto=SECRETO):
    t = int(time.time()) if t is None else t
    firma = hmac.new(secreto.encode(), str(t).encode() + b"." + cuerpo, hashlib.sha256).hexdigest()
    return f"t={t},v1={firma}"


def peticion(verbo, camino, *cabeceras, cuerpo=b""):
    lista = [("host", "x"), *((n.lower(), v) for n, v in cabeceras)]
    destino, _, consulta = camino.partition("?")
    return Peticion(verbo, camino, destino, consulta, "HTTP/1.1", lista, bytearray(cuerpo))


def cabeceras(respuesta):
    return {n.lower(): v for n, v in respuesta.cabeceras}


class Caja:

    def __init__(self):
        self.avisos = []
        self.cobros = 0

    def avisar(self, p):
        evento = p.json()
        if evento["tipo"] == "falla":
            raise RuntimeError("falla a propósito")
        self.avisos.append(evento["id"])
        return {"id": evento["id"]}

    def cobrar(self, p):
        datos = p.json()
        self.cobros += 1
        time.sleep(datos.get("espera", 0))
        if datos.get("falla"):
            raise RuntimeError("falla a propósito")
        return {"cobro": self.cobros, "monto": datos["monto"]}


class Base(unittest.TestCase):

    def setUp(self):
        self.lineas = []
        self.caja = Caja()
        self.claves = Claves()
        self.app = Servidor(csrf=Csrf(exentas=["/cobro", "/enorme"]), registro=Registro(self.lineas.append)) \
            .aviso("/aviso", SECRETO, self.caja.avisar) \
            .aviso("/stripe", SECRETO, self.caja.avisar, cabecera="Stripe-Signature", tolerancia=10) \
            .idempotente(self.claves) \
            .post("/cobro", self.caja.cobrar) \
            .post("/enorme", lambda p: b"x" * ((64 << 10) + 1)) \
            .put("/cobro", self.caja.cobrar) \
            .post("/protegida", self.caja.cobrar)

    def avisar(self, cuerpo, firma=None, camino="/aviso", cabecera="Firma"):
        firma = firmar(cuerpo) if firma is None else firma
        return self.app.responder(peticion("POST", camino, (cabecera, firma), cuerpo=cuerpo))

    def cobrar(self, clave, cuerpo, identidad="Bearer a", verbo="POST", camino="/cobro", *extra):
        lista = [("Authorization", identidad), *extra]
        if clave is not None:
            lista.append(("Idempotency-Key", clave))
        return self.app.responder(peticion(verbo, camino, *lista, cuerpo=json.dumps(cuerpo).encode()))


def evento(tipo="pago.aprobado", id="evt_1"):
    return json.dumps({"id": id, "tipo": tipo}).encode()


class Avisos(Base):

    def test_pag_001_solo_un_aviso_autentico_ejecuta_la_accion(self):
        self.assertEqual(self.avisar(evento()).estado, 200)
        self.assertEqual(self.avisar(evento(id="evt_2"), "t=1,v1=" + "0" * 64).estado, 401)
        self.assertEqual(self.caja.avisos, ["evt_1"])

    def test_pag_002_la_firma_es_sobre_el_cuerpo_crudo(self):
        cuerpo = b'{ "tipo" :"pago.aprobado",\n "id":"caf\\u00e9" }'
        r = self.avisar(cuerpo)
        self.assertEqual((r.estado, r.cuerpo), (200, '{"id":"café"}'.encode()))

    def test_pag_004_cabecera_ausente_repetida_o_ilegible_es_400(self):
        cuerpo, t = evento(), int(time.time())
        buena = firmar(cuerpo).split(",")[1]
        for valor in ("basura", buena, f"t={t}", f"t={t},v0=ab", f"t={t}a,{buena}", f"t=+{t},{buena}",
                      f"t={t},t={t},{buena}"):
            with self.subTest(valor=valor):
                self.assertEqual(self.avisar(cuerpo, valor).estado, 400)
        sin = self.app.responder(peticion("POST", "/aviso", cuerpo=cuerpo))
        dos = self.app.responder(peticion("POST", "/aviso", ("Firma", firmar(cuerpo)), ("Firma", firmar(cuerpo)),
                                          cuerpo=cuerpo))
        self.assertEqual((sin.estado, dos.estado), (400, 400))
        self.assertEqual(self.caja.avisos, [])

    def test_pag_005_firma_que_no_coincide_es_401_con_www_authenticate(self):
        cuerpo = evento()
        r = self.avisar(cuerpo, firmar(cuerpo, secreto="otro-secreto-de-prueba"))
        self.assertEqual((r.estado, cabeceras(r)["www-authenticate"]), (401, "Firma"))
        self.assertEqual(self.avisar(cuerpo.replace(b"aprobado", b"aprobadO"), firmar(cuerpo)).estado, 401)

    def test_pag_006_basta_un_v1_y_v0_no_cuenta(self):
        cuerpo, t = evento(), int(time.time())
        buena = firmar(cuerpo, t).split("v1=")[1]
        self.assertEqual(self.avisar(cuerpo, f"t={t},v1={'0' * 64},v1=zz,v1={buena}").estado, 200)
        self.assertEqual(self.avisar(evento(id="evt_2"), f"t={t},v0={buena},v1={'0' * 64}").estado, 401)

    def test_pag_007_compara_octetos_en_tiempo_constante(self):
        cuerpo, t = evento(), int(time.time())
        buena = firmar(cuerpo, t).split("v1=")[1]
        self.assertEqual(self.avisar(cuerpo, f"t={t},v1={buena.upper()}").estado, 401)
        with mock.patch("hmac.compare_digest", return_value=False) as comparar:
            self.assertEqual(self.avisar(cuerpo, f"t={t},v1={buena}").estado, 401)
        self.assertEqual(comparar.call_args[0][1], bytes.fromhex(buena))

    def test_pag_008_fuera_de_la_tolerancia_es_401_y_dentro_pasa(self):
        ahora = int(time.time())
        self.assertEqual(self.avisar(evento(id="a"), firmar(evento(id="a"), ahora - 301)).estado, 401)
        self.assertEqual(self.avisar(evento(id="b"), firmar(evento(id="b"), ahora + 301)).estado, 401)
        self.assertEqual(self.avisar(evento(id="c"), firmar(evento(id="c"), ahora - 240)).estado, 200)
        self.assertEqual(self.avisar(evento(id="d"), firmar(evento(id="d"), ahora + 240)).estado, 200)

    def test_pag_008_la_tolerancia_y_la_cabecera_se_configuran(self):
        ahora = int(time.time())
        cuerpo = evento()
        self.assertEqual(self.avisar(cuerpo, firmar(cuerpo, ahora - 30), "/stripe", "Stripe-Signature").estado, 401)
        self.assertEqual(self.avisar(cuerpo, firmar(cuerpo), "/stripe", "Firma").estado, 400)
        self.assertEqual(self.avisar(cuerpo, firmar(cuerpo), "/stripe", "Stripe-Signature").estado, 200)

    def test_pag_009_el_mismo_aviso_no_repite_la_accion(self):
        cuerpo = evento()
        firma = firmar(cuerpo)
        self.assertEqual(self.avisar(cuerpo, firma).estado, 200)
        self.assertEqual(self.avisar(cuerpo, firma).estado, 200)
        self.assertEqual(self.caja.avisos, ["evt_1"])

    def test_pag_010_la_memoria_de_avisos_olvida_los_vencidos(self):
        aviso = self.app._router.resolver("POST", "/aviso").accion
        viejo = int(time.time()) - 299
        self.avisar(evento(id="a"), firmar(evento(id="a"), viejo))
        self.assertEqual(len(aviso.vistos), 1)
        with mock.patch("time.time", return_value=time.time() + 2):
            self.avisar(evento(id="b"))
        self.assertEqual(len(aviso.vistos), 1)

    def test_pag_011_mas_de_1_mib_es_413_sin_firmar(self):
        grande = b'{"id":"x","tipo":"' + b"a" * (1 << 20) + b'"}'
        with mock.patch("hmac.digest") as digerir:
            self.assertEqual(self.avisar(grande).estado, 413)
        digerir.assert_not_called()
        self.assertEqual(self.app.tope(peticion("POST", "/aviso")), 1 << 20)
        self.assertEqual(self.app.tope(peticion("POST", "/cobro")), self.app.limite_cuerpo)

    def test_pag_012_firmado_pero_no_json_es_400(self):
        self.assertEqual(self.avisar(b"tipo=pago").estado, 400)
        self.assertEqual(self.caja.avisos, [])

    def test_pag_013_la_accion_que_falla_es_500_y_el_reintento_la_repite(self):
        cuerpo = evento("falla")
        firma = firmar(cuerpo)
        self.assertEqual(self.avisar(cuerpo, firma).estado, 500)
        self.assertEqual(self.avisar(cuerpo, firma).estado, 500)
        self.assertEqual("\n".join(self.lineas).count("falla a propósito"), 2)

    def test_pag_014_sin_csrf_y_sin_sesion(self):
        r = self.avisar(evento())
        self.assertEqual(r.estado, 200)
        self.assertNotIn("set-cookie", cabeceras(r))
        self.assertEqual(self.app.responder(peticion("POST", "/protegida", cuerpo=b"{}")).estado, 403)

    def test_pag_015_un_secreto_corto_falla_al_registrar(self):
        for secreto in ("", "corto", "quince-octetos!"):
            with self.subTest(secreto=secreto), self.assertRaises(ValueError) as fallo:
                Servidor().aviso("/aviso", secreto, print)
            self.assertNotIn(secreto or "\0", str(fallo.exception))
        Servidor().aviso("/aviso", b"dieciseis-octeto", print)

    def test_pag_016_los_401_no_dan_pistas(self):
        cuerpo, t = evento(), int(time.time())
        malo = self.avisar(cuerpo, f"t={t},v1={'0' * 64}")
        viejo = self.avisar(cuerpo, firmar(cuerpo, t - 600))
        self.assertEqual((malo.estado, malo.cuerpo, malo.cabeceras), (viejo.estado, viejo.cuerpo, viejo.cabeceras))
        esperada = firmar(cuerpo, t).split("v1=")[1].encode()
        for r in (malo, viejo):
            todo = r.cuerpo + repr(r.cabeceras).encode()
            self.assertNotIn(esperada, todo)
            self.assertNotIn(SECRETO.encode(), todo)

    def test_pag_028_pag_029_el_log_no_guarda_firma_secreto_ni_cuerpo(self):
        cuerpo = evento("falla")
        firma = firmar(cuerpo)
        r = self.avisar(cuerpo, firma)
        self.cobrar("k1", {"monto": 1, "falla": True})
        self.assertEqual(r.estado, 500)
        for dato in (SECRETO, firma, "evt_1", "Bearer a", "k1", "monto"):
            self.assertNotIn(dato, "\n".join(self.lineas))
            self.assertNotIn(dato.encode(), r.cuerpo)
        self.assertNotIn(SECRETO, repr(self.app._router.resolver("POST", "/aviso").accion))


class Idempotencia(Base):

    def test_pag_017_la_clave_se_ignora_fuera_de_post_y_patch(self):
        r = self.cobrar("no vale", {"monto": 1}, verbo="PUT")
        self.assertEqual(r.estado, 200)

    def test_pag_018_sin_clave_la_accion_corre_cada_vez(self):
        self.cobrar(None, {"monto": 1})
        self.cobrar(None, {"monto": 1})
        self.assertEqual(self.caja.cobros, 2)

    def test_pag_019_claves_malas_son_400_y_las_comillas_no_cuentan(self):
        for clave in ("", "a" * 256, "a b", "añ", "a/b"):
            with self.subTest(clave=clave):
                self.assertEqual(self.cobrar(clave, {"monto": 1}).estado, 400)
        dos = self.app.responder(peticion("POST", "/cobro", ("Idempotency-Key", "a"), ("Idempotency-Key", "b"),
                                          cuerpo=b'{"monto":1}'))
        self.assertEqual(dos.estado, 400)
        self.assertEqual(self.caja.cobros, 0)
        self.assertEqual(self.cobrar("b" * 255, {"monto": 1}).estado, 200)
        primera = self.cobrar('"k:1._-"', {"monto": 2})
        segunda = self.cobrar("k:1._-", {"monto": 2})
        self.assertEqual((primera.cuerpo, cabeceras(segunda)["idempotent-replayed"]), (segunda.cuerpo, "true"))

    def test_pag_020_la_repeticion_recibe_la_primera_respuesta(self):
        primera = self.cobrar("k", {"monto": 5})
        segunda = self.cobrar("k", {"monto": 5})
        self.assertNotIn("idempotent-replayed", cabeceras(primera))
        self.assertEqual((segunda.estado, segunda.cuerpo), (primera.estado, primera.cuerpo))
        self.assertEqual(cabeceras(segunda)["content-type"], "application/json")
        self.assertEqual(cabeceras(segunda)["idempotent-replayed"], "true")
        self.assertEqual(self.caja.cobros, 1)

    def test_pag_021_otra_huella_es_422_sin_tocar_lo_guardado(self):
        primera = self.cobrar("k", {"monto": 5})
        self.assertEqual(self.cobrar("k", {"monto": 6}).estado, 422)
        otra = self.app.responder(peticion("POST", "/cobro?x=1", ("Authorization", "Bearer a"),
                                           ("Idempotency-Key", "k"), cuerpo=b'{"monto": 5}'))
        self.assertEqual(otra.estado, 422)
        self.assertEqual(self.cobrar("k", {"monto": 5}).cuerpo, primera.cuerpo)
        self.assertEqual(self.caja.cobros, 1)

    def test_pag_022_la_misma_clave_en_curso_es_409(self):
        hilo = threading.Thread(target=self.cobrar, args=("k", {"monto": 5, "espera": 0.3}))
        hilo.start()
        time.sleep(0.1)
        self.assertEqual(self.cobrar("k", {"monto": 5, "espera": 0.3}).estado, 409)
        hilo.join()
        self.assertEqual(self.cobrar("k", {"monto": 5, "espera": 0.3}).estado, 200)
        self.assertEqual(self.caja.cobros, 1)

    def test_pag_023_la_clave_vale_dentro_de_la_identidad(self):
        self.cobrar("k", {"monto": 5}, "Bearer a")
        otra = self.cobrar("k", {"monto": 5}, "Bearer b")
        galleta = self.cobrar("k", {"monto": 5}, "Bearer a", "POST", "/cobro", ("Cookie", "cero_sid=" + "a" * 64))
        self.assertNotIn("idempotent-replayed", cabeceras(otra))
        self.assertNotIn("idempotent-replayed", cabeceras(galleta))
        self.assertEqual(self.caja.cobros, 3)

    def test_pag_024_lo_que_da_la_accion_gasta_la_clave_y_un_rechazo_previo_no(self):
        primera = self.cobrar("k", {"monto": 5, "falla": True})
        segunda = self.cobrar("k", {"monto": 5, "falla": True})
        self.assertEqual((primera.estado, segunda.estado, segunda.cuerpo), (500, 500, primera.cuerpo))
        self.assertEqual((cabeceras(segunda)["idempotent-replayed"], self.caja.cobros), ("true", 1))
        roto = self.app.responder(peticion("POST", "/cobro", ("Authorization", "Bearer a"),
                                           ("Idempotency-Key", "j"), cuerpo=b"{no"))
        otra_vez = self.app.responder(peticion("POST", "/cobro", ("Authorization", "Bearer a"),
                                               ("Idempotency-Key", "j"), cuerpo=b"{no"))
        self.assertEqual((roto.estado, otra_vez.estado, cabeceras(otra_vez)["idempotent-replayed"]), (400, 400, "true"))
        self.assertEqual(self.cobrar("j", {"monto": 5}).estado, 422)
        csrf = self.app.responder(peticion("POST", "/protegida", ("Authorization", "Bearer a"), ("Idempotency-Key", "p"), cuerpo=b"{}"))
        self.assertEqual(csrf.estado, 403)
        self.assertEqual(self.cobrar("p", {"monto": 5}).estado, 200)
        sin_csrf = Servidor(csrf=Csrf()).idempotente().post("/x", lambda p: "x")
        self.assertEqual(sin_csrf.responder(peticion("POST", "/x", ("Idempotency-Key", "z"))).estado, 403)

    def test_pag_025_lo_guardado_dura_24_horas(self):
        self.cobrar("k", {"monto": 5})
        dentro = time.time() + 24 * 3600 - 60
        with mock.patch("time.time", return_value=dentro):
            self.assertEqual(cabeceras(self.cobrar("k", {"monto": 5}))["idempotent-replayed"], "true")
        with mock.patch("time.time", return_value=dentro + 120):
            self.assertNotIn("idempotent-replayed", cabeceras(self.cobrar("k", {"monto": 5})))
        self.assertEqual(self.caja.cobros, 2)

    def test_pag_026_el_almacen_se_cambia_y_reservar_es_atomico(self):
        class Compartido(Claves):
            llamadas = []

            def reservar(self, clave, huella, ficha):
                self.llamadas.append(clave)
                return super().reservar(clave, huella, ficha)
        compartido = Compartido()
        uno = Servidor().idempotente(compartido).post("/x", lambda p: {"n": time.time_ns()})
        dos = Servidor().idempotente(compartido).post("/x", lambda p: {"n": time.time_ns()})
        a = uno.responder(peticion("POST", "/x", ("Idempotency-Key", "k")))
        b = dos.responder(peticion("POST", "/x", ("Idempotency-Key", "k")))
        self.assertEqual((a.cuerpo, cabeceras(b)["idempotent-replayed"]), (b.cuerpo, "true"))
        self.assertEqual(len(compartido.llamadas), 2)
        resultados = []
        hilos = [threading.Thread(target=lambda: resultados.append(Claves.reservar(compartido, "c", "h", "f")))
                 for _ in range(20)]
        for hilo in hilos:
            hilo.start()
        for hilo in hilos:
            hilo.join()
        self.assertEqual(resultados.count(None), 1)

    def test_pag_027_lleno_es_503_sin_olvidar_claves(self):
        app = Servidor().idempotente(Claves(maximo=1)).post("/x", lambda p: "x")
        self.assertEqual(app.responder(peticion("POST", "/x", ("Idempotency-Key", "a"))).estado, 200)
        lleno = app.responder(peticion("POST", "/x", ("Idempotency-Key", "b")))
        self.assertEqual(lleno.estado, 503)
        self.assertIn("retry-after", cabeceras(lleno))
        repetida = app.responder(peticion("POST", "/x", ("Idempotency-Key", "a")))
        self.assertEqual(cabeceras(repetida)["idempotent-replayed"], "true")

    def test_pag_027_sin_octetos_libres_es_503_antes_de_la_accion(self):
        corridas = []
        app = Servidor(registro=Registro(self.lineas.append)).idempotente(Claves(octetos=(64 << 10) + 100)) \
            .post("/x", lambda p: corridas.append(time.sleep(0.3)) or "x")
        hilo = threading.Thread(target=app.responder, args=(peticion("POST", "/x", ("Idempotency-Key", "a")),))
        hilo.start()
        time.sleep(0.1)
        lleno = app.responder(peticion("POST", "/x", ("Idempotency-Key", "b")))
        hilo.join()
        self.assertEqual((lleno.estado, len(corridas)), (503, 1))
        self.assertIn("retry-after", cabeceras(lleno))
        self.assertEqual(app.responder(peticion("POST", "/x", ("Idempotency-Key", "c"))).estado, 200)
        self.assertEqual(self.lineas, [])

    def test_pag_030_una_respuesta_que_no_cabe_se_entrega_y_la_clave_queda_usada(self):
        primera = self.app.responder(peticion("POST", "/enorme", ("Idempotency-Key", "k")))
        self.assertEqual((primera.estado, len(primera.cuerpo)), (200, (64 << 10) + 1))
        segunda = self.app.responder(peticion("POST", "/enorme", ("Idempotency-Key", "k")))
        self.assertEqual(segunda.estado, 409)
        self.assertIn(b"no se pudo guardar", segunda.cuerpo)
        self.assertIn("AVISO", "\n".join(self.lineas))
        self.assertNotIn("k\n", "\n".join(self.lineas))


class Revision(Base):

    def test_pag_009_pag_013_un_aviso_repetido_en_curso_es_409_y_no_se_pierde(self):
        entrar, salir = threading.Event(), threading.Event()

        def lenta(p):
            entrar.set()
            salir.wait(5)
            raise RuntimeError("falla a propósito")
        app = Servidor(registro=Registro(self.lineas.append)).aviso("/aviso", SECRETO, lenta)
        cuerpo = evento()
        firma = firmar(cuerpo)
        pedir_aviso = lambda: app.responder(peticion("POST", "/aviso", ("Firma", firma), cuerpo=cuerpo))
        primera = []
        hilo = threading.Thread(target=lambda: primera.append(pedir_aviso()))
        hilo.start()
        entrar.wait(5)
        self.assertEqual(pedir_aviso().estado, 409)
        salir.set()
        hilo.join()
        self.assertEqual(primera[0].estado, 500)
        self.assertEqual(pedir_aviso().estado, 500)

    def test_pag_032_un_aviso_no_pasa_por_la_idempotencia(self):
        cuerpo = evento()
        clave = ("Idempotency-Key", "k")
        malo = self.app.responder(peticion("POST", "/aviso", ("Firma", "t=1,v1=" + "0" * 64), clave, cuerpo=cuerpo))
        bueno = self.app.responder(peticion("POST", "/aviso", ("Firma", firmar(cuerpo)), clave, cuerpo=cuerpo))
        self.assertEqual((malo.estado, bueno.estado), (401, 200))

    def test_pag_033_la_repeticion_no_lleva_set_cookie(self):
        app = Servidor().idempotente().post("/x", lambda p: Respuesta(200, [("Set-Cookie", "a=1")], b"x"))
        primera = app.responder(peticion("POST", "/x", ("Idempotency-Key", "k")))
        segunda = app.responder(peticion("POST", "/x", ("Idempotency-Key", "k")))
        self.assertIn("set-cookie", cabeceras(primera))
        self.assertNotIn("set-cookie", cabeceras(segunda))
        self.assertEqual(cabeceras(segunda)["idempotent-replayed"], "true")

    def test_pag_023_dos_cabeceras_cookie_dan_la_misma_identidad(self):
        sid = "cero_sid=" + "a" * 64
        self.cobrar("k", {"monto": 5}, "", "POST", "/cobro", ("Cookie", "x=1; " + sid))
        dos = self.cobrar("k", {"monto": 5}, "", "POST", "/cobro", ("Cookie", "x=1"), ("Cookie", sid))
        otra = self.cobrar("k", {"monto": 5}, "", "POST", "/cobro", ("Cookie", "x=1"))
        self.assertEqual(cabeceras(dos)["idempotent-replayed"], "true")
        self.assertNotIn("idempotent-replayed", cabeceras(otra))


class Arrendado:
    arriendo = 0.1

    def __init__(self):
        self.entradas = {}
        self.cerrojo = threading.Lock()

    def reservar(self, clave, huella, ficha):
        with self.cerrojo:
            previa = self.entradas.get(clave)
            if previa is not None and (previa[2] is not None or previa[3] > time.monotonic()):
                return previa[1], previa[2]
            self.entradas[clave] = [ficha, huella, None, time.monotonic() + self.arriendo]
            return None

    def renovar(self, clave, ficha):
        with self.cerrojo:
            previa = self.entradas.get(clave)
            if previa is not None and previa[0] == ficha and previa[2] is None:
                previa[3] = time.monotonic() + self.arriendo

    def guardar(self, clave, ficha, respuesta):
        with self.cerrojo:
            previa = self.entradas.get(clave)
            if previa is not None and previa[0] == ficha:
                previa[2] = respuesta


class Reservas(unittest.TestCase):

    def setUp(self):
        self.lineas = []
        self.cobros = []

    def lenta(self, espera):
        def accion(p):
            self.cobros.append(1)
            time.sleep(espera)
            return {"cobro": len(self.cobros)}
        return accion

    def en_paralelo(self, app, espera_antes):
        hilo = threading.Thread(target=app.responder, args=(peticion("POST", "/x", ("Idempotency-Key", "k")),))
        hilo.start()
        time.sleep(espera_antes)
        segunda = app.responder(peticion("POST", "/x", ("Idempotency-Key", "k")))
        hilo.join()
        return segunda

    def test_pag_026_la_marca_en_curso_no_caduca_en_memoria(self):
        app = Servidor().idempotente(Claves(retencion=0.1)).post("/x", self.lenta(0.5))
        self.assertEqual((self.en_paralelo(app, 0.3).estado, len(self.cobros)), (409, 1))

    def test_pag_026_un_almacen_compartido_renueva_la_marca_mientras_corre(self):
        app = Servidor().idempotente(Arrendado()).post("/x", self.lenta(0.6))
        self.assertEqual((self.en_paralelo(app, 0.4).estado, len(self.cobros)), (409, 1))
        repetida = app.responder(peticion("POST", "/x", ("Idempotency-Key", "k")))
        self.assertEqual(cabeceras(repetida)["idempotent-replayed"], "true")

    def test_pag_026_solo_guarda_el_dueno_de_la_reserva(self):
        claves = Claves()
        self.assertIsNone(claves.reservar("k", "h", "b"))
        claves.guardar("k", "a", Respuesta(200, [], b"tarde"))
        self.assertEqual(claves.reservar("k", "h", "c"), ("h", None))
        claves.guardar("k", "b", Respuesta(200, [], b"mia"))
        claves.guardar("k", "b", Respuesta(200, [], b"otra vez"))
        self.assertEqual(claves.reservar("k", "h", "c")[1].cuerpo, b"mia")

    def test_pag_026_tarde_en_un_compartido_no_pisa_la_marca_nueva(self):
        class Dormido(Arrendado):
            primera = None

            def renovar(self, clave, ficha):
                self.primera = self.primera or ficha
                if ficha != self.primera:
                    super().renovar(clave, ficha)
        almacen = Dormido()
        app = Servidor().idempotente(almacen).post("/x", lambda p: self.cobros.append(1) or
                                                     time.sleep(0.4 if len(self.cobros) == 1 else 0.8) or "x")
        primera = threading.Thread(target=app.responder, args=(peticion("POST", "/x", ("Idempotency-Key", "k")),))
        primera.start()
        time.sleep(0.2)
        segunda = threading.Thread(target=app.responder, args=(peticion("POST", "/x", ("Idempotency-Key", "k")),))
        segunda.start()
        primera.join()
        tercera = app.responder(peticion("POST", "/x", ("Idempotency-Key", "k")))
        segunda.join()
        self.assertEqual((tercera.estado, len(self.cobros)), (409, 2))

    def test_pag_023_otras_cookies_y_su_orden_no_cambian_la_identidad(self):
        app = Servidor().idempotente().post("/x", self.lenta(0))
        sid = "cero_sid=" + "c" * 64
        for galleta in ("a=1; " + sid, sid + "; b=2", "z=9; " + sid + "; a=1"):
            app.responder(peticion("POST", "/x", ("Idempotency-Key", "k"), ("Cookie", galleta)))
        self.assertEqual(len(self.cobros), 1)

    def test_pag_032_patch_en_el_camino_de_un_aviso_es_idempotente_y_con_su_tope(self):
        app = Servidor(limite_cuerpo=1000).aviso("/h/{proveedor}", SECRETO, lambda p: "x", tope=10) \
            .idempotente().patch("/h/{proveedor}", self.lenta(0))
        self.assertEqual(app.tope(peticion("POST", "/h/stripe")), 10)
        self.assertEqual(app.tope(peticion("PATCH", "/h/stripe")), 1000)
        for _ in range(2):
            r = app.responder(peticion("PATCH", "/h/stripe", ("Idempotency-Key", "k"), cuerpo=b"{}"))
        self.assertEqual((cabeceras(r)["idempotent-replayed"], len(self.cobros)), ("true", 1))

    def repetir(self, accion, manejar=None):
        cobros = []

        def contada(p):
            cobros.append(1)
            return accion()
        app = Servidor(registro=Registro(self.lineas.append)).idempotente().post("/x", contada)
        if manejar is not None:
            app.manejar(LookupError, manejar)
        primera, segunda = [app.responder(peticion("POST", "/x", ("Idempotency-Key", "k"))) for _ in range(2)]
        self.assertEqual((segunda.estado, segunda.cuerpo, len(cobros)), (primera.estado, primera.cuerpo, 1))
        self.assertEqual(cabeceras(segunda)["idempotent-replayed"], "true")
        return segunda

    def lanzar(self, fallo):
        raise fallo

    def test_pag_031_una_respuesta_imposible_es_un_500_que_se_repite(self):
        for accion in (lambda: {"monto": float("nan")}, lambda: Respuesta(200, [], None), lambda: Respuesta(600),
                       lambda: self.lanzar(Rechazo(600, "raro")), lambda: self.lanzar(Rechazo(99, "raro")),
                       lambda: Respuesta(200, [("X", "a\r\nb")]), lambda: Respuesta(200, [("X", "€")]),
                       lambda: Respuesta(200, None)):
            self.assertEqual(self.repetir(accion).estado, 500)
        self.assertEqual(len(self.lineas), 8)

    def test_pag_024_un_5xx_devuelto_o_lanzado_se_repite_sin_otra_accion(self):
        for estado, accion in ((503, lambda: Respuesta(503, [], b"luego")),
                               (502, lambda: self.lanzar(Rechazo(502, "el proveedor no contesta"))),
                               (500, lambda: self.lanzar(RuntimeError("falla a propósito")))):
            self.assertEqual(self.repetir(accion).estado, estado)

    def test_pag_020_un_cuerpo_mutable_reutilizado_no_cambia_lo_guardado(self):
        for tipo in (bytearray, lambda datos: memoryview(bytearray(datos))):
            bufer = tipo(b"cobro-0")

            def accion(p):
                bufer[-1:] = p.cuerpo
                return Respuesta(200, [], bufer)
            app = Servidor().idempotente().post("/x", accion)
            pagar = lambda n: bytes(app.responder(peticion("POST", "/x", ("Idempotency-Key", "k" + n),
                                                           cuerpo=n.encode())).cuerpo)
            self.assertEqual([pagar(n) for n in "1212"], [b"cobro-1", b"cobro-2", b"cobro-1", b"cobro-2"])

    def test_pag_013_un_aviso_con_respuesta_imposible_no_queda_visto(self):
        for mala in (Respuesta(200, [("X", "a\r\nb")]), Respuesta(200, [("X", "€")]), Respuesta(200, None),
                     Respuesta(600), Respuesta(200, [], None)):
            with self.subTest(mala=mala):
                respuestas = [mala, Respuesta(200)]
                app = Servidor(registro=Registro(self.lineas.append)).aviso("/a", SECRETO, lambda p: respuestas.pop(0))
                cuerpo = evento()
                firma = firmar(cuerpo)
                estados = [app.responder(peticion("POST", "/a", ("Firma", firma), cuerpo=cuerpo)).estado
                           for _ in range(3)]
                self.assertEqual((estados, respuestas), ([500, 200, 200], []))

    def test_pag_024_una_redireccion_se_repite_con_su_location(self):
        self.assertEqual(cabeceras(self.repetir(lambda: redirigir("/recibo/1", 303)))["location"], "/recibo/1")

    def test_pag_024_lo_que_manejar_responde_se_repite(self):
        for estado in (402, 503):
            r = self.repetir(lambda: self.lanzar(LookupError("sin saldo")),
                             lambda p, fallo: Respuesta(estado, [], b"no"))
            self.assertEqual(r.estado, estado)

    def test_pag_026_la_marca_se_renueva_hasta_guardar_la_respuesta(self):
        class Lento(Arrendado):
            def guardar(self, clave, ficha, respuesta):
                time.sleep(0.5)
                return super().guardar(clave, ficha, respuesta)
        app = Servidor().idempotente(Lento()).post("/x", self.lenta(0))
        self.assertEqual((self.en_paralelo(app, 0.3).estado, len(self.cobros)), (409, 1))

    def test_pag_026_un_almacen_caido_es_503_antes_y_no_pierde_la_respuesta_despues(self):
        class Caido(Claves):
            def reservar(self, clave, huella, ficha):
                raise OSError("sin red")
        app = Servidor(registro=Registro(self.lineas.append)).idempotente(Caido()).post("/x", self.lenta(0))
        r = app.responder(peticion("POST", "/x", ("Idempotency-Key", "k")))
        self.assertEqual((r.estado, len(self.cobros)), (503, 0))
        self.assertIn("retry-after", cabeceras(r))

        class Mudo(Claves):
            def guardar(self, clave, ficha, respuesta):
                raise OSError("sin red")
        app = Servidor(registro=Registro(self.lineas.append)).idempotente(Mudo()).post("/x", self.lenta(0)) \
            .post("/y", lambda p: Respuesta(503, [], b"luego"))
        r = app.responder(peticion("POST", "/x", ("Idempotency-Key", "k")))
        self.assertEqual((r.estado, r.cuerpo), (200, b'{"cobro":1}'))
        r = app.responder(peticion("POST", "/y", ("Idempotency-Key", "j")))
        self.assertEqual((r.estado, r.cuerpo), (503, b"luego"))
        self.assertIn("ERROR", "\n".join(self.lineas))

    def test_pag_027_caben_4096_claves_en_curso_y_el_sitio_vuelve(self):
        claves = Claves()
        self.assertEqual((claves.maximo, claves.octetos), (100_000, 256 << 20))
        for n in range(4096):
            self.assertIsNone(claves.reservar(str(n), "h", "f"))
        self.assertRaises(Lleno, claves.reservar, "otra", "h", "f")
        claves.guardar("0", "f", Respuesta(200, [("X", "ab")], b"cde"))
        self.assertEqual(claves.usados, 4095 * (64 << 10) + 6)
        claves.guardar("1", "f", Respuesta(200))
        self.assertIsNone(claves.reservar("otra", "h", "f"))
        with mock.patch("time.time", return_value=time.time() + 24 * 3600 + 1):
            self.assertEqual(claves.reservar("2", "h", "f"), ("h", None))
        self.assertEqual((len(claves.entradas), claves.usados), (4095, 4095 * (64 << 10)))

    def test_pag_030_el_tope_son_64_kib_con_cabeceras(self):
        for sobra in (0, 1):
            cuerpo = b"x" * ((64 << 10) - 10 + sobra)
            app = Servidor(registro=Registro(self.lineas.append)).idempotente() \
                .post("/x", lambda p: Respuesta(200, [("X-Cab", "12345")], cuerpo))
            primera, segunda = [app.responder(peticion("POST", "/x", ("Idempotency-Key", "k"))) for _ in range(2)]
            self.assertEqual((primera.estado, primera.cuerpo), (200, cuerpo))
            self.assertEqual((segunda.estado, len(self.lineas)), (409 if sobra else 200, sobra))
            if not sobra:
                self.assertIs(segunda.cuerpo, cuerpo)

    def test_pag_009_avisos_duplicados_a_la_vez_corren_una_vez(self):
        corridas = []
        app = Servidor().aviso("/aviso", SECRETO, lambda p: corridas.append(1) or time.sleep(0.2) or "x")
        cuerpo = evento()
        firma = firmar(cuerpo)
        estados = []
        hilos = [threading.Thread(target=lambda: estados.append(
            app.responder(peticion("POST", "/aviso", ("Firma", firma), cuerpo=cuerpo)).estado)) for _ in range(8)]
        for hilo in hilos:
            hilo.start()
        for hilo in hilos:
            hilo.join()
        self.assertEqual((len(corridas), sorted(estados)), (1, [200] + [409] * 7))
        self.assertEqual(app.responder(peticion("POST", "/aviso", ("Firma", firma), cuerpo=cuerpo)).estado, 200)
        self.assertEqual(len(corridas), 1)


class Red(unittest.TestCase):

    def setUp(self):
        self.caja = Caja()
        self.app = Servidor().aviso("/aviso", SECRETO, self.caja.avisar).idempotente().post("/cobro", self.caja.cobrar)
        hilo = threading.Thread(target=self.app.escuchar, args=(0,), daemon=True)
        hilo.start()
        self.app.listo.wait(5)
        self.addCleanup(hilo.join, 5)
        self.addCleanup(self.app.cerrar)

    def test_pag_003_un_aviso_por_trozos_verifica(self):
        cuerpo = evento()
        trozos = b"".join(f"{len(p):x}\r\n".encode() + p + b"\r\n" for p in (cuerpo[:9], cuerpo[9:])) + b"0\r\n\r\n"
        estado, _, _ = pedir(self.app.puerto, b"POST /aviso HTTP/1.1\r\nHost: x\r\nConnection: close\r\n"
                             b"Firma: " + firmar(cuerpo).encode() + b"\r\nTransfer-Encoding: chunked\r\n\r\n" + trozos)
        self.assertEqual(estado, 200)

    def test_pag_011_un_content_length_grande_es_413_sin_esperar_el_cuerpo(self):
        inicio = time.monotonic()
        estado, _, _ = pedir(self.app.puerto, b"POST /aviso HTTP/1.1\r\nHost: x\r\nFirma: t=1,v1=00\r\n"
                             b"Content-Length: 1048577\r\n\r\n")
        self.assertEqual(estado, 413)
        self.assertLess(time.monotonic() - inicio, 3)

    def test_pag_001_pag_011_pag_020_pag_023_en_http2(self):
        c = Cliente(self.app.puerto)
        self.addCleanup(c.cerrar)
        cuerpo = evento()
        c.mandar(cab(1, codificar([(":method", "POST"), (":scheme", "http"), (":path", "/aviso"),
                                   (":authority", "x"), ("firma", firmar(cuerpo))]), FIN_CABECERAS), datos(1, cuerpo))
        self.assertEqual(c.respuesta(1).estado, 200)
        c.mandar(cab(3, codificar([(":method", "POST"), (":scheme", "http"), (":path", "/aviso"),
                                   (":authority", "x"), ("firma", "t=1,v1=00"),
                                   ("content-length", str((1 << 20) + 1))]), FIN_CABECERAS))
        self.assertEqual(c.respuesta(3).estado, 413)
        for id in (5, 7):
            c.mandar(cab(id, codificar([(":method", "POST"), (":scheme", "http"), (":path", "/cobro"),
                                        (":authority", "x"), ("idempotency-key", "k")]), FIN_CABECERAS),
                     datos(id, b'{"monto":1}'))
            self.assertEqual(c.respuesta(id).estado, 200)
        self.assertEqual(c.flujo(7).cabeceras.get("idempotent-replayed"), "true")
        sid = "cero_sid=" + "b" * 64
        for id, galletas in ((9, [("cookie", "x=1"), ("cookie", sid)]), (11, [("cookie", "x=1; " + sid)])):
            c.mandar(cab(id, codificar([(":method", "POST"), (":scheme", "http"), (":path", "/cobro"),
                                        (":authority", "x"), ("idempotency-key", "c"), *galletas]), FIN_CABECERAS),
                     datos(id, b'{"monto":1}'))
            self.assertEqual(c.respuesta(id).estado, 200)
        self.assertEqual(c.flujo(11).cabeceras.get("idempotent-replayed"), "true")
        self.assertEqual((self.caja.avisos, self.caja.cobros), (["evt_1"], 2))


if __name__ == "__main__":
    unittest.main()
