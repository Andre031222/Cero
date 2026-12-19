<?php

use Cero\Conexion;
use Cero\Respuesta;
use Cero\Servidor;
use Cero\Tramo;
use const Cero\{DATA, TROZO};

function con_estaticos(bool $spa = false): Servidor
{
    return callado()->get('/api/hola', fn() => 'hola')->estaticos('/s', carpeta_de_estaticos(), spa: $spa);
}

function prueba_estaticos_sirve_el_archivo_con_su_tipo_y_su_validador(): void
{
    $r = pedir(con_estaticos(), 'GET', '/s/estilo.css');
    igual(200, $r->estado);
    igual('body{}', $r->cuerpo);
    igual('text/css; charset=utf-8', cabecera($r, 'Content-Type'));
    igual('bytes', cabecera($r, 'Accept-Ranges'));
    cierto(preg_match('/^"[0-9a-f]+-[0-9a-f]+"$/', cabecera($r, 'ETag')) === 1, 'ETag fuerte de tamaño y fecha');
    igual(gmdate('D, d M Y H:i:s', filemtime(carpeta_de_estaticos() . '/estilo.css')) . ' GMT', cabecera($r, 'Last-Modified'));
    igual('application/octet-stream', cabecera(pedir(con_estaticos(), 'GET', '/s/grande.bin', [['Range', 'bytes=0-0']]), 'Content-Type'), 'sin extensión conocida');
}

function prueba_estaticos_la_carpeta_sirve_su_indice(): void
{
    igual('<h1>inicio</h1>', pedir(con_estaticos(), 'GET', '/s')->cuerpo);
    igual('<h1>inicio</h1>', pedir(con_estaticos(), 'GET', '/s/')->cuerpo);
    igual('<h1>sub</h1>', pedir(con_estaticos(), 'GET', '/s/sub/')->cuerpo);
    igual(404, pedir(con_estaticos(), 'GET', '/s/no-existe.css')->estado);
    igual('hola', pedir(con_estaticos(), 'GET', '/api/hola')->cuerpo, 'las rutas de la aplicación siguen');
}

function prueba_estaticos_no_se_sale_de_la_carpeta(): void
{
    $ataques = [
        '/s/../sitio-secreto.txt', '/s/..%2fsitio-secreto.txt', '/s/%2e%2e/sitio-secreto.txt', '/s/%2e%2e%2fsitio-secreto.txt',
        '/s/%2E%2E%2F%2E%2E%2Fetc%2Fpasswd', '/s/..%5csitio-secreto.txt', '/s/sub/..%2f..%2fsitio-secreto.txt',
        '/s/enlace/secreto.txt', '/s/secreto.txt', '/s/diez.txt%00.css', '/s/%00', '/s/%2fetc%2fpasswd',
        '/s/.env', '/s/%2eenv', '/s/sub/%2e', '/s/pista.txt', '/s/tubo.txt', '/s/noleer.bin', '/s/' . str_repeat('a/', 3000) . 'x',
    ];
    foreach ($ataques as $ataque) {
        $r = pedir(con_estaticos(), 'GET', $ataque);
        igual(404, $r->estado, $ataque);
        cierto(!str_contains($r->cuerpo, 'SECRETO') && !str_contains($r->cuerpo, 'root:'), "$ataque no filtra nada");
    }
    igual('<h1>inicio</h1>', pedir(con_estaticos(true), 'GET', '/s/..%2f..%2fsitio-secreto.txt', [['Accept', 'text/html']])->cuerpo, 'con spa responde la página, no el secreto');
    igual(404, pedir(con_estaticos(), 'GET', '/s/%252e%252e/sitio-secreto.txt')->estado);
    igual(400, estado("GET /s//etc/passwd HTTP/1.1\r\nHost: x\r\n\r\n", con_estaticos()), 'RUT-038: una barra doble no llega a los estáticos');
    igual('0123456789', pedir(con_estaticos(), 'GET', '/s/dentro.txt')->cuerpo, 'un enlace que queda dentro se sirve');
    igual('puntos', pedir(con_estaticos(), 'GET', '/s/a..b.txt')->cuerpo, 'dos puntos dentro de un nombre no son un salto');
}

