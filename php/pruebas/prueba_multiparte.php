<?php

use Cero\Parte;
use Cero\Peticion;
use Cero\Servidor;

function formulario(array $partes, string $frontera = 'XyZ'): string
{
    $cuerpo = '';
    foreach ($partes as [$cabeza, $contenido]) {
        $cuerpo .= "--$frontera\r\n$cabeza\r\n\r\n$contenido\r\n";
    }
    return "$cuerpo--$frontera--\r\n";
}

function con_subidas(): Servidor
{
    return callado()->post('/subir', fn(Peticion $p) => array_map(
        fn(Parte $parte) => [$parte->nombre, $parte->archivo, $parte->tipo, $parte->tamano, $parte->archivo === null ? $parte->contenido() : md5($parte->contenido())],
        $p->partes(),
    ));
}

function subir(string $cuerpo, string $tipo = 'multipart/form-data; boundary=XyZ'): array
{
    $r = pedir(con_subidas(), 'POST', '/subir', [['Content-Type', $tipo]], $cuerpo);
    return [$r->estado, json_de($r) ?? $r->cuerpo];
}

function prueba_multiparte_campos_y_archivos(): void
{
    $binario = "\x00\x01\r\n--XY\xff";
    [$estado, $partes] = subir(formulario([
        ['Content-Disposition: form-data; name="titulo"', 'hola, qué tal'],
        ["Content-Disposition: form-data; name=\"foto\"; filename=\"../../etc/mi foto.png\"\r\nContent-Type: image/png", $binario],
        ['Content-Disposition: form-data; name="vacio"', ''],
        ['content-disposition: FORM-DATA; name=sin_comillas; filename="C:\\fakepath\\a\\b.txt"', 'x'],
        ['Content-Disposition: form-data; name="nada"; filename=""', ''],
    ]));
    igual(200, $estado);
    igual(['titulo', null, 'text/plain', 14, 'hola, qué tal'], $partes[0]);
    igual(['foto', 'mi_foto.png', 'image/png', strlen($binario), md5($binario)], $partes[1], 'el nombre pasa por sanear_nombre');
    igual(['vacio', null, 'text/plain', 0, ''], $partes[2]);
    igual(['sin_comillas', 'b.txt'], array_slice($partes[3], 0, 2), 'la barra invertida no escapa: se toma el último segmento');
    igual(['nada', ''], array_slice($partes[4], 0, 2), 'un archivo sin elegir llega con nombre vacío, distinto de un campo');
    $p = callado()->post('/f', fn(Peticion $p) => [$p->parte('foto')?->contenido() === $binario, $p->parte('nada')]);
    igual('[true,null]', pedir($p, 'POST', '/f', [['Content-Type', 'multipart/form-data; boundary="XyZ"']], formulario([["Content-Disposition: form-data; name=\"foto\"; filename=\"f\"", $binario]]))->cuerpo);
}

function prueba_multiparte_preambulo_epilogo_y_frontera_entre_comillas(): void
{
    $cuerpo = "esto se ignora\r\n" . formulario([['Content-Disposition: form-data; name="a"', '1']], 'a b:c') . 'epílogo';
    [$estado, $partes] = subir($cuerpo, 'multipart/form-data; charset=utf-8; boundary="a b:c"');
    igual(200, $estado);
    igual('1', $partes[0][4]);
    [$estado, $partes] = subir(formulario([['Content-Disposition: form-data; name="a"', '2']]), 'multipart/form-data; foo="; boundary=falso"; boundary=XyZ');
    igual(200, $estado, 'un boundary dentro de otro parámetro entre comillas no cuenta');
    igual('2', $partes[0][4]);
}

