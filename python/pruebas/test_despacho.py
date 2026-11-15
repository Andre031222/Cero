import contextlib
import io
import json
import threading
import unittest
from dataclasses import dataclass, field

from cero.dependencias import Ciclo, Dependencias
from cero.peticion import Peticion, Rechazo
from cero.respuesta import Respuesta, descarga, redirigir, texto
from cero.ruta import Router
from cero.servidor import Servidor
from cero.vinculo import Cabecera, vincular

from pruebas.test_servidor import pedir


def peticion(verbo, destino, cuerpo=b"", cabeceras=()):
    camino, _, consulta = destino.partition("?")
    return Peticion(verbo, destino, camino, consulta, "HTTP/1.1",
                    [("host", "x"), *cabeceras], bytearray(cuerpo))


def cabecera(respuesta, nombre):
    return next((v for n, v in respuesta.cabeceras if n.lower() == nombre.lower()), None)


@dataclass
class Direccion:
    ciudad: str


@dataclass
class Alta:
    nombre: str
    edad: int
    direccion: Direccion = None


@dataclass
class Nodo:
    n: int
    hijos: list["Nodo"]


def campos_de(tipo):
    def accion(datos: tipo):
        return datos
    return accion


def uno(id: int):
    return {"id": id, "tipo": type(id).__name__}


def busca(q: str = "", pagina: int = 1, orden=None):
    return {"q": q, "pagina": pagina, "orden": orden}


def alta(datos: Alta):
    return {"nombre": datos.nombre, "edad": datos.edad,
            "ciudad": datos.direccion.ciudad if datos.direccion else None}


def quien(token=Cabecera("X-Token"), limite: int = Cabecera("X-Limite")):
    return {"token": token, "limite": limite}


def servidor_vinculado():
    router = Router()
    router.get("/usuarios/{id}", vincular(uno))
    router.get("/busca", vincular(busca))
    router.post("/alta", vincular(alta))
    router.get("/quien", vincular(quien))
    router.get("/con/{id}", vincular(lambda id, peticion: f"{id} {peticion.verbo}"))
    return Servidor(router)


def json_de(respuesta):
    return json.loads(respuesta.cuerpo)