function prueba_estaticos_solo_get_y_head(): void
{
    $r = pedir(con_estaticos(), 'POST', '/s/estilo.css');
    igual(405, $r->estado);
    igual('GET, HEAD', cabecera($r, 'Allow'));
    $salida = hablarle(con_estaticos(), "HEAD /s/diez.txt HTTP/1.1\r\nHost: x\r\n\r\n");
    cierto(str_contains($salida, "Content-Length: 10\r\n"), 'HEAD anuncia el tamaño');
    cierto(str_ends_with($salida, "\r\n\r\n"), 'HEAD no lleva cuerpo');
}

function prueba_estaticos_304_por_etag_y_por_fecha(): void
{
    $primera = pedir(con_estaticos(), 'GET', '/s/estilo.css');
    $etiqueta = cabecera($primera, 'ETag');
    foreach ([$etiqueta, "W/$etiqueta", "\"otra\", $etiqueta", '*'] as $condicion) {
        $r = pedir(con_estaticos(), 'GET', '/s/estilo.css', [['If-None-Match', $condicion]]);
        igual(304, $r->estado, $condicion);
        igual('', $r->cuerpo);
        igual($etiqueta, cabecera($r, 'ETag'));
        igual('no-cache', cabecera($r, 'Cache-Control'));
    }
    igual(200, pedir(con_estaticos(), 'GET', '/s/estilo.css', [['If-None-Match', '"otra"']])->estado);
    igual(304, pedir(con_estaticos(), 'GET', '/s/estilo.css', [['If-Modified-Since', cabecera($primera, 'Last-Modified')]])->estado);
    igual(200, pedir(con_estaticos(), 'GET', '/s/estilo.css', [['If-Modified-Since', 'Thu, 01 Jan 1970 00:00:00 GMT']])->estado);
    foreach (['tomorrow', 'now', '+1 year', '2099-01-01', 'Fri, 31 Dec 2099 23:59:59', 'Fri, 31 Dec 2099 23:59:59 UTC', 'Mon, 31 Dec 2099 23:59:59 GMT'] as $fecha) {
        igual(200, pedir(con_estaticos(), 'GET', '/s/estilo.css', [['If-Modified-Since', $fecha]])->estado, "'$fecha' no es una fecha HTTP");
    }
    igual(304, pedir(con_estaticos(), 'GET', '/s/estilo.css', [['If-Modified-Since', 'Thu, 31 Dec 2099 23:59:59 GMT']])->estado, 'IMF-fixdate posterior');
    igual(200, pedir(con_estaticos(), 'GET', '/s/estilo.css', [['If-None-Match', '"otra"'], ['If-Modified-Since', cabecera($primera, 'Last-Modified')]])->estado, 'If-None-Match manda sobre la fecha');
    $salida = hablarle(con_estaticos(), "GET /s/estilo.css HTTP/1.1\r\nHost: x\r\nIf-None-Match: $etiqueta\r\n\r\n");
    cierto(str_starts_with($salida, 'HTTP/1.1 304 Not Modified') && !str_contains($salida, 'Content-Length'), '304 sin cuerpo ni longitud');
}

