<?php

use Cero\Conexion;
use Cero\Peticion;
use Cero\Respuesta;
use Cero\Servidor;

function eco(): Servidor
{
    $eco = fn(Peticion $p) => new Respuesta(200, [], $p->cuerpo);
    return Servidor::vacio()->get('/', fn() => 'ok')->get('/eco', $eco)->post('/eco', $eco);
}

function vaciar(Conexion $c, float $ahora): string
{
    $salida = '';
    while ($c->pendiente()) {
        $resto = substr($c->salida, $c->enviado);
        $salida .= $resto;
        $c->escrito(strlen($resto), $ahora);
    }
    return $salida;
}

function conversar(string|array $trozos, ?Servidor $servidor = null): array
{
    $c = new Conexion($servidor ?? eco(), 0.0);
    $salida = '';
    foreach ((array) $trozos as $trozo) {
        $c->recibir($trozo, 0.0);
        $salida .= vaciar($c, 0.0);
    }
    return [$salida, $c];
}

function estado(string|array $trozos, ?Servidor $servidor = null): int
{
    [$salida] = conversar($trozos, $servidor);
    return preg_match('/^HTTP\/1\.1 (\d{3}) /', $salida, $m) ? (int) $m[1] : 0;
}

function estados(string $salida): array
{
    preg_match_all('/HTTP\/1\.1 (\d{3}) /', $salida, $m);
    return array_map('intval', $m[1]);
}

function prueba_http_001_origin_form(): void
{
    igual(200, estado("GET /eco?a=1 HTTP/1.1\r\nHost: x\r\n\r\n"));
}

function prueba_http_002_absolute_form(): void
{
    igual(200, estado("GET http://x/eco HTTP/1.1\r\nHost: x\r\n\r\n"));
    igual(200, estado("GET http://x HTTP/1.1\r\nHost: x\r\n\r\n"), 'sin camino es /');
}

function prueba_http_003_asterisk_form_para_options(): void
{
    [$salida] = conversar("OPTIONS * HTTP/1.1\r\nHost: x\r\n\r\n");
    igual([200], estados($salida));
    cierto(str_contains($salida, "Allow: GET, HEAD, POST"), 'enumera los métodos');
    igual(400, estado("GET * HTTP/1.1\r\nHost: x\r\n\r\n"), 'solo para OPTIONS');
}

function prueba_http_004_sin_version(): void
{
    igual(400, estado("GET /eco\r\nHost: x\r\n\r\n"));
}

function prueba_http_005_version_que_no_existe(): void
{
    igual(505, estado("GET /eco HTTP/9.9\r\nHost: x\r\n\r\n"));
    igual(400, estado("GET /eco HTTP/1\r\nHost: x\r\n\r\n"), 'una versión mal escrita es 400');
}

function prueba_http_006_metodo_desconocido(): void
{
    igual(501, estado("INVENTADO /eco HTTP/1.1\r\nHost: x\r\n\r\n"));
}

function prueba_http_007_metodo_sensible_a_mayusculas(): void
{
    igual(501, estado("get /eco HTTP/1.1\r\nHost: x\r\n\r\n"));
}

function prueba_http_008_espacio_antes_de_los_dos_puntos(): void
{
    igual(400, estado("GET /eco HTTP/1.1\r\nHost : x\r\n\r\n"));
}

function prueba_http_009_cabecera_plegada(): void
{
    igual(400, estado("GET /eco HTTP/1.1\r\nHost: x\r\nX-A: uno\r\n dos\r\n\r\n"));
    igual(400, estado("GET /eco HTTP/1.1\r\nHost: x\r\nX-A: uno\r\n\tdos\r\n\r\n"), 'con tabulador');
}

function prueba_http_010_nombre_fuera_del_token(): void
{
    igual(400, estado("GET /eco HTTP/1.1\r\nHost: x\r\nX@raro: v\r\n\r\n"));
}

function prueba_http_011_byte_nulo_y_control_en_el_valor(): void
{
    igual(400, estado("GET /eco HTTP/1.1\r\nHost: x\r\nX-A: a\0b\r\n\r\n"));
    igual(400, estado("GET /eco HTTP/1.1\r\nHost: x\r\nX-A: a\nb\r\n\r\n"), 'un LF suelto');
}

function prueba_http_012_espacio_alrededor_del_valor(): void
{
    $visto = null;
    $servidor = Servidor::vacio()->get('/', function (Peticion $p) use (&$visto) {
        $visto = $p->cabecera('host');
        return 'ok';
    });
    igual(200, estado("GET / HTTP/1.1\r\nHost: \t  x  \t\r\n\r\n", $servidor));
    igual('x', $visto);
}