class Vinculo(unittest.TestCase):

    def setUp(self):
        self.servidor = servidor_vinculado()

    def pedir(self, *argumentos, **ajustes):
        return self.servidor.responder(peticion(*argumentos, **ajustes))

    def test_rut_014_la_variable_llega_con_el_tipo_declarado(self):
        self.assertEqual(json_de(self.pedir("GET", "/usuarios/42")), {"id": 42, "tipo": "int"})

    def test_rut_014_cada_tipo_declarado_se_convierte(self):
        def tipos(n: int, x: float, si: bool, s: str):
            return [n, x, si, s]
        accion = vincular(tipos)
        p = peticion("GET", "/?n=-3&x=2.5&si=true&s=7")
        self.assertEqual(accion(p), [-3, 2.5, True, "7"])

    def test_rut_015_una_variable_que_no_convierte_es_400(self):
        for camino in ("/usuarios/siete", "/usuarios/1_000", "/usuarios/%207", "/usuarios/" + "9" * 40):
            self.assertEqual(self.pedir("GET", camino).estado, 400, camino)
        self.assertEqual(self.pedir("GET", "/busca?pagina=dos").estado, 400)

    def test_rut_015_el_400_dice_que_parametro_y_que_esperaba(self):
        respuesta = self.pedir("GET", "/usuarios/siete")
        self.assertEqual(respuesta.cuerpo.decode(), "id debe ser un entero")

    def test_rut_015_un_decimal_raro_tampoco_convierte(self):
        def flotante(x: float):
            return x
        for raro in ("nan", "inf", "1e999", "-1e999", "1e9999x", ""):
            with self.assertRaises(Rechazo) as fallo:
                vincular(flotante)(peticion("GET", f"/?x={raro}"))
            self.assertEqual(fallo.exception.estado, 400)

    def test_rut_016_ausente_toma_el_defecto_y_vacio_no_es_ausente(self):
        self.assertEqual(json_de(self.pedir("GET", "/busca")), {"q": "", "pagina": 1, "orden": None})
        self.assertEqual(json_de(self.pedir("GET", "/busca?orden=")),
                         {"q": "", "pagina": 1, "orden": ""})
        self.assertEqual(json_de(self.pedir("GET", "/busca?q=gatos&pagina=3&orden=fecha")),
                         {"q": "gatos", "pagina": 3, "orden": "fecha"})

    def test_rut_016_demasiados_campos_en_la_consulta_es_400(self):
        destino = "/busca?" + "&".join(f"c{i}=1" for i in range(200))
        self.assertEqual(self.pedir("GET", destino).estado, 400)

    def test_rut_017_el_cuerpo_json_llega_como_tipo_estructurado(self):
        cuerpo = json.dumps({"nombre": "ana", "edad": 30, "direccion": {"ciudad": "Lima"}})
        self.assertEqual(json_de(self.pedir("POST", "/alta", cuerpo.encode())),
                         {"nombre": "ana", "edad": 30, "ciudad": "Lima"})
        self.assertEqual(json_de(self.pedir("POST", "/alta", b'{"nombre":"ana","edad":1}')),
                         {"nombre": "ana", "edad": 1, "ciudad": None})

    def test_rut_017_un_cuerpo_que_no_encaja_es_400(self):
        for cuerpo in (b"no es json", b"[1]", b'{"nombre":"ana"}', b'{"nombre":"ana","edad":"x"}',
                       b'{"nombre":"ana","edad":1,"direccion":{"ciudad":3}}',
                       b'{"nombre":"ana","edad":true}'):
            self.assertEqual(self.pedir("POST", "/alta", cuerpo).estado, 400, cuerpo)

    def rechaza(self, accion, cuerpo):
        with self.assertRaises(Rechazo, msg=cuerpo) as fallo:
            accion(peticion("POST", "/", cuerpo))
        self.assertEqual(fallo.exception.estado, 400, cuerpo[:40])
        return fallo.exception.motivo

    def test_rut_017_el_json_del_cuerpo_es_estricto(self):
        @dataclass
        class Medida:
            x: float
        accion = vincular(campos_de(Medida))
        for cuerpo in (b'{"x":NaN}', b'{"x":Infinity}', b'{"x":-Infinity}', b'{"x":1e999}',
                       b'{"x":1,"x":2}', b"[" * 100000 + b"]" * 100000, b'{"x":1}\xff'):
            self.rechaza(accion, cuerpo)
        self.assertEqual(accion(peticion("POST", "/", b'{"x":2.5}')).x, 2.5)

    def test_rut_017_los_tipos_de_los_campos_se_cumplen(self):
        @dataclass
        class Sub:
            n: int

        @dataclass
        class Todo:
            nombre: str
            etiquetas: list[str] = None
            puntos: dict[str, int] = None
            sub: Sub | None = None
            subs: list[Sub] = None
            nota: str | None = None
        accion = vincular(campos_de(Todo))
        for cuerpo in ('{"nombre":null}', '{"nombre":"a","etiquetas":[1,{"a":2}]}',
                       '{"nombre":"a","etiquetas":"zz"}', '{"nombre":"a","puntos":{"a":"b"}}',
                       '{"nombre":"a","puntos":[1]}', '{"nombre":"a","subs":[{"n":"x"}]}',
                       '{"nombre":"a","sub":{}}', '{"nombre":"a","etiquetas":null}'):
            self.rechaza(accion, cuerpo.encode())
        bueno = ('{"nombre":"a","etiquetas":["x"],"puntos":{"a":1},"sub":null,'
                 '"subs":[{"n":2}],"nota":null}')
        todo = accion(peticion("POST", "/", bueno.encode()))
        self.assertEqual((todo.etiquetas, todo.puntos, todo.sub, todo.subs[0].n),
                         (["x"], {"a": 1}, None, 2))
        self.assertEqual(accion(peticion("POST", "/", b'{"nombre":"a","sub":{"n":1}}')).sub.n, 1)

    def test_rut_017_los_mensajes_dicen_que_campo_falla(self):
        @dataclass
        class Interno:
            nombre: str
            rol: str = field(default="lector", init=False)

            def __post_init__(self):
                if self.nombre == "raro":
                    raise TypeError("algo interno")
        accion = vincular(campos_de(Interno))
        casos = {b'{}': "falta nombre", b'{"nombre":"a","rol":"admin"}': "rol no se puede fijar",
                 b'{"nombre":"raro"}': "el cuerpo no es válido",
                 b'[]': "el cuerpo debe ser un objeto",
                 b'{"nombre":1}': "nombre debe ser texto"}
        for cuerpo, motivo in casos.items():
            self.assertEqual(self.rechaza(accion, cuerpo), motivo)
        self.assertEqual(self.rechaza(vincular(alta), b'{"nombre":"a","edad":1,"direccion":{}}'),
                         "falta direccion.ciudad")
        self.assertEqual(accion(peticion("POST", "/", b'{"nombre":"a"}')).rol, "lector")

    def test_rut_017_lo_que_no_se_sabe_comprobar_falla_al_registrar(self):
        for tipo in (list[set], dict[int, str], set, object, tuple[int], int | str):
            @dataclass
            class Raro:
                x: tipo
            with self.assertRaises(TypeError, msg=repr(tipo)):
                vincular(campos_de(Raro))

    def test_rut_017_un_tipo_que_se_contiene_a_si_mismo(self):
        accion = vincular(campos_de(Nodo))
        nodo = accion(peticion("POST", "/", b'{"n":1,"hijos":[{"n":2,"hijos":[]}]}'))
        self.assertEqual(nodo.hijos[0].n, 2)
        self.rechaza(accion, b'{"n":1,"hijos":[{"n":2,"hijos":[{"n":"x","hijos":[]}]}]}')

    def test_rut_017_un_anidamiento_hondo_es_400(self):
        hondo = b'{"n":1,"hijos":[' * 3000 + b'{"n":1,"hijos":[]}' + b"]}" * 3000
        self.assertEqual(self.rechaza(vincular(campos_de(Nodo)), hondo), "el cuerpo anida demasiado")

    def test_rut_017_un_entero_en_un_campo_decimal_llega_como_decimal(self):
        @dataclass
        class Medida:
            x: float
            xs: list[float]
        medida = vincular(campos_de(Medida))(peticion("POST", "/", b'{"x":2,"xs":[1,2.5]}'))
        self.assertIs(type(medida.x), float)
        self.assertEqual([type(v) for v in medida.xs], [float, float])

    def test_rut_018_una_cabecera_ausente_queda_sin_valor(self):
        self.assertEqual(json_de(self.pedir("GET", "/quien")), {"token": None, "limite": None})
        con = self.pedir("GET", "/quien", cabeceras=[("x-token", "abc"), ("x-limite", "5")])
        self.assertEqual(json_de(con), {"token": "abc", "limite": 5})
        self.assertEqual(self.pedir("GET", "/quien", cabeceras=[("x-limite", "x")]).estado, 400)

    def test_la_peticion_llega_por_su_nombre_o_por_su_tipo(self):
        self.assertEqual(self.pedir("GET", "/con/7").cuerpo, b"7 GET")
        self.assertEqual(vincular(lambda p: p)(peticion("GET", "/?p=1")), "1")
        self.assertIsNone(vincular(lambda yo: yo)(peticion("GET", "/")))
        def tipada(quien: Peticion):
            return quien.verbo
        self.assertEqual(vincular(tipada)(peticion("DELETE", "/")), "DELETE")

    def test_un_parametro_que_no_se_puede_vincular_falla_al_declararlo(self):
        def lista(x: list):
            return x
        with self.assertRaises(TypeError):
            vincular(lista)
        with self.assertRaises(TypeError):
            vincular(lambda *resto: resto)
        with self.assertRaises(TypeError):
            vincular(lambda x, /: x)