function prueba_estaticos_el_documento_nunca_es_inmutable(): void
{
    igual('no-cache', cabecera(pedir(con_estaticos(), 'GET', '/s/'), 'Cache-Control'), 'index.html');
    igual('public, max-age=31536000, immutable', cabecera(pedir(con_estaticos(), 'GET', '/s/app.3f9a1c2b.js'), 'Cache-Control'), 'con huella');
    igual('no-cache', cabecera(pedir(con_estaticos(), 'GET', '/s/estilo.css'), 'Cache-Control'), 'sin huella');
    $propio = callado()->estaticos('/', carpeta_de_estaticos(), cache: 'public, max-age=600', documento: 'no-store');
    igual('public, max-age=600', cabecera(pedir($propio, 'GET', '/estilo.css'), 'Cache-Control'));
    igual('no-store', cabecera(pedir($propio, 'GET', '/'), 'Cache-Control'));
    igual('public, max-age=31536000, immutable', cabecera(pedir($propio, 'GET', '/app.3f9a1c2b.js'), 'Cache-Control'));
    foreach (['jquery-validation.js', 'my-component-v2.js', 'informe-20240101.csv', 'app.js'] as $nombre) {
        cierto(!preg_match(Cero\HUELLA, $nombre), "$nombre no tiene huella");
    }
    foreach (['main.3f9a1c2b4d5e6f70.js', 'index-BRrqfS5z.js', 'logo.a1b2c3d4.svg'] as $nombre) {
        cierto(preg_match(Cero\HUELLA, $nombre) === 1, "$nombre tiene huella");
    }
}

function prueba_estaticos_spa_responde_la_pagina_a_lo_que_no_existe(): void
{
    $r = pedir(con_estaticos(true), 'GET', '/s/usuarios/7');
    igual(200, $r->estado);
    igual('<h1>inicio</h1>', $r->cuerpo);
    igual('no-cache', cabecera($r, 'Cache-Control'));
    igual(404, pedir(con_estaticos(true), 'GET', '/s/falta.css')->estado, 'un recurso que falta sigue siendo 404');
    igual(200, pedir(con_estaticos(true), 'GET', '/s/ruta.con.punto', [['Accept', 'text/html,*/*']])->estado, 'si pide HTML, la página');
    igual(404, pedir(con_estaticos(), 'GET', '/s/usuarios/7')->estado, 'sin spa, 404');
}

function rango_de(string $rango, string $archivo = 'diez.txt', array $mas = []): Respuesta
{
    return pedir(con_estaticos(), 'GET', "/s/$archivo", [['Range', $rango], ...$mas]);
}

function prueba_estaticos_un_rango(): void
{
    $casos = ['bytes=0-0' => ['0', 'bytes 0-0/10'], 'bytes=2-4' => ['234', 'bytes 2-4/10'], 'bytes=7-' => ['789', 'bytes 7-9/10'],
        'bytes=-3' => ['789', 'bytes 7-9/10'], 'bytes=-50' => ['0123456789', 'bytes 0-9/10'], 'bytes=5-999999999999999999999' => ['56789', 'bytes 5-9/10'],
        'BYTES = 1 - 1' => null, 'bytes= 1 - 1' => ['1', 'bytes 1-1/10']];
    foreach ($casos as $rango => $esperado) {
        $r = rango_de($rango);
        if ($esperado === null) {
            igual(200, $r->estado, $rango);
            continue;
        }
        igual(206, $r->estado, $rango);
        igual($esperado[0], $r->cuerpo, $rango);
        igual($esperado[1], cabecera($r, 'Content-Range'), $rango);
    }
    $salida = hablarle(con_estaticos(), "GET /s/diez.txt HTTP/1.1\r\nHost: x\r\nRange: bytes=2-4\r\n\r\n");
    cierto(str_starts_with($salida, "HTTP/1.1 206 Partial Content\r\n") && str_contains($salida, "Content-Length: 3\r\n") && str_ends_with($salida, "\r\n\r\n234"), 'por el socket');
}

function prueba_estaticos_rangos_que_no_se_pueden_servir(): void
{
    foreach (['bytes=10-', 'bytes=10-20', 'bytes=-0', 'bytes=99999999999999999999999-'] as $rango) {
        $r = rango_de($rango);
        igual(416, $r->estado, $rango);
        igual('bytes */10', cabecera($r, 'Content-Range'), $rango);
        igual('', $r->cuerpo);
    }
    foreach (['bytes=5-3', 'bytes=0-1,3-4', 'bytes=-', 'bytes=a-b', 'items=0-1', 'bytes=0-1, 2-3', 'bytes=--1', ''] as $rango) {
        $r = rango_de($rango);
        igual(200, $r->estado, "$rango se ignora");
        igual('0123456789', $r->cuerpo, $rango);
    }
    igual(200, rango_de('bytes=0-0', 'vacio.txt')->estado, 'un archivo vacío no tiene rangos');
    $salida = hablarle(con_estaticos(), "GET /s/diez.txt HTTP/1.1\r\nHost: x\r\nRange: bytes=10-\r\n\r\n");
    cierto(str_starts_with($salida, "HTTP/1.1 416 Range Not Satisfiable\r\n") && str_contains($salida, "Content-Length: 0\r\n"), 'por el socket');
}