function prueba_http_013_http11_sin_host(): void
{
    igual(400, estado("GET /eco HTTP/1.1\r\n\r\n"));
}

function prueba_http_014_host_duplicado(): void
{
    igual(400, estado("GET /eco HTTP/1.1\r\nHost: a\r\nHost: b\r\n\r\n"));
}

function prueba_http_015_http10_sin_host(): void
{
    igual(200, estado("GET /eco HTTP/1.0\r\n\r\n"));
}

function prueba_http_016_content_length_y_transfer_encoding(): void
{
    igual(400, estado("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 1\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n"));
}

function prueba_http_017_content_length_duplicado(): void
{
    igual(400, estado("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 1\r\nContent-Length: 2\r\n\r\na"));
    igual(400, estado("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 1, 2\r\n\r\na"), 'en una lista');
    igual(200, estado("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 1\r\nContent-Length: 1\r\n\r\na"), 'iguales valen');
}

function prueba_http_018_content_length_negativo(): void
{
    igual(400, estado("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: -1\r\n\r\n"));
}

function prueba_http_019_content_length_que_no_es_numero(): void
{
    igual(400, estado("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: ocho\r\n\r\n"));
    igual(400, estado("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 1e3\r\n\r\n"));
}

function prueba_http_020_chunked_al_final(): void
{
    igual(400, estado("POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked, gzip\r\n\r\n0\r\n\r\n"));
    igual(400, estado("POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked, chunked\r\n\r\n0\r\n\r\n"), 'dos veces');
    igual(501, estado("POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: gzip, chunked\r\n\r\n0\r\n\r\n"), 'otra codificación no se implementa');
}

function prueba_http_021_tamano_de_trozo_no_hexadecimal(): void
{
    igual(400, estado("POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\nzz\r\n"));
    igual(400, estado("POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabcX\r\n0\r\n\r\n"), 'trozo sin CRLF');
}

function prueba_http_022_chunked_bien_formado(): void
{
    $peticion = "POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n5;x=y\r\nhola \r\n4\r\nqué\r\n0\r\nX-Fin: 1\r\n\r\n";
    [$salida] = conversar($peticion);
    igual([200], estados($salida));
    cierto(str_ends_with($salida, "\r\n\r\nhola qué"), 'el cuerpo llega entero');
    [$byte] = conversar(str_split($peticion));
    igual([200], estados($byte), 'de octeto en octeto');
    cierto(str_ends_with($byte, "\r\n\r\nhola qué"), 'de octeto en octeto, el mismo cuerpo');
}

function prueba_http_023_linea_desmedida(): void
{
    igual(431, estado('GET /' . str_repeat('a', 9000) . " HTTP/1.1\r\nHost: x\r\n\r\n"));
    igual(431, estado('GET /' . str_repeat('a', 9000)), 'sin esperar al final de la línea');
    igual(431, estado("GET / HTTP/1.1\r\nHost: x\r\nX-A: " . str_repeat('a', 9000) . "\r\n\r\n"), 'una cabecera desmedida');
    igual(431, estado("GET / HTTP/1.1\r\nHost: x\r\n" . str_repeat("X-A: 1\r\n", 101) . "\r\n"), 'demasiadas cabeceras');
}

function prueba_http_024_inactividad_cierra_la_conexion(): void
{
    $servidor = eco()->plazos(inactividad: 2);
    $c = new Conexion($servidor, 0.0);
    $c->recibir("GET / HTTP/1.1\r\nHost: x\r\n\r\n", 0.0);
    vaciar($c, 0.0);
    cierto(!$c->vencida(1.9), 'antes del plazo sigue abierta');
    $c->recibir("GET / HTTP/1.1\r\nHost: x\r\n\r\n", 1.9);
    igual([200], estados(vaciar($c, 1.9)), 'la segunda petición se atiende');
    cierto(!$c->vencida(3.8), 'el plazo vuelve a empezar');
    cierto($c->vencida(3.9), 'pasado el plazo se cierra');
}