class Forma(unittest.TestCase):

    def test_rut_019_cadena_es_texto_y_objeto_es_json(self):
        servidor = Servidor(Router())
        servidor.router.get("/t", lambda p: "hola")
        servidor.router.get("/o", lambda p: Alta("ana", 3))
        servidor.router.get("/d", lambda p: {"a": 1})
        t = servidor.responder(peticion("GET", "/t"))
        self.assertEqual((cabecera(t, "content-type"), t.cuerpo),
                         ("text/plain; charset=utf-8", b"hola"))
        o = servidor.responder(peticion("GET", "/o"))
        self.assertEqual(cabecera(o, "content-type"), "application/json")
        self.assertEqual(json_de(o), {"nombre": "ana", "edad": 3, "direccion": None})
        self.assertEqual(json_de(servidor.responder(peticion("GET", "/d"))), {"a": 1})

    def test_rut_020_nada_es_204(self):
        servidor = Servidor(Router())
        servidor.router.get("/", lambda p: None)
        respuesta = servidor.responder(peticion("GET", "/"))
        self.assertEqual((respuesta.estado, respuesta.cuerpo), (204, b""))

    def test_rut_021_redireccion_302_con_location(self):
        respuesta = redirigir("/destino?x=1")
        self.assertEqual((respuesta.estado, cabecera(respuesta, "location")), (302, "/destino?x=1"))
        self.assertEqual(redirigir("/otro", 301).estado, 301)

    def test_rut_021_el_destino_se_codifica(self):
        self.assertEqual(cabecera(redirigir("/☃ ñ?a=%20"), "location"), "/%E2%98%83%20%C3%B1?a=%20")
        self.assertEqual(cabecera(redirigir("/a\r\nSet-Cookie: x\x00\x7f\xe9"), "location"),
                         "/a%0D%0ASet-Cookie:%20x%00%7F%C3%A9")
        router = Router()
        router.get("/", lambda p: redirigir("/☃"))
        self.assertEqual(Servidor(router).responder(peticion("GET", "/")).estado, 302)

    def test_rut_019_el_json_nunca_sale_con_nan(self):
        router = Router()
        router.get("/", lambda p: {"x": float("nan")})
        with contextlib.redirect_stderr(io.StringIO()):
            respuesta = Servidor(router).responder(peticion("GET", "/"))
        self.assertEqual(respuesta.estado, 500)

    def test_rut_022_el_nombre_de_la_descarga_se_sanea(self):
        hostil = 'a"; filename=x.exe\r\nSet-Cookie: robo=1'
        disposicion = cabecera(descarga(b"x", hostil), "content-disposition")
        self.assertNotIn("\r", disposicion)
        self.assertNotIn("\n", disposicion)
        self.assertEqual(disposicion.count('"'), 2)
        self.assertNotIn("Set-Cookie: ", disposicion)
        self.assertTrue(disposicion.startswith('attachment; filename="a__ filename_x.exe__Set-Cookie_'))

    def test_rut_022_sin_rutas_ni_nombres_vacios(self):
        self.assertEqual(cabecera(descarga(b"", "../../etc/passwd"), "content-disposition"),
                         'attachment; filename="passwd"')
        self.assertEqual(cabecera(descarga(b"", "..\\..\\boot.ini"), "content-disposition"),
                         'attachment; filename="boot.ini"')
        self.assertEqual(cabecera(descarga(b"", ".."), "content-disposition"),
                         'attachment; filename="descarga"')

    def test_rut_022_las_tildes_viajan_codificadas(self):
        disposicion = cabecera(descarga(b"", "año 2026.pdf"), "content-disposition")
        self.assertEqual(disposicion, "attachment; filename=\"a_o 2026.pdf\"; "
                                      "filename*=UTF-8''a%C3%B1o%202026.pdf")

    def test_rut_023_el_binario_llega_integro_por_el_socket(self):
        todos = bytes(range(256)) * 64
        router = Router()
        router.post("/eco", lambda p: bytes(p.cuerpo))
        router.get("/archivo", lambda p: descarga(todos, "todo.bin"))
        servidor = Servidor(router)
        threading.Thread(target=servidor.escuchar, args=(0,), daemon=True).start()
        servidor.listo.wait(5)
        try:
            crudo = (b"POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: %d\r\n\r\n" % len(todos))
            estado, _, cuerpo = pedir(servidor.puerto, crudo + todos)
            self.assertEqual((estado, cuerpo), (200, todos))
            estado, cabeceras, cuerpo = pedir(servidor.puerto, b"GET /archivo HTTP/1.1\r\nHost: x\r\n\r\n")
            self.assertEqual((estado, cuerpo), (200, todos))
            self.assertEqual(cabeceras["content-type"], "application/octet-stream")
        finally:
            servidor.cerrar()


