<?php

use Cero\Cabecera;
use Cero\Ciclo;
use Cero\Dependencias;
use Cero\Peticion;
use Cero\Rechazo;
use function Cero\{descarga, json, redirigir, servidor, texto};

final class Direccion
{
    public function __construct(public string $ciudad, public ?string $calle = null)
    {
    }
}

final class Alta
{
    public function __construct(public string $nombre, public int $edad, public float $peso, public Direccion $direccion, public array $etiquetas = [], public bool $activo = true)
    {
    }
}

final class NoEncontrado extends RuntimeException
{
}

function prueba_rut_014_la_variable_se_convierte_al_tipo_declarado(): void
{
    $s = callado()->get('/n/{id}', fn(int $id) => ['id' => $id, 'tipo' => get_debug_type($id)])
        ->get('/f/{x}', fn(float $x) => ['x' => $x])
        ->get('/b/{si}', fn(bool $si) => ['si' => $si]);
    igual(['id' => 42, 'tipo' => 'int'], json_de(pedir($s, 'GET', '/n/42')));
    igual(['x' => 2.5], json_de(pedir($s, 'GET', '/f/2.5')));
    igual(['si' => true], json_de(pedir($s, 'GET', '/b/true')));
    igual(['si' => false], json_de(pedir($s, 'GET', '/b/0')));
}

function prueba_rut_015_una_variable_que_no_convierte_es_400(): void
{
    $s = callado()->get('/n/{id}', fn(int $id) => $id)->get('/f/{x}', fn(float $x) => $x)->get('/b/{si}', fn(bool $si) => $si);
    foreach (['/n/abc', '/n/1.5', '/n/99999999999999999999', '/n/%EF%BC%91', '/f/1e999', '/f/nan', '/f/0x10', '/b/yes'] as $camino) {
        igual(400, pedir($s, 'GET', $camino)->estado, $camino);
    }
    $q = callado()->get('/n', fn(int $n) => $n)->get('/f', fn(float $x) => $x);
    igual(400, pedir($q, 'GET', '/n?n=5%0A')->estado, 'un salto de línea detrás del entero');
    igual(400, pedir($q, 'GET', '/f?x=1.5%0A')->estado, 'un salto de línea detrás del real');
}

function prueba_rut_016_defecto_y_cadena_vacia_se_distinguen(): void
{
    $s = callado()->get('/q', fn(int $pagina = 1, string $filtro = 'todos', ?string $orden = null) => [$pagina, $filtro, $orden]);
    igual([1, 'todos', null], json_de(pedir($s, 'GET', '/q')));
    igual([3, '', null], json_de(pedir($s, 'GET', '/q?pagina=3&filtro=')));
    igual(400, pedir($s, 'GET', '/q?pagina=x')->estado);
    $obligado = callado()->get('/r', fn(string $termino) => $termino);
    igual(400, pedir($obligado, 'GET', '/r')->estado, 'sin defecto y sin valor');
    igual('', pedir($obligado, 'GET', '/r?termino=')->cuerpo, 'vacío no es ausente');
}

function prueba_rut_017_el_cuerpo_json_se_vincula_a_una_clase(): void
{
    $s = callado()->post('/alta', fn(Alta $a) => ['nombre' => $a->nombre, 'edad' => $a->edad, 'peso' => $a->peso, 'ciudad' => $a->direccion->ciudad, 'activo' => $a->activo]);
    $bueno = '{"nombre":"ana","edad":30,"peso":61,"direccion":{"ciudad":"Puno"}}';
    igual(['nombre' => 'ana', 'edad' => 30, 'peso' => 61.0, 'ciudad' => 'Puno', 'activo' => true], json_de(pedir($s, 'POST', '/alta', [], $bueno)));
    $malos = [
        'no es json' => 'nombre=ana',
        'falta un campo' => '{"nombre":"ana","peso":1,"direccion":{"ciudad":"x"}}',
        'texto donde va entero' => '{"nombre":"ana","edad":"30","peso":1,"direccion":{"ciudad":"x"}}',
        'verdadero donde va entero' => '{"nombre":"ana","edad":true,"peso":1,"direccion":{"ciudad":"x"}}',
        'null donde no se admite' => '{"nombre":null,"edad":1,"peso":1,"direccion":{"ciudad":"x"}}',
        'objeto anidado que no es objeto' => '{"nombre":"a","edad":1,"peso":1,"direccion":"Puno"}',
        'entero enorme' => '{"nombre":"a","edad":123456789012345678901234567890,"peso":1,"direccion":{"ciudad":"x"}}',
        'una lista arriba' => '[1,2]',
        'anidado demasiado hondo' => str_repeat('[', 200) . str_repeat(']', 200),
    ];
    foreach ($malos as $que => $cuerpo) {
        igual(400, pedir($s, 'POST', '/alta', [], $cuerpo)->estado, $que);
    }
    $r = pedir($s, 'POST', '/alta', [], '{"nombre":"a","edad":"x","peso":1,"direccion":{"ciudad":"x"}}');
    cierto(str_contains($r->cuerpo, 'edad'), "el mensaje nombra el campo: {$r->cuerpo}");
}

