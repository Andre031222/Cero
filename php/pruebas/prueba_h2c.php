<?php

use Cero\Conexion;
use Cero\Hpack;
use Cero\Peticion;
use Cero\Respuesta;
use Cero\Servidor;
use function Cero\{hpack_codificar, json, servidor, trama};
use const Cero\{DATA, FIN_CABECERAS, FIN_FLUJO, HEADERS, PREAMBULO, SETTINGS, WINDOW_UPDATE};

function servidor_h2c(): Servidor
{
    $eco = fn(Peticion $p) => new Respuesta(200, [], $p->cuerpo);
    return servidor()
        ->get('/', fn() => 'ok')
        ->post('/eco', $eco)
        ->get('/version', fn(Peticion $p) => json([$p->version, $p->cabecera('upgrade'), $p->cabecera('http2-settings'), $p->cabecera('x-a')]));
}

function base64url(string $crudo): string
{
    return rtrim(strtr(base64_encode($crudo), '+/', '-_'), '=');
}

function ascender(string $peticion, string $despues = ''): array
{
    $c = new Conexion(servidor_h2c(), 0.0);
    $c->recibir($peticion . $despues, 0.0);
    if ($c->relevo === null) {
        return [null, $c->porcion(PHP_INT_MAX), []];
    }
    $salida = vaciar($c->relevo);
    $fin = strpos($salida, "\r\n\r\n") + 4;
    $tramas = substr($salida, $fin);
    return [$c->relevo, substr($salida, 0, $fin), desarmar($tramas)];
}

function del_flujo(array $tramas, int $flujo, int $tipo): string
{
    return implode('', array_map(fn($t) => $t['carga'], array_filter($tramas, fn($t) => $t['tipo'] === $tipo && $t['flujo'] === $flujo)));
}

function pide_h2c(string $verbo = 'GET', string $camino = '/version', string $ajustes = "\0\3\0\0\0d", array $extra = [], string $cuerpo = '', string $version = 'HTTP/1.1'): string
{
    $lineas = ["$verbo $camino $version", 'Host: x', 'Connection: Upgrade, HTTP2-Settings', 'Upgrade: h2c', 'HTTP2-Settings: ' . base64url($ajustes), ...$extra];
    if ($cuerpo !== '') {
        $lineas[] = 'Content-Length: ' . strlen($cuerpo);
    }
    return implode("\r\n", $lineas) . "\r\n\r\n" . $cuerpo;
}

function prueba_h2c_el_ascenso_responde_la_primera_peticion_en_el_flujo_1(): void
{
    [$h, $cabeza, $tramas] = ascender(pide_h2c(ajustes: pack('nN', 3, 100)));
    cierto($h !== null, 'se asciende');
    igual("HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: h2c\r\n\r\n", $cabeza);
    igual(SETTINGS, $tramas[0]['tipo'], 'lo primero tras el 101 son los SETTINGS del servidor');
    $campos = (new Hpack())->decodificar(del_flujo($tramas, 1, HEADERS));
    igual([':status', '200'], $campos[0]);
    igual('["HTTP/2",null,null,null]', del_flujo($tramas, 1, DATA), 'la acción la ve como HTTP/2 y sin las cabeceras del ascenso');
}

function prueba_h2c_los_ajustes_del_ascenso_son_del_cliente(): void
{
    [$h, , $tramas] = ascender(pide_h2c(ajustes: pack('nN', 4, 5)));
    igual(5, strlen(del_flujo($tramas, 1, DATA)), 'su ventana inicial vale para el flujo 1');
    $h->recibir(PREAMBULO . trama(SETTINGS, 0, 0) . trama(WINDOW_UPDATE, 0, 1, pack('N', 100)), 0.0);
    $octetos = $h->porcion(PHP_INT_MAX);
    $resto = desarmar($octetos);
    igual(20, strlen(del_flujo($resto, 1, DATA)), 'y el crédito siguiente completa la respuesta');
}

function prueba_h2c_h2_056_el_cuerpo_se_lee_entero_antes_de_ascender(): void
{
    [$h, , $tramas] = ascender(pide_h2c('POST', '/eco', cuerpo: 'hola'));
    cierto($h !== null, 'se asciende con cuerpo');
    igual('hola', del_flujo($tramas, 1, DATA));
    [$h, , $tramas] = ascender(str_replace("Content-Length: 4\r\n\r\nhola", "Transfer-Encoding: chunked\r\n\r\n4\r\nhola\r\n0\r\n\r\n", pide_h2c('POST', '/eco', cuerpo: 'hola')));
    igual('hola', del_flujo($tramas, 1, DATA), 'también por trozos');
}

function prueba_h2c_h2_056_lo_que_sigue_al_ascenso_es_http2(): void
{
    $despues = PREAMBULO . trama(SETTINGS, 0, 0)
        . trama(HEADERS, FIN_FLUJO | FIN_CABECERAS, 3, hpack_codificar([[':method', 'GET'], [':scheme', 'http'], [':path', '/']]));
    [$h, , $tramas] = ascender(pide_h2c(), $despues);
    igual('ok', del_flujo($tramas, 3, DATA), 'el preámbulo y el flujo 3 en el mismo paquete');
    [, , $tramas] = ascender(pide_h2c('POST', '/eco', cuerpo: 'hola'), $despues);
    igual('hola', del_flujo($tramas, 1, DATA), 'el cuerpo, el preámbulo y el flujo 3 en una sola escritura');
    igual('ok', del_flujo($tramas, 3, DATA));
    $h->recibir(trama(HEADERS, FIN_FLUJO | FIN_CABECERAS, 1, hpack_codificar([[':method', 'GET'], [':scheme', 'http'], [':path', '/']])), 0.0);
    cierto($h->cerrando, 'el flujo 1 ya está usado');
}