class Errores(unittest.TestCase):

    def setUp(self):
        router = Router()
        router.get("/falla/{id}", lambda p: 1 / 0)
        router.get("/secreto", self.secreto)
        router.get("/prohibido", self.prohibido)
        router.get("/propio", self.propio)
        self.servidor = Servidor(router)

    def secreto(self, p):
        raise RuntimeError("clave=SECRETO-7f3")

    def prohibido(self, p):
        raise Rechazo(403, "no puedes ver esto")

    def propio(self, p):
        raise PermissionError("ruta prohibida")

    def pedir(self, destino):
        with contextlib.redirect_stderr(io.StringIO()) as registro:
            return self.servidor.responder(peticion("GET", destino)), registro.getvalue()

    def test_rut_024_500_sin_filtrar_el_mensaje(self):
        respuesta, registro = self.pedir("/secreto")
        self.assertEqual(respuesta.estado, 500)
        self.assertNotIn(b"SECRETO", respuesta.cuerpo)
        self.assertIn("SECRETO-7f3", registro)

    def test_rut_025_el_500_nombra_la_ruta_que_fallo(self):
        respuesta, _ = self.pedir("/falla/7")
        self.assertEqual(respuesta.cuerpo, "error interno en GET /falla/7".encode())

    def test_rut_026_un_fallo_con_estado_lo_conserva(self):
        respuesta, registro = self.pedir("/prohibido")
        self.assertEqual((respuesta.estado, respuesta.cuerpo), (403, "no puedes ver esto".encode()))
        self.assertEqual(registro, "")

    def test_rut_027_un_manejador_fija_el_estado_y_el_cuerpo(self):
        self.servidor.manejar(PermissionError,
                              lambda p, fallo: texto(451, f"{p.camino}: {fallo}"))
        self.servidor.manejar(OSError, lambda p, fallo: texto(503, "no debería tocarle"))
        respuesta, _ = self.pedir("/propio")
        self.assertEqual((respuesta.estado, respuesta.cuerpo), (451, b"/propio: ruta prohibida"))

    def test_rut_027_el_manejador_sirve_a_la_familia_y_puede_devolver_objetos(self):
        self.servidor.manejar(ArithmeticError, lambda p, fallo: {"error": type(fallo).__name__})
        respuesta, _ = self.pedir("/falla/1")
        self.assertEqual((respuesta.estado, json_de(respuesta)), (200, {"error": "ZeroDivisionError"}))

    def test_rut_026_un_rechazo_en_el_middleware_conserva_su_estado(self):
        def portero(p, siguiente):
            raise Rechazo(401, "sin credenciales")
        self.servidor.usar(portero)
        for destino in ("/secreto", "/no-existe"):
            respuesta, registro = self.pedir(destino)
            self.assertEqual((respuesta.estado, respuesta.cuerpo), (401, b"sin credenciales"))
            self.assertEqual(cabecera(respuesta, "x-content-type-options"), "nosniff")
            self.assertEqual(registro, "")

    def test_rut_027_los_manejadores_ven_lo_que_falla_en_el_middleware(self):
        def portero(p, siguiente):
            raise PermissionError("capa")
        self.servidor.usar(portero)
        self.servidor.manejar(PermissionError, lambda p, fallo: texto(451, str(fallo)))
        respuesta, _ = self.pedir("/no-existe")
        self.assertEqual((respuesta.estado, respuesta.cuerpo), (451, b"capa"))
        self.assertEqual(cabecera(respuesta, "x-content-type-options"), "nosniff")

    def test_rut_027_un_manejador_que_falla_es_500(self):
        self.servidor.manejar(RuntimeError, lambda p, fallo: 1 / 0)
        respuesta, registro = self.pedir("/secreto")
        self.assertEqual(respuesta.estado, 500)
        self.assertNotIn(b"SECRETO", respuesta.cuerpo)
        self.assertIn("ZeroDivisionError", registro)

    def test_rut_027_cada_manejador_corre_una_vez(self):
        llamadas = []

        def relanza(p, fallo):
            llamadas.append(type(fallo).__name__)
            raise RuntimeError("otra vez")
        self.servidor.manejar(RuntimeError, relanza)
        self.servidor.usar(lambda p, siguiente: siguiente(p))
        self.servidor.usar(lambda p, siguiente: siguiente(p))
        respuesta, registro = self.pedir("/secreto")
        self.assertEqual((respuesta.estado, llamadas), (500, ["RuntimeError"]))
        self.assertIn("otra vez", registro)

        def portero(p, siguiente):
            raise RuntimeError("capa")
        llamadas.clear()
        self.servidor.usar(portero)
        respuesta, _ = self.pedir("/no-existe")
        self.assertEqual((respuesta.estado, llamadas), (500, ["RuntimeError"]))