function prueba_estaticos_if_range(): void
{
    $etiqueta = cabecera(pedir(con_estaticos(), 'GET', '/s/diez.txt'), 'ETag');
    $fecha = cabecera(pedir(con_estaticos(), 'GET', '/s/diez.txt'), 'Last-Modified');
    igual(206, rango_de('bytes=0-1', 'diez.txt', [['If-Range', $etiqueta]])->estado);
    igual(206, rango_de('bytes=0-1', 'diez.txt', [['If-Range', $fecha]])->estado);
    igual(200, rango_de('bytes=0-1', 'diez.txt', [['If-Range', '"vieja"']])->estado, 'otra versión: entero');
    igual(200, rango_de('bytes=0-1', 'diez.txt', [['If-Range', "W/$etiqueta"]])->estado, 'If-Range compara fuerte');
}

function prueba_estaticos_un_archivo_grande_sale_por_trozos_dentro_del_presupuesto(): void
{
    $ruta = carpeta_de_estaticos() . '/grande.bin';
    $servidor = con_estaticos();
    $r = pedir($servidor, 'GET', '/s/grande.bin');
    cierto($r->cuerpo instanceof Tramo, 'más de 1 MiB no se lee entero');
    $c = new Conexion($servidor, 0.0);
    $c->recibir("GET /s/grande.bin HTTP/1.1\r\nHost: x\r\n\r\n", 0.0);
    $maximo = 0;
    $salida = '';
    while ($c->pendiente()) {
        $maximo = max($maximo, $servidor->enVuelo);
        $porcion = $c->porcion(16384);
        $salida .= $porcion;
        $c->escrito(strlen($porcion), 0.0);
    }
    $cuerpo = substr($salida, strpos($salida, "\r\n\r\n") + 4);
    igual(filesize($ruta), strlen($cuerpo));
    igual(md5_file($ruta), md5($cuerpo));
    cierto($maximo <= TROZO + 1024, "la conexión ocupa un trozo, no el archivo: $maximo");
    igual(0, $servidor->enVuelo, 'al terminar no queda nada contado');
    $r = rango_de('bytes=1000-2099999', 'grande.bin');
    igual(206, $r->estado);
    igual(2099000, $r->largo());
    igual(substr(file_get_contents($ruta), 1000, 2099000), $r->cuerpo->leer(0, 3 << 20));
    igual(substr(file_get_contents($ruta), 1010, 5), $r->cuerpo->leer(10, 5), 'se lee desde donde se pide');
}

function prueba_estaticos_un_fifo_no_bloquea_el_bucle(): void
{
    $antes = hrtime(true);
    igual(404, pedir(con_estaticos(), 'GET', '/s/tubo.txt')->estado, 'un FIFO no es un archivo');
    $ruta = sys_get_temp_dir() . '/cero-fifo-' . getmypid();
    @mkdir($ruta);
    file_put_contents("$ruta/x.bin", str_repeat('a', 3 << 20));
    $c = new Conexion(callado()->estaticos('/', $ruta), 0.0);
    $c->recibir("GET /x.bin HTTP/1.1\r\nHost: x\r\n\r\n", 0.0);
    $c->escrito(strlen($c->porcion(PHP_INT_MAX)), 0.0);
    unlink("$ruta/x.bin");
    posix_mkfifo("$ruta/x.bin", 0644);
    lanza(RuntimeException::class, function () use ($c) {
        while ($c->pendiente()) {
            $c->escrito(strlen($c->porcion(PHP_INT_MAX)), 0.0);
        }
    }, 'un FIFO puesto en lugar del archivo a mitad corta, no cuelga');
    unlink("$ruta/x.bin");
    rmdir($ruta);
    cierto(hrtime(true) - $antes < 2e9, 'sin esperar a nadie');
}

