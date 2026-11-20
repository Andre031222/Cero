<?php

use Cero\Http;
use Cero\Peticion;
use Cero\Rechazo;
use Cero\Respuesta;
use Cero\Servidor;

function pedir(Servidor $servidor, string $verbo, string $camino, string $cuerpo = ''): Respuesta
{
    [$peticion] = Http::cabeza("$verbo $camino HTTP/1.1\r\nHost: x\r\n\r\n");
    $peticion->cuerpo = $cuerpo;
    return $servidor->responder($peticion);
}

function cabecera(Respuesta $respuesta, string $nombre): ?string
{
    foreach ($respuesta->cabeceras as [$n, $v]) {
        if (strcasecmp($n, $nombre) === 0) {
            return $v;
        }
    }
    return null;
}

function callado(): Servidor
{
    return Servidor::vacio()->registro(fn() => null);
}

function prueba_rut_012_ruta_inexistente_404(): void
{
    igual(404, pedir(Servidor::vacio()->get('/', fn() => 'ok'), 'GET', '/nada')->estado);
}

function prueba_rut_013_verbo_no_admitido_405_con_allow(): void
{
    $servidor = Servidor::vacio()->get('/u/{id}', fn() => 'uno')->delete('/u/{id}', fn() => null);
    $respuesta = pedir($servidor, 'POST', '/u/7');
    igual(405, $respuesta->estado);
    igual('DELETE, GET, HEAD', cabecera($respuesta, 'Allow'));
}

function prueba_rut_011_head_atiende_la_ruta_get(): void
{
    igual(200, pedir(Servidor::vacio()->get('/', fn() => 'ok'), 'HEAD', '/')->estado);
}

function prueba_rut_002_la_accion_recibe_las_variables(): void
{
    $servidor = Servidor::vacio()->get('/saludo/{nombre}', fn(Peticion $p) => ['saludo' => 'hola, ' . $p->variable('nombre')]);
    igual('{"saludo":"hola, ana"}', pedir($servidor, 'GET', '/saludo/ana')->cuerpo);
}

function prueba_rut_019_cadena_es_texto_y_objeto_es_json(): void
{
    $servidor = Servidor::vacio()
        ->get('/t', fn() => 'hola')
        ->get('/j', fn() => ['a' => [1, 2.0], 'ñ' => 'é/'])
        ->get('/o', fn() => new stdClass());
    $texto = pedir($servidor, 'GET', '/t');
    igual('hola', $texto->cuerpo);
    igual('text/plain; charset=utf-8', cabecera($texto, 'Content-Type'));
    $json = pedir($servidor, 'GET', '/j');
    igual('{"a":[1,2.0],"ñ":"é/"}', $json->cuerpo);
    igual('application/json', cabecera($json, 'Content-Type'));
    igual('{}', pedir($servidor, 'GET', '/o')->cuerpo, 'un objeto vacío sigue siendo objeto');
}

function prueba_rut_020_nada_es_204(): void
{
    $respuesta = pedir(Servidor::vacio()->get('/', fn() => null), 'GET', '/');
    igual(204, $respuesta->estado);
    cierto(!str_contains($respuesta->serializar(), 'Content-Length'), '204 sin Content-Length');
}

function prueba_rut_021_redireccion_302_con_location(): void
{
    $respuesta = pedir(Servidor::vacio()->get('/', fn() => Respuesta::redirigir('/otra')), 'GET', '/');
    igual(302, $respuesta->estado);
    igual('/otra', cabecera($respuesta, 'Location'));
}

function prueba_rut_023_cuerpo_binario_intacto(): void
{
    $octetos = implode('', array_map('chr', range(0, 255)));
    $servidor = Servidor::vacio()->post('/eco', fn(Peticion $p) => new Respuesta(200, [], $p->cuerpo));
    igual($octetos, pedir($servidor, 'POST', '/eco', $octetos)->cuerpo);
    [$salida] = conversar("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 256\r\n\r\n$octetos", $servidor);
    cierto(str_ends_with($salida, "\r\n\r\n$octetos"), 'también por el socket');
}

function prueba_rut_024_excepcion_500_sin_filtrar_el_mensaje(): void
{
    $servidor = callado()->get('/x', fn() => throw new RuntimeException('SECRETO-7f3'));
    $respuesta = pedir($servidor, 'GET', '/x');
    igual(500, $respuesta->estado);
    cierto(!str_contains($respuesta->cuerpo, 'SECRETO'), 'el mensaje interno no sale');
}

function prueba_rut_025_el_500_nombra_la_ruta(): void
{
    $servidor = callado()->get('/x/{id}', fn() => throw new LogicException('no'));
    igual('error interno en GET /x/7', pedir($servidor, 'GET', '/x/7')->cuerpo);
}

function prueba_rut_026_fallo_con_estado_conserva_estado_y_mensaje(): void
{
    $servidor = Servidor::vacio()->get('/x', fn() => throw new Rechazo(409, 'ya existe'));
    $respuesta = pedir($servidor, 'GET', '/x');
    igual(409, $respuesta->estado);
    igual('ya existe', $respuesta->cuerpo);
}

function prueba_json_mal_formado_es_400(): void
{
    $servidor = Servidor::vacio()->post('/eco', fn(Peticion $p) => Respuesta::json($p->json()));
    igual(400, pedir($servidor, 'POST', '/eco', '{"a":')->estado);
    igual('{"a":{},"b":[]}', pedir($servidor, 'POST', '/eco', '{"a":{},"b":[]}')->cuerpo, 'el eco respeta objetos y listas vacíos');
}

function prueba_json_imposible_de_serializar_es_500(): void
{
    $servidor = callado()->get('/x', fn() => ['a' => "\xff"]);
    igual(500, pedir($servidor, 'GET', '/x')->estado);
}

function prueba_cabecera_de_respuesta_con_salto_de_linea_es_500(): void
{
    $servidor = callado()->get('/x', fn() => new Respuesta(200, [['X-A', "a\r\nSet-Cookie: b"]]));
    [$salida, $c] = conversar("GET /x HTTP/1.1\r\nHost: x\r\n\r\n", $servidor);
    igual([500], estados($salida));
    cierto(!str_contains($salida, 'Set-Cookie'), 'la cabecera no se inyecta');
    cierto($c->cerrando, 'y la conexión se cierra');
}

function prueba_rut_025_el_500_del_serializador_tambien_nombra_la_ruta(): void
{
    $servidor = callado()->get('/x', fn() => new Respuesta(200, [['X-A', "a\x01b"]]));
    [$salida] = conversar("GET /x HTTP/1.1\r\nHost: x\r\n\r\n", $servidor);
    igual([500], estados($salida), 'un control en el valor');
    cierto(str_ends_with($salida, 'error interno en GET /x'), $salida);
    foreach ([999, 600, 101, 99] as $malo) {
        [$salida] = conversar("GET /y HTTP/1.1\r\nHost: x\r\n\r\n", callado()->get('/y', fn() => new Respuesta($malo)));
        igual([500], estados($salida), "el estado final $malo");
    }
    [$salida] = conversar("GET /y HTTP/1.1\r\nHost: x\r\n\r\n", callado()->get('/y', fn() => new Respuesta(599)));
    igual([599], estados($salida), 'el 599 pasa');
    [$salida] = conversar("GET /x HTTP/1.1\r\nHost: x\r\n\r\n", callado()->get('/x', fn() => new Respuesta(200, [['X-A', "a\tb"]])));
    igual([200], estados($salida), 'el tabulador vale');
}