def capa(nombre, orden):
    def envolver(peticion, siguiente):
        orden.append(f"{nombre}>")
        respuesta = siguiente(peticion)
        orden.append(f"<{nombre}")
        return Respuesta(respuesta.estado, [*respuesta.cabeceras, (f"X-{nombre}", "1")],
                         respuesta.cuerpo)
    return envolver


class Middleware(unittest.TestCase):

    def setUp(self):
        self.orden = []
        router = Router()
        router.get("/", lambda p: self.orden.append("accion") or "ok")
        router.post("/solo-post", lambda p: "ok")
        self.servidor = Servidor(router)
        self.servidor.usar(capa("a", self.orden))
        self.servidor.usar(capa("b", self.orden))

    def test_rut_028_envuelve_en_el_orden_declarado(self):
        respuesta = self.servidor.responder(peticion("GET", "/"))
        self.assertEqual(self.orden, ["a>", "b>", "accion", "<b", "<a"])
        self.assertEqual((cabecera(respuesta, "x-a"), cabecera(respuesta, "x-b")), ("1", "1"))

    def test_rut_028_una_capa_puede_cortar_sin_llamar_a_la_accion(self):
        self.servidor.usar(lambda p, siguiente: texto(401, "fuera"))
        respuesta = self.servidor.responder(peticion("GET", "/"))
        self.assertEqual(respuesta.estado, 401)
        self.assertNotIn("accion", self.orden)
        self.assertEqual(cabecera(respuesta, "x-a"), "1")

    def test_rut_029_un_404_pasa_por_el_pipeline(self):
        respuesta = self.servidor.responder(peticion("GET", "/no-existe"))
        self.assertEqual(respuesta.estado, 404)
        self.assertEqual(self.orden, ["a>", "b>", "<b", "<a"])
        self.assertEqual(cabecera(respuesta, "x-b"), "1")

    def test_rut_029_y_un_405_tambien(self):
        respuesta = self.servidor.responder(peticion("GET", "/solo-post"))
        self.assertEqual((respuesta.estado, cabecera(respuesta, "x-a")), (405, "1"))

    def test_rut_030_el_manejador_por_defecto_atiende_lo_no_enrutado(self):
        self.servidor.por_defecto(lambda p: texto(200, "por defecto " + p.camino))
        respuesta = self.servidor.responder(peticion("GET", "/cualquier/cosa"))
        self.assertEqual((respuesta.estado, respuesta.cuerpo), (200, b"por defecto /cualquier/cosa"))
        self.assertEqual((cabecera(respuesta, "x-a"), cabecera(respuesta, "x-b")), ("1", "1"))

    def test_rut_031_el_manejador_por_defecto_no_tapa_el_405(self):
        self.servidor.por_defecto(lambda p: "por defecto")
        respuesta = self.servidor.responder(peticion("GET", "/solo-post"))
        self.assertEqual((respuesta.estado, cabecera(respuesta, "allow")), (405, "POST"))

    def test_una_capa_que_falla_es_500_y_no_tumba_nada(self):
        self.servidor.usar(lambda p, siguiente: 1 / 0)
        with contextlib.redirect_stderr(io.StringIO()):
            respuesta = self.servidor.responder(peticion("GET", "/"))
            otra = self.servidor.responder(peticion("GET", "/no-existe"))
        self.assertEqual((respuesta.estado, otra.estado), (500, 500))