function sin_ascenso(string $peticion, string $que): void
{
    [$h, $salida] = ascender($peticion);
    igual(null, $h, $que);
    cierto(str_starts_with($salida, 'HTTP/1.1 200 OK'), "$que: se responde en HTTP/1.1");
}

function prueba_h2c_h2_057_solo_se_asciende_desde_http11_y_con_upgrade_h2c_y_nada_mas(): void
{
    sin_ascenso(pide_h2c(version: 'HTTP/1.0'), 'HTTP/1.0');
    sin_ascenso(str_replace('Upgrade: h2c', 'Upgrade: websocket', pide_h2c()), 'otro protocolo');
    sin_ascenso(str_replace('Upgrade, HTTP2-Settings', 'Upgrade', pide_h2c()), 'sin HTTP2-Settings en Connection');
    sin_ascenso(str_replace('Upgrade: h2c', 'Upgrade: h2c, websocket', pide_h2c()), 'h2c y otro protocolo');
    sin_ascenso(pide_h2c(extra: ['Upgrade: websocket']), 'dos líneas de Upgrade se juntan en una lista');
    sin_ascenso(str_replace('Upgrade, HTTP2-Settings', 'HTTP2-Settings', pide_h2c()), 'sin Upgrade en Connection');
    [$h] = ascender(str_replace('Upgrade: h2c', 'Upgrade: H2C', pide_h2c()));
    cierto($h !== null, 'H2C en mayúsculas también asciende');
}

function prueba_h2c_h2_058_hace_falta_un_solo_http2_settings_valido(): void
{
    sin_ascenso(pide_h2c(extra: ['HTTP2-Settings: AAMAAABk']), 'dos HTTP2-Settings');
    sin_ascenso(str_replace('HTTP2-Settings: ', 'HTTP2-Settings: ***', pide_h2c()), 'HTTP2-Settings que no es base64url');
    sin_ascenso(pide_h2c(ajustes: 'abcd'), 'HTTP2-Settings que no es múltiplo de seis');
    sin_ascenso(str_replace('HTTP2-Settings: AAMAAABk', 'HTTP2-Settings: AAMAAABk=', pide_h2c(ajustes: pack('nN', 3, 100))), 'HTTP2-Settings con relleno');
    sin_ascenso(str_replace('HTTP2-Settings: AAMAAABk', 'HTTP2-Settings: AAMAAABkA', pide_h2c(ajustes: pack('nN', 3, 100))), 'un último grupo de un solo carácter');
    sin_ascenso(preg_replace('/HTTP2-Settings: [^\r]*\r\n/', '', pide_h2c()), 'sin HTTP2-Settings');
    sin_ascenso(pide_h2c(ajustes: ''), 'HTTP2-Settings vacío');
}

function prueba_h2c_h2_060_un_cuerpo_de_mas_de_una_ventana_no_asciende(): void
{
    $justo = str_repeat('x', 65535);
    [$h, , $tramas] = ascender(pide_h2c('POST', '/eco', cuerpo: $justo));
    cierto($h !== null, 'con 65 535 octetos todavía se asciende');
    igual($justo, del_flujo($tramas, 1, DATA));
    $grande = str_repeat('x', 65536);
    [$h, $salida] = ascender(pide_h2c('POST', '/eco', cuerpo: $grande));
    igual(null, $h, 'con 65 536 declarados no');
    cierto(str_starts_with($salida, 'HTTP/1.1 200 OK') && str_ends_with($salida, $grande), 'y se responde en HTTP/1.1 con el cuerpo entero');
    $troceada = str_replace("Content-Length: 65536\r\n\r\n$grande", "Transfer-Encoding: chunked\r\n\r\n10000\r\n$grande\r\n0\r\n\r\n", pide_h2c('POST', '/eco', cuerpo: $grande));
    [$h, $salida] = ascender($troceada);
    igual(null, $h, 'ni por trozos');
    cierto(str_starts_with($salida, 'HTTP/1.1 200 OK') && str_ends_with($salida, $grande), 'por trozos también llega entero');
}

function prueba_h2c_h2_061_unos_ajustes_imposibles_cierran_con_protocol_error(): void
{
    foreach ([pack('nN', 2, 7), pack('nN', 4, 0x80000000), pack('nN', 5, 100)] as $ajustes) {
        [$h, $cabeza, $tramas] = ascender(pide_h2c(ajustes: $ajustes));
        $que = bin2hex($ajustes);
        cierto($h !== null && str_starts_with($cabeza, 'HTTP/1.1 101'), "$que: se asciende");
        igual(SETTINGS, $tramas[0]['tipo'] ?? null, "$que: primero los SETTINGS del servidor");
        igual([null, 0], [adios($tramas), cuantos($tramas, HEADERS)], "$que: sin GOAWAY antes del preámbulo, y la acción no corre");
        $h->recibir(PREAMBULO, 0.0);
        $resto = vaciar($h);
        igual(0x1, adios(desarmar($resto)), "$que: tras el preámbulo, GOAWAY PROTOCOL_ERROR");
        cierto($h->cerrando, "$que: y se cierra");
    }
}