function prueba_estaticos_lo_que_no_se_puede_leer_es_404_antes_de_las_cabeceras(): void
{
    if (posix_getuid() === 0) {
        return;
    }
    igual(404, pedir(con_estaticos(), 'GET', '/s/noleer.bin')->estado);
    igual(404, pedir(con_estaticos(), 'GET', '/s/noleer.bin', [['Range', 'bytes=0-9']])->estado, 'tampoco un trozo');
}

function prueba_estaticos_un_enlace_a_un_oculto_no_lo_sirve(): void
{
    $r = pedir(con_estaticos(), 'GET', '/s/pista.txt');
    igual(404, $r->estado);
    cierto(!str_contains($r->cuerpo, 'CLAVE'), 'el destino del enlace también pasa la regla del punto');
}

function prueba_estaticos_un_archivo_que_cambia_a_mitad_corta_la_conexion(): void
{
    $ruta = sys_get_temp_dir() . '/cero-cambia-' . getmypid();
    @mkdir($ruta);
    file_put_contents("$ruta/x.bin", str_repeat('a', 3 << 20));
    $servidor = callado()->estaticos('/', $ruta);
    $c = new Conexion($servidor, 0.0);
    $c->recibir("GET /x.bin HTTP/1.1\r\nHost: x\r\n\r\n", 0.0);
    $c->escrito(strlen($c->porcion(PHP_INT_MAX)), 0.0);
    file_put_contents("$ruta/x.bin", 'corto');
    clearstatcache();
    lanza(RuntimeException::class, function () use ($c) {
        while ($c->pendiente()) {
            $c->escrito(strlen($c->porcion(PHP_INT_MAX)), 0.0);
        }
    }, 'no se mandan octetos de otro archivo con la longitud del primero');
    unlink("$ruta/x.bin");
    rmdir($ruta);
}

function prueba_estaticos_por_http2_tambien(): void
{
    $ruta = carpeta_de_estaticos() . '/grande.bin';
    $par = new Par(con_estaticos(), ajuste(4, 0x7fffffff) . ajuste(5, 16777215));
    $par->mandar(ventana(0, 0x7fffffff - 65535));
    $h = $par->h;
    $h->recibir(cab(1, bloque('/s/grande.bin')), 0.0);
    $maximo = 0;
    $salida = '';
    while ($h->pendiente()) {
        $maximo = max($maximo, $h->ocupado());
        $porcion = $h->porcion(16384);
        $salida .= $porcion;
        $h->escrito(strlen($porcion), 0.0);
    }
    $tramas = array_filter(desarmar($salida), fn($t) => $t['tipo'] === DATA && $t['flujo'] === 1);
    igual(md5_file($ruta), md5(implode('', array_column($tramas, 'carga'))));
    cierto(max(array_map(fn($t) => strlen($t['carga']), $tramas)) <= TROZO, 'aunque el cliente admita tramas de 16 MiB, cada DATA lee un trozo');
    cierto($maximo < 256 << 10, "h2 no guarda el archivo: $maximo");
    $par = new Par(con_estaticos());
    $par->mandar(cab(3, bloque('/s/diez.txt', 'GET', [['range', 'bytes=-2']])) . cab(5, bloque('/s/diez.txt', 'HEAD')));
    igual(206, $par->respuesta(3)['estado']);
    igual('89', $par->respuesta(3)['cuerpo']);
    igual('10', $par->respuesta(5)['campos']['content-length']);
    igual('', $par->respuesta(5)['cuerpo']);
}

function prueba_estaticos_la_carpeta_tiene_que_existir(): void
{
    lanza(InvalidArgumentException::class, fn() => callado()->estaticos('/', '/no/existe/' . getmypid()));
}