class Gallina:
    pass


class Huevo:
    pass


class Contenedor(unittest.TestCase):

    def con_ciclo(self):
        dependencias = Dependencias()
        dependencias.registrar(Gallina, lambda d: (d.obtener(Huevo), Gallina())[1])
        dependencias.registrar(Huevo, lambda d: (d.obtener(Gallina), Huevo())[1])
        return dependencias

    def test_rut_035_un_ciclo_se_detecta_y_se_dice(self):
        dependencias = self.con_ciclo()
        with self.assertRaises(Ciclo) as fallo:
            dependencias.obtener(Gallina)
        self.assertEqual(str(fallo.exception), "ciclo de dependencias: Gallina -> Huevo -> Gallina")

    def test_rut_035_tras_el_ciclo_el_contenedor_sigue_igual(self):
        dependencias = self.con_ciclo()
        for _ in range(2):
            with self.assertRaises(Ciclo):
                dependencias.obtener(Huevo)
        self.assertEqual(dependencias.en_curso, [])

    def test_rut_035_una_dependencia_de_si_misma_tambien_es_ciclo(self):
        dependencias = Dependencias()
        dependencias.registrar("yo", lambda d: d.obtener("yo"))
        with self.assertRaisesRegex(Ciclo, "yo"):
            dependencias.obtener("yo")

    def test_rut_035_en_una_peticion_un_ciclo_es_500(self):
        dependencias = self.con_ciclo()
        router = Router()
        router.get("/", lambda p: dependencias.obtener(Gallina) and "nunca")
        with contextlib.redirect_stderr(io.StringIO()) as registro:
            respuesta = Servidor(router).responder(peticion("GET", "/"))
        self.assertEqual(respuesta.estado, 500)
        self.assertIn("ciclo de dependencias", registro.getvalue())

    def test_una_cadena_sin_ciclo_se_resuelve_una_vez(self):
        construidos = []
        dependencias = Dependencias()
        dependencias.registrar("reloj", lambda d: construidos.append(1) or object())
        dependencias.registrar("agenda", lambda d: ("agenda", d.obtener("reloj")))
        agenda = dependencias.obtener("agenda")
        self.assertIs(agenda[1], dependencias.obtener("reloj"))
        self.assertEqual(construidos, [1])
        with self.assertRaises(LookupError):
            dependencias.obtener("nada")
        with self.assertRaises(ValueError):
            dependencias.registrar("reloj", lambda d: None)


if __name__ == "__main__":
    unittest.main()