function prueba_http_025_plazos_y_topes_a_cero_o_negativos_no_arrancan(): void
{
    $puerto = puerto_libre();
    foreach ([[0, null], [-1, null], [null, 0], [null, -1]] as [$espera, $inactividad]) {
        lanza(InvalidArgumentException::class, fn() => eco()->plazos($espera, $inactividad)->escuchar($puerto));
    }
    lanza(InvalidArgumentException::class, fn() => eco()->topes(cuerpo: 0)->escuchar($puerto), 'tope del cuerpo');
    lanza(InvalidArgumentException::class, fn() => eco()->plazos(cabecera: -1)->escuchar($puerto), 'plazo de cabecera');
    cierto(@stream_socket_client("tcp://127.0.0.1:$puerto", $e, $m, 0.2) === false, 'nadie llegó a escuchar');
}

function prueba_http_026_cuerpo_de_mas_recibe_413_sin_esperarlo(): void
{
    $once = 11 * 1024 * 1024;
    [$salida, $c] = conversar("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: $once\r\n\r\n");
    igual([413], estados($salida));
    cierto($c->cerrando, 'la conexión se cierra');
    $chico = eco()->topes(cuerpo: 8);
    igual(413, estado("POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n5\r\nabcde\r\n5\r\nfghij\r\n0\r\n\r\n", $chico), 'por trozos');
    igual(200, estado("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 8\r\n\r\nabcdefgh", $chico), 'justo en el tope');
}

function prueba_peticiones_canalizadas_se_responden_en_orden(): void
{
    $dos = "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 3\r\n\r\nuno" . "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 3\r\n\r\ndos";
    [$salida] = conversar($dos);
    igual([200, 200], estados($salida));
    cierto(strpos($salida, 'uno') < strpos($salida, 'dos'), 'en el orden en que llegaron');
}

function prueba_expect_100_continue(): void
{
    [$salida] = conversar(["POST /eco HTTP/1.1\r\nHost: x\r\nExpect: 100-continue\r\nContent-Length: 2\r\n\r\n", 'ok']);
    igual([100, 200], estados($salida));
    igual(417, estado("POST /eco HTTP/1.1\r\nHost: x\r\nExpect: otra-cosa\r\nContent-Length: 2\r\n\r\nok"));
}

function prueba_head_lleva_la_longitud_y_no_el_cuerpo(): void
{
    [$salida] = conversar("HEAD / HTTP/1.1\r\nHost: x\r\n\r\n");
    cierto(str_contains($salida, "Content-Length: 2\r\n"), 'la longitud de GET');
    cierto(str_ends_with($salida, "\r\n\r\n"), 'sin cuerpo');
}

function prueba_http10_cierra_salvo_keep_alive(): void
{
    [$salida, $c] = conversar("GET / HTTP/1.0\r\n\r\n");
    cierto(str_contains($salida, "Connection: close\r\n") && $c->cerrando, 'sin keep-alive cierra');
    [$salida, $c] = conversar("GET / HTTP/1.0\r\nConnection: keep-alive\r\n\r\n");
    cierto(str_contains($salida, "Connection: keep-alive\r\n") && !$c->cerrando, 'con keep-alive sigue');
    [, $c] = conversar("GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
    cierto($c->cerrando, 'HTTP/1.1 con close cierra');
}

function prueba_cabecera_a_medias_vence_con_408(): void
{
    $c = new Conexion(eco()->plazos(cabecera: 1), 0.0);
    $c->recibir("GET / HTTP/1.1\r\nHo", 0.0);
    cierto(!$c->vencida(0.9), 'antes del plazo espera');
    cierto(!$c->vencida(1.0), 'al vencer no cierra en seco');
    igual([408], estados(vaciar($c, 1.0)));
}

function prueba_conexion_sin_hablar_se_cierra_sin_responder(): void
{
    $c = new Conexion(eco()->plazos(cabecera: 1), 0.0);
    cierto($c->vencida(1.0), 'se cierra');
    igual('', $c->salida);
}

function prueba_cliente_que_corta_a_mitad_recibe_400(): void
{
    $c = new Conexion(eco(), 0.0);
    $c->recibir("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 10\r\n\r\nabc", 0.0);
    $c->fin(0.0);
    igual([400], estados(vaciar($c, 0.0)));
    cierto($c->terminada(), 'y se cierra');
}

function prueba_media_peticion_y_fin_tras_una_completa(): void
{
    $c = new Conexion(eco(), 0.0);
    $c->recibir("GET / HTTP/1.1\r\nHost: x\r\n\r\n", 0.0);
    $c->fin(0.0);
    igual([200], estados(vaciar($c, 0.0)), 'la respuesta sale aunque el cliente ya cerró su mitad');
    cierto($c->terminada(), 'y después se cierra');
}
