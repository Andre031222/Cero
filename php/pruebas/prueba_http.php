<?php

use Cero\Conexion;
use Cero\Peticion;
use const Cero\CANCELADO;
use function Cero\{puerto_del_entorno, servidor};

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
    $servidor = servidor()->get('/', function (Peticion $p) use (&$visto) {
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

function prueba_http_028_close_entre_otras_fichas_cierra_la_conexion(): void
{
    foreach (["Connection: keep-alive, Close\r\n", "Connection: keep-alive\r\nConnection: close\r\n"] as $cabeceras) {
        $c = new Conexion(eco(), 0.0);
        $c->recibir("GET / HTTP/1.1\r\nHost: x\r\n$cabeceras\r\nGET / HTTP/1.1\r\nHost: x\r\n\r\n", 0.0);
        igual([200], estados(vaciar($c)), "$cabeceras: se responde la primera y no la que sigue");
        cierto($c->cerrando, "$cabeceras: y la conexión se cierra");
    }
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

function prueba_http_031_escuchar_sin_puerto_lo_toma_de_puerto_o_usa_8080(): void
{
    $antes = getenv('PUERTO');
    try {
        putenv('PUERTO');
        igual(8080, puerto_del_entorno(), 'sin PUERTO');
        putenv('PUERTO=31234');
        igual(31234, puerto_del_entorno(), 'con PUERTO');
        foreach (['', 'abc', '0', '-1', '+8080', ' 8080', '8080 ', "8080\n", '8080.0', '0x50', '65536', '99999999999999999999', '٨٠٨٠'] as $malo) {
            putenv("PUERTO=$malo");
            try {
                puerto_del_entorno();
            } catch (InvalidArgumentException $fallo) {
                cierto(str_contains($fallo->getMessage(), 'PUERTO'), 'el mensaje nombra PUERTO');
            }
            lanza(InvalidArgumentException::class, fn() => eco()->escuchar(), "PUERTO=$malo");
        }
    } finally {
        putenv($antes === false ? 'PUERTO' : "PUERTO=$antes");
    }
}

function prueba_http_los_limites_solo_se_cambian_con_plazos_y_topes(): void
{
    $servidor = servidor()->plazos(espera: 3)->topes(cuerpo: 5, respuestas: 7);
    igual([3.0, 5, 7], [$servidor->espera, $servidor->limiteCuerpo, $servidor->respuestasEnVuelo]);
    lanza(Error::class, function () use ($servidor) {
        $servidor->limiteCuerpo = 1;
    }, 'no se asignan desde fuera');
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

function prueba_http_029_http10_con_transfer_encoding_cierra_aunque_pida_keep_alive(): void
{
    [$salida, $c] = conversar("POST /eco HTTP/1.0\r\nConnection: keep-alive\r\nTransfer-Encoding: chunked\r\n\r\n2\r\nok\r\n0\r\n\r\nGET / HTTP/1.0\r\n\r\n");
    igual([200], estados($salida), 'la segunda petición no se atiende');
    cierto(str_contains($salida, "Connection: close\r\n") && $c->cerrando, 'cierra al responder');
}

function prueba_http10_cierra_salvo_keep_alive(): void
{
    [$salida, $c] = conversar("GET / HTTP/1.0\r\n\r\n");
    cierto(str_contains($salida, "Connection: close\r\n") && $c->cerrando, 'sin keep-alive cierra');
    [$salida, $c] = conversar("GET / HTTP/1.0\r\nConnection: keep-alive\r\n\r\n");
    cierto(str_contains($salida, "Connection: keep-alive\r\n") && !$c->cerrando, 'con keep-alive sigue');
    [, $c] = conversar("GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
    cierto($c->cerrando, 'HTTP/1.1 con close cierra');
    [$salida, $c] = conversar("GET / HTTP/1.0\r\nConnection: keep-alive, close\r\n\r\n");
    cierto(str_contains($salida, "Connection: close\r\n") && $c->cerrando, 'HTTP/1.0 con keep-alive y close cierra');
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
    cierto(!$c->pendiente(), 'sin respuesta');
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

function prueba_http_026_content_length_desmedido_es_413_y_los_ceros_delante_valen(): void
{
    igual(413, estado("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 99999999999999999999\r\n\r\n"), 'veinte dígitos');
    igual(413, estado("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 1000000000000000\r\n\r\n"), 'dieciséis dígitos');
    [$salida] = conversar("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 0000000000000005\r\n\r\nhola!");
    igual([200], estados($salida), 'ceros delante');
    cierto(str_ends_with($salida, 'hola!'), 'con su cuerpo');
}

function prueba_http_026_trozo_desmedido_es_413_y_los_ceros_delante_valen(): void
{
    igual(413, estado("POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\nFFFFFFFFFFFF\r\n"));
    [$salida] = conversar("POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n000000005\r\nhola!\r\n0\r\n\r\n");
    igual([200], estados($salida));
    cierto(str_ends_with($salida, 'hola!'), 'con su cuerpo');
}

function prueba_http_027_lo_anunciado_no_ocupa_memoria_ni_presupuesto(): void
{
    $servidor = eco()->topes(memoria: 1 << 20);
    $antes = memory_get_usage();
    $vivas = [];
    for ($i = 0; $i < 16; $i++) {
        [$salida, $vivas[]] = conversar("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 10485760\r\n\r\n0123456789", $servidor);
        igual('', $salida, 'espera el resto del cuerpo');
        [$salida, $vivas[]] = conversar("POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\na00000\r\n0123456789", $servidor);
        igual('', $salida, 'espera el resto del trozo');
    }
    $crece = memory_get_usage() - $antes;
    cierto($crece < 1024 * 1024, "32 cuerpos de 10 MiB anunciados con 10 octetos cada uno ocupan $crece octetos");
    $otra = str_repeat('a', 64 * 1024);
    [$salida] = conversar("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 65536\r\n\r\n$otra", $servidor);
    igual([200], estados($salida), 'otro cliente sigue entrando en un presupuesto de 1 MiB');
}

function prueba_http_027_trozos_de_un_octeto_ocupan_sus_datos(): void
{
    $datos = 1 << 19;
    $c = new Conexion(eco(), 0.0);
    $c->recibir("POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n", 0.0);
    $antes = memory_get_usage();
    $tanda = str_repeat("1\r\na\r\n", 4096);
    for ($i = 0; $i < $datos / 4096; $i++) {
        $c->recibir($tanda, 0.0);
    }
    $crece = memory_get_usage() - $antes;
    cierto($crece < 2 * $datos, "512 KiB en trozos de un octeto ocupan $crece octetos");
    $c->recibir("0\r\n\r\n", 0.0);
    $salida = vaciar($c, 0.0);
    igual([200], estados($salida));
    cierto(str_ends_with($salida, "\r\n\r\n" . str_repeat('a', $datos)), 'con el cuerpo entero');
}

function prueba_lf_o_cr_sueltos_en_la_cabeza_son_400_sin_esperar(): void
{
    igual(400, estado("GET / HTTP/1.1\nHost: x\n"), 'LF suelto');
    igual(400, estado("GET / HTTP/1.1\rHost: x\r"), 'CR suelto');
    igual(400, estado("GET / HTTP/1.1\r\nHost: x\r\nX-A: a\rb"), 'CR suelto en un valor');
    igual(0, estado("GET / HTTP/1.1\r"), 'un CR al final del búfer todavía puede ser CRLF');
}

function prueba_una_linea_vacia_delante_se_ignora(): void
{
    igual(200, estado("\r\nGET / HTTP/1.1\r\nHost: x\r\n\r\n"));
    igual(400, estado("\r\n\r\nGET / HTTP/1.1\r\nHost: x\r\n\r\n"), 'solo una');
    [$salida] = conversar("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 1\r\n\r\na\r\nGET / HTTP/1.1\r\nHost: x\r\n\r\n");
    igual([200, 200], estados($salida), 'el CRLF de más tras un cuerpo');
}

function prueba_http_030_una_respuesta_avanza_1_mib_por_plazo_o_lo_que_le_falte(): void
{
    $servidor = servidor()->get('/', fn() => str_repeat('a', 3 << 20))->plazos(espera: 1);
    $pedida = function () use ($servidor) {
        $c = new Conexion($servidor, 0.0);
        $c->recibir("GET / HTTP/1.1\r\nHost: x\r\n\r\n", 0.0);
        return $c;
    };
    $c = $pedida();
    $c->escrito(1 << 19, 0.9);
    cierto(!$c->vencida(0.95) && $c->vencida(1.0), '512 KiB en un plazo no bastan');
    $c = $pedida();
    foreach ([0.9, 1.8, 2.7] as $ahora) {
        $c->escrito(1 << 20, $ahora);
        cierto(!$c->vencida($ahora), 'con 1 MiB por plazo sigue');
    }
    vaciar($c, 2.8);
    cierto(!$c->vencida(4.0), 'lo que faltaba salió dentro de su plazo');
}

function prueba_http_030_un_flujo_de_http2_avanza_lo_mismo(): void
{
    $abierto = fn() => new Par(servidor()->get('/', fn() => str_repeat('a', 3 << 20))->plazos(espera: 1), ajuste(4, 0));
    $par = $abierto();
    $par->mandar(ventana(0, 8 << 20) . cab(1, bloque('/')));
    $par->esperar(0.9);
    $par->mandar(ventana(1, 1 << 19));
    igual(CANCELADO, corte($par->esperar(0.2), 1), '512 KiB en un plazo no bastan');
    $par = $abierto();
    $par->mandar(ventana(0, 8 << 20) . cab(1, bloque('/')));
    for ($i = 0; $i < 3; $i++) {
        igual(null, corte($par->esperar(0.9), 1), 'con 1 MiB por plazo sigue');
        $par->mandar(ventana(1, 1 << 20));
    }
    igual(3 << 20, strlen($par->respuesta(1)['cuerpo']), 'y llega entera');
}

function prueba_el_presupuesto_de_memoria_rechaza_con_503_y_se_recupera(): void
{
    $servidor = eco()->topes(memoria: 100);
    $a = new Conexion($servidor, 0.0);
    $a->recibir("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 70\r\n\r\n" . str_repeat('a', 60), 0.0);
    igual(200, estado("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 30\r\n\r\n" . str_repeat('b', 30), $servidor), 'lo que cabe pasa');
    igual(503, estado("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 60\r\n\r\n" . str_repeat('c', 60), $servidor), 'lo que no cabe recibe 503');
    $a->recibir(str_repeat('a', 10), 0.0);
    igual([200], estados(vaciar($a, 0.0)), 'la primera termina');
    igual(200, estado("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 60\r\n\r\n" . str_repeat('d', 60), $servidor), 'al terminar se libera');
    $b = new Conexion($servidor, 0.0);
    $b->recibir("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 90\r\n\r\n" . str_repeat('x', 80), 0.0);
    $b->soltar();
    igual(200, estado("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 90\r\n\r\n" . str_repeat('e', 90), $servidor), 'una conexión cerrada devuelve su parte');
    igual(0, $servidor->enVuelo, 'no queda nada en vuelo');
}

function prueba_el_presupuesto_por_defecto_es_la_mitad_de_memory_limit(): void
{
    $antes = ini_get('memory_limit');
    try {
        ini_set('memory_limit', '256M');
        igual(128 * 1024 * 1024, servidor()->presupuesto());
        igual(1000, servidor()->topes(memoria: 1000)->presupuesto(), 'se puede fijar');
    } finally {
        ini_set('memory_limit', $antes);
    }
}