function prueba_multiparte_lo_mal_formado_es_400(): void
{
    $bien = formulario([['Content-Disposition: form-data; name="a"', '1']]);
    $casos = [
        'sin boundary' => [$bien, 'multipart/form-data'],
        'boundary vacío' => [$bien, 'multipart/form-data; boundary='],
        'boundary de más de 70' => [$bien, 'multipart/form-data; boundary=' . str_repeat('a', 71)],
        'boundary con caracteres raros' => [$bien, 'multipart/form-data; boundary=a<b'],
        'sin delimitador inicial' => ["nada\r\n", null],
        'sin cierre' => ["--XyZ\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\n1", null],
        'sin cabeceras' => ["--XyZ\r\n\r\n1\r\n--XyZ--", null],
        'sin nombre' => [formulario([['Content-Disposition: form-data', '1']]), null],
        'no es form-data' => [formulario([['Content-Disposition: attachment; name="a"', '1']]), null],
        'cabecera sin dos puntos' => [formulario([["Content-Disposition: form-data; name=\"a\"\r\nbasura", '1']]), null],
        'delimitador pegado a la parte' => ["--XyZbasura\r\n", null],
        'cuerpo vacío' => ['', null],
        'termina tras el delimitador' => ['--XyZ', null],
        'Content-Disposition repetida' => [formulario([["Content-Disposition: form-data; name=\"a\"\r\nContent-Disposition: form-data; name=\"b\"", '1']]), null],
        'name repetido' => [formulario([['Content-Disposition: form-data; name="a"; name="b"', '1']]), null],
        'comilla escapada' => [formulario([['Content-Disposition: form-data; name="a"; filename="x\\"y.txt"', '1']]), null],
        'parámetros con basura' => [formulario([['Content-Disposition: form-data; name="a" basura', '1']]), null],
        'boundary repetido' => [$bien, 'multipart/form-data; boundary=XyZ; boundary=otro'],
        'cabeceras de más de 8 KiB' => [formulario([["Content-Disposition: form-data; name=\"a\"\r\nX-Relleno: " . str_repeat('r', 9000), '1']]), null],
    ];
    foreach ($casos as $que => [$cuerpo, $tipo]) {
        igual(400, subir($cuerpo, $tipo ?? 'multipart/form-data; boundary=XyZ')[0], $que);
    }
    igual(415, subir($bien, 'application/json')[0], 'otro tipo es 415');
}

function prueba_multiparte_tope_de_partes(): void
{
    $muchas = array_fill(0, 256, ['Content-Disposition: form-data; name="a"', 'x']);
    igual(200, subir(formulario($muchas))[0], '256 partes caben');
    igual(413, subir(formulario([...$muchas, $muchas[0]]))[0], 'la 257 no');
}

function prueba_multiparte_por_el_socket_y_con_el_tope_del_cuerpo(): void
{
    $cuerpo = formulario([['Content-Disposition: form-data; name="doc"; filename="informe.pdf"', str_repeat('p', 5000)]]);
    $salida = hablarle(con_subidas(), "POST /subir HTTP/1.1\r\nHost: x\r\nContent-Type: multipart/form-data; boundary=XyZ\r\nContent-Length: " . strlen($cuerpo) . "\r\n\r\n$cuerpo");
    cierto(str_starts_with($salida, 'HTTP/1.1 200 ') && str_contains($salida, '"informe.pdf"'), 'llega entero');
    $chico = con_subidas()->topes(cuerpo: 1000);
    $salida = hablarle($chico, "POST /subir HTTP/1.1\r\nHost: x\r\nContent-Type: multipart/form-data; boundary=XyZ\r\nContent-Length: " . strlen($cuerpo) . "\r\n\r\n");
    cierto(str_starts_with($salida, 'HTTP/1.1 413 '), 'el tope del cuerpo vale para las subidas');
}

function prueba_multiparte_no_copia_lo_que_no_se_lee(): void
{
    $cuerpo = formulario(array_fill(0, 8, ['Content-Disposition: form-data; name="f"; filename="f.bin"', str_repeat('z', 1 << 20)]));
    $servidor = callado()->post('/m', function (Peticion $p) {
        $antes = memory_get_usage();
        $partes = $p->partes();
        return [count($partes), memory_get_usage() - $antes];
    });
    [$n, $usado] = json_de(pedir($servidor, 'POST', '/m', [['Content-Type', 'multipart/form-data; boundary=XyZ']], $cuerpo));
    igual(8, $n);
    cierto($usado < 64 << 10, "las partes apuntan al cuerpo: $usado octetos");
}
