<?php

use Cero\Respuesta;
use Cero\Servidor;

use function Cero\acepta_gzip;

function con_textos(): Servidor
{
    $largo = str_repeat('{"campo":"valor"},', 200);
    return callado()
        ->get('/texto', fn() => $largo)
        ->get('/json', fn() => Respuesta::json(array_fill(0, 200, 'valor')))
        ->get('/corto', fn() => 'corto')
        ->get('/png', fn() => new Respuesta(200, [['Content-Type', 'image/png']], $largo))
        ->get('/ya', fn() => new Respuesta(200, [['Content-Type', 'text/plain'], ['Content-Encoding', 'br']], $largo))
        ->get('/vary', fn() => Respuesta::texto($largo, 200, [['Vary', 'Origin']]))
        ->get('/creado', fn() => Respuesta::texto($largo, 201))
        ->get('/azar', fn() => Respuesta::texto(random_bytes(4000)));
}

function gz(string $camino, ?string $acepta = 'gzip', ?Servidor $servidor = null): Respuesta
{
    return pedir($servidor ?? con_textos(), 'GET', $camino, $acepta === null ? [] : [['Accept-Encoding', $acepta]]);
}

function prueba_compresion_comprime_el_texto_que_el_cliente_acepta(): void
{
    $r = gz('/texto');
    igual('gzip', cabecera($r, 'Content-Encoding'));
    igual('Accept-Encoding', cabecera($r, 'Vary'));
    igual(str_repeat('{"campo":"valor"},', 200), gzdecode($r->cuerpo));
    cierto(strlen($r->cuerpo) < 200, 'más corto');
    igual('gzip', cabecera(gz('/json', 'deflate, gzip;q=0.5'), 'Content-Encoding'), 'con q-values');
    igual('gzip', cabecera(gz('/json', '*'), 'Content-Encoding'), 'el comodín');
    igual('gzip', cabecera(gz('/json', 'GZIP'), 'Content-Encoding'), 'sin distinguir mayúsculas');
}

function prueba_compresion_respeta_lo_que_el_cliente_rechaza(): void
{
    foreach ([null, '', 'identity', 'br, deflate', 'gzip;q=0', 'gzip; q=0.000', '*;q=0', 'gzip;q=0, *', 'x-gzip;q=0'] as $acepta) {
        $r = gz('/texto', $acepta);
        igual(null, cabecera($r, 'Content-Encoding'), var_export($acepta, true));
        igual('Accept-Encoding', cabecera($r, 'Vary'), 'la respuesta varía igual: ' . var_export($acepta, true));
    }
    cierto(acepta_gzip('gzip;q=0.001'), 'un peso pequeño también acepta');
    cierto(!acepta_gzip('gzip;q=0, *;q=1'), 'gzip nombrado manda sobre el comodín');
}

function prueba_compresion_lo_que_no_se_comprime(): void
{
    igual(null, cabecera(gz('/corto'), 'Content-Encoding'), 'por debajo del mínimo');
    igual(null, cabecera(gz('/corto'), 'Vary'), 'ni varía');
    igual(null, cabecera(gz('/png'), 'Content-Encoding'), 'un tipo ya comprimido');
    igual('br', cabecera(gz('/ya'), 'Content-Encoding'), 'una respuesta que ya trae codificación');
    igual(null, cabecera(gz('/creado'), 'Content-Encoding'), 'solo 200');
    igual(null, cabecera(gz('/azar'), 'Content-Encoding'), 'si no gana nada, va tal cual');
    igual(null, cabecera(gz('/texto', 'gzip', con_textos()->comprimir(0)), 'Content-Encoding'), 'se apaga con comprimir(0)');
    igual(null, cabecera(gz('/json', 'gzip', con_textos()->comprimir(100000)), 'Content-Encoding'), 'el mínimo se ajusta');
}

function prueba_compresion_vary_se_suma_al_que_habia(): void
{
    igual('Origin, Accept-Encoding', cabecera(gz('/vary'), 'Vary'));
}

function prueba_compresion_nunca_con_rangos_y_con_etag_debil(): void
{
    $servidor = callado()->estaticos('/', carpeta_de_estaticos());
    file_put_contents(carpeta_de_estaticos() . '/largo.css', str_repeat('a{color:red}', 500));
    $r = pedir($servidor, 'GET', '/largo.css', [['Accept-Encoding', 'gzip'], ['Range', 'bytes=0-99']]);
    igual(206, $r->estado);
    igual(null, cabecera($r, 'Content-Encoding'));
    igual(100, strlen($r->cuerpo));
    $r = pedir($servidor, 'GET', '/largo.css', [['Accept-Encoding', 'gzip']]);
    igual('gzip', cabecera($r, 'Content-Encoding'));
    $fuerte = cabecera(pedir($servidor, 'GET', '/largo.css'), 'ETag');
    igual("W/$fuerte", cabecera($r, 'ETag'), 'la versión comprimida no comparte el validador fuerte');
    igual(304, pedir($servidor, 'GET', '/largo.css', [['Accept-Encoding', 'gzip'], ['If-None-Match', cabecera($r, 'ETag')]])->estado);
    igual(200, pedir($servidor, 'GET', '/largo.css', [['Range', 'bytes=0-1'], ['If-Range', cabecera($r, 'ETag')]])->estado, 'un validador débil no vale para If-Range');
    igual(null, cabecera(pedir($servidor, 'GET', '/grande.bin', [['Accept-Encoding', 'gzip']]), 'Content-Encoding'), 'un archivo que sale por trozos no se comprime');
}

function prueba_compresion_por_http1_y_http2(): void
{
    $salida = hablarle(con_textos(), "GET /texto HTTP/1.1\r\nHost: x\r\nAccept-Encoding: gzip\r\n\r\n");
    [$cabeza, $cuerpo] = explode("\r\n\r\n", $salida, 2);
    cierto(str_contains($cabeza, "Content-Encoding: gzip\r\n"), 'HTTP/1.1');
    cierto(str_contains("$cabeza\r\n", "\r\nContent-Length: " . strlen($cuerpo) . "\r\n"), 'la longitud es la comprimida');
    $par = new Par(con_textos());
    $par->mandar(cab(1, bloque('/texto', 'GET', [['accept-encoding', 'gzip, deflate']])));
    $r = $par->respuesta(1);
    igual('gzip', $r['campos']['content-encoding']);
    igual(str_repeat('{"campo":"valor"},', 200), gzdecode($r['cuerpo']));
}