function prueba_rut_017_un_tipo_que_no_se_puede_leer_falla_al_registrar(): void
{
    lanza(InvalidArgumentException::class, fn() => servidor()->post('/x', fn(DateTimeZone|int $z) => 1), 'tipo compuesto');
    lanza(InvalidArgumentException::class, fn() => servidor()->get('/x/{d}', fn(Alta $d) => 1), 'una clase no sale de la ruta');
}

function prueba_rut_018_una_cabecera_ausente_queda_sin_valor(): void
{
    $s = callado()->get('/h', fn(#[Cabecera('X-Cuenta')] ?int $cuenta, #[Cabecera('X-Nombre')] ?string $nombre) => [$cuenta, $nombre]);
    igual([null, null], json_de(pedir($s, 'GET', '/h')));
    $peticion = Cero\cabeza("GET /h HTTP/1.1\r\nHost: x\r\nX-Cuenta: 7\r\nX-Nombre: ana\r\n\r\n")[0];
    igual([7, 'ana'], json_de($s->responder($peticion)));
    $peticion = Cero\cabeza("GET /h HTTP/1.1\r\nHost: x\r\nX-Cuenta: siete\r\n\r\n")[0];
    igual(400, $s->responder($peticion)->estado, 'una cabecera que no convierte');
}

function prueba_la_peticion_llega_sin_declararla_como_dependencia(): void
{
    $s = callado()->get('/p/{id}', fn(Peticion $p, int $id) => [$p->verbo, $id]);
    igual(['GET', 5], json_de(pedir($s, 'GET', '/p/5')));
}

function prueba_rut_021_la_redireccion_codifica_lo_que_no_es_ascii_visible(): void
{
    igual('/%E2%98%83', cabecera(redirigir('/☃'), 'Location'));
    igual('/a%0D%0ASet-Cookie:x', cabecera(redirigir("/a\r\nSet-Cookie:x"), 'Location'));
    igual('/a?b=1&c=%2F#f', cabecera(redirigir('/a?b=1&c=%2F#f'), 'Location'), 'lo ya codificado no se toca');
    igual('/100%25', cabecera(redirigir('/100%'), 'Location'));
}

function prueba_rut_022_la_descarga_sanea_el_nombre(): void
{
    $casos = [
        'informe.pdf' => 'attachment; filename="informe.pdf"',
        '../../etc/passwd' => 'attachment; filename="passwd"',
        "..\\secreto.txt" => 'attachment; filename="secreto.txt"',
        "a\"b;c\r\nSet-Cookie: x.txt" => 'attachment; filename="a_b_c_Set-Cookie_x.txt"',
        'año.csv' => "attachment; filename=\"a_o.csv\"; filename*=UTF-8''a%C3%B1o.csv",
        "a\u{202E}fdp.exe" => 'attachment; filename="a_fdp.exe"',
        '...' => 'attachment; filename="archivo"',
        'CON.txt' => 'attachment; filename="_CON.txt"',
        'año informe.csv' => "attachment; filename=\"a_o_informe.csv\"; filename*=UTF-8''a%C3%B1o_informe.csv",
    ];
    foreach ($casos as $nombre => $esperado) {
        igual($esperado, cabecera(descarga('x', $nombre), 'Content-Disposition'), $nombre);
    }
}

function prueba_rut_027_un_manejador_fija_estado_y_cuerpo(): void
{
    $s = callado()->get('/u/{id}', fn(int $id) => throw new NoEncontrado("usuario $id"))
        ->manejar(fn(NoEncontrado $e) => json(['error' => $e->getMessage()], 404))
        ->get('/sub', fn() => throw new LogicException('x'))
        ->manejar(fn(RuntimeException $e) => texto('general', 503));
    $r = pedir($s, 'GET', '/u/7');
    igual(404, $r->estado);
    igual(['error' => 'usuario 7'], json_de($r));
    igual(500, pedir($s, 'GET', '/sub')->estado, 'sin manejador para LogicException');
}

function prueba_un_manejador_sin_el_tipo_de_su_excepcion_no_se_registra(): void
{
    foreach ([fn() => 'x', fn($e) => 'x', fn(string $e) => 'x', fn(int|Throwable $e) => 'x'] as $i => $manejador) {
        lanza(InvalidArgumentException::class, fn() => callado()->manejar($manejador), "manejador $i");
    }
}

function prueba_un_manejador_que_falla_corre_una_sola_vez_y_da_500(): void
{
    $veces = 0;
    $s = callado()->get('/x', fn() => intdiv(1, 0))
        ->manejar(function (Throwable $e) use (&$veces) {
            $veces++;
            throw new RuntimeException('el manejador también falla');
        });
    $r = pedir($s, 'GET', '/x');
    igual(500, $r->estado);
    igual(1, $veces);
    cierto(!str_contains($r->cuerpo, 'también'), 'no filtra el mensaje');
}

function prueba_rut_028_el_middleware_envuelve_en_el_orden_declarado(): void
{
    $orden = [];
    $capa = function (string $nombre) use (&$orden) {
        return function (Peticion $p, callable $siguiente) use ($nombre, &$orden) {
            $orden[] = "entra $nombre";
            $r = $siguiente($p);
            $orden[] = "sale $nombre";
            return $r->con("X-$nombre", '1');
        };
    };
    $s = callado()->usar($capa('A'))->usar($capa('B'))->get('/', function () use (&$orden) {
        $orden[] = 'accion';
        return 'ok';
    });
    $r = pedir($s, 'GET', '/');
    igual(['entra A', 'entra B', 'accion', 'sale B', 'sale A'], $orden);
    igual('1', cabecera($r, 'X-A'));
    igual('1', cabecera($r, 'X-B'));
}

function prueba_rut_028_el_middleware_puede_cortar_y_un_rechazo_suyo_conserva_el_estado(): void
{
    $s = callado()->usar(fn(Peticion $p, callable $siguiente) => $p->cabecera('authorization') === null ? throw new Rechazo(401, 'falta la credencial') : $siguiente($p))
        ->get('/', fn() => 'adentro');
    $r = pedir($s, 'GET', '/');
    igual(401, $r->estado);
    igual('falta la credencial', $r->cuerpo);
}

function prueba_rut_029_un_404_pasa_por_el_middleware(): void
{
    $s = callado()->usar(fn(Peticion $p, callable $siguiente) => $siguiente($p)->con('X-Capa', 'si'))->get('/', fn() => 'ok');
    $r = pedir($s, 'GET', '/nada');
    igual(404, $r->estado);
    igual('si', cabecera($r, 'X-Capa'));
}

function prueba_rut_030_el_manejador_por_defecto_lleva_las_cabeceras_del_middleware(): void
{
    $s = callado()->usar(fn(Peticion $p, callable $siguiente) => $siguiente($p)->con('X-Capa', 'si'))
        ->get('/', fn() => 'ok')
        ->porDefecto(fn(Peticion $p) => texto("spa para {$p->camino}"));
    $r = pedir($s, 'GET', '/cualquier/cosa');
    igual(200, $r->estado);
    igual('spa para /cualquier/cosa', $r->cuerpo);
    igual('si', cabecera($r, 'X-Capa'));
}

function prueba_rut_031_el_manejador_por_defecto_no_tapa_el_405(): void
{
    $s = callado()->get('/solo', fn() => 'ok')->porDefecto(fn() => 'por defecto');
    $r = pedir($s, 'DELETE', '/solo');
    igual(405, $r->estado);
    igual('GET, HEAD', cabecera($r, 'Allow'));
}

function prueba_rut_035_un_ciclo_se_reporta_con_su_cadena(): void
{
    $d = (new Dependencias())
        ->registrar('A', fn(Dependencias $d) => ['a' => $d->resolver('B')])
        ->registrar('B', fn(Dependencias $d) => ['b' => $d->resolver('C')])
        ->registrar('C', fn(Dependencias $d) => ['c' => $d->resolver('A')]);
    try {
        $d->resolver('A');
        throw new Fallo('no detectó el ciclo');
    } catch (Ciclo $ciclo) {
        igual(['A', 'B', 'C', 'A'], $ciclo->cadena);
    }
    $sano = (new Dependencias())->registrar(ArrayObject::class, fn() => new ArrayObject());
    cierto($sano->resolver(ArrayObject::class) === $sano->resolver(Countable::class), 'una sola instancia, también por su contrato');
    lanza(LogicException::class, fn() => $sano->resolver('NoRegistrado'), 'lo no registrado falla');
}
