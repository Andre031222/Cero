<?php

use Cero\Conexion;
use Cero\Hpack;
use Cero\Http2;
use Cero\Peticion;
use Cero\Respuesta;
use Cero\Servidor;

function servidor_h2c(): Servidor
{
    $eco = fn(Peticion $p) => new Respuesta(200, [], $p->cuerpo);
    return Servidor::vacio()
        ->get('/', fn() => 'ok')
        ->post('/eco', $eco)
        ->get('/version', fn(Peticion $p) => Respuesta::json([$p->version, $p->cabecera('upgrade'), $p->cabecera('http2-settings'), $p->cabecera('x-a')]));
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
    $h = $c->relevo;
    $salida = '';
    while ($h->pendiente()) {
        $porcion = $h->porcion(PHP_INT_MAX);
        $salida .= $porcion;
        $h->escrito(strlen($porcion), 0.0);
    }
    $fin = strpos($salida, "\r\n\r\n") + 4;
    $tramas = substr($salida, $fin);
    return [$h, substr($salida, 0, $fin), desarmar_h2c($tramas)];
}

function desarmar_h2c(string $octetos): array
{
    $tramas = [];
    while (strlen($octetos) >= 9) {
        $c = unpack('Nlargo/Ctipo/Cbanderas/Nflujo', "\0" . substr($octetos, 0, 9));
        $tramas[] = [$c['tipo'], $c['flujo'], substr($octetos, 9, $c['largo'])];
        $octetos = substr($octetos, 9 + $c['largo']);
    }
    return $tramas;
}

function del_flujo(array $tramas, int $flujo, int $tipo): string
{
    return implode('', array_map(fn($t) => $t[2], array_filter($tramas, fn($t) => $t[0] === $tipo && $t[1] === $flujo)));
}

function pide_h2c(string $verbo = 'GET', string $camino = '/version', string $ajustes = '', array $extra = [], string $cuerpo = '', string $version = 'HTTP/1.1'): string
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
    igual(Http2::SETTINGS, $tramas[0][0], 'lo primero tras el 101 son los SETTINGS del servidor');
    $campos = (new Hpack())->decodificar(del_flujo($tramas, 1, Http2::HEADERS));
    igual([':status', '200'], $campos[0]);
    igual('["HTTP/2",null,null,null]', del_flujo($tramas, 1, Http2::DATA), 'la acción la ve como HTTP/2 y sin las cabeceras del ascenso');
}

function prueba_h2c_los_ajustes_del_ascenso_son_del_cliente(): void
{
    [$h, , $tramas] = ascender(pide_h2c(ajustes: pack('nN', 4, 5)));
    igual(5, strlen(del_flujo($tramas, 1, Http2::DATA)), 'su ventana inicial vale para el flujo 1');
    $h->recibir(Http2::PREAMBULO . Http2::trama(Http2::SETTINGS, 0, 0) . Http2::trama(Http2::WINDOW_UPDATE, 0, 1, pack('N', 100)), 0.0);
    $resto = desarmar_h2c($h->porcion(PHP_INT_MAX));
    igual(20, strlen(del_flujo($resto, 1, Http2::DATA)), 'y el crédito siguiente completa la respuesta');
}

function prueba_h2c_el_cuerpo_se_lee_entero_antes_de_ascender(): void
{
    [$h, , $tramas] = ascender(pide_h2c('POST', '/eco', cuerpo: 'hola'));
    cierto($h !== null, 'se asciende con cuerpo');
    igual('hola', del_flujo($tramas, 1, Http2::DATA));
    [$h, , $tramas] = ascender(str_replace("Content-Length: 4\r\n\r\nhola", "Transfer-Encoding: chunked\r\n\r\n4\r\nhola\r\n0\r\n\r\n", pide_h2c('POST', '/eco', cuerpo: 'hola')));
    igual('hola', del_flujo($tramas, 1, Http2::DATA), 'también por trozos');
}

function prueba_h2c_lo_que_sigue_al_ascenso_es_http2(): void
{
    $despues = Http2::PREAMBULO . Http2::trama(Http2::SETTINGS, 0, 0)
        . Http2::trama(Http2::HEADERS, Http2::FIN_FLUJO | Http2::FIN_CABECERAS, 3, Hpack::codificar([[':method', 'GET'], [':scheme', 'http'], [':path', '/']]));
    [$h, , $tramas] = ascender(pide_h2c(), $despues);
    igual('ok', del_flujo($tramas, 3, Http2::DATA), 'el preámbulo y el flujo 3 en el mismo paquete');
    $h->recibir(Http2::trama(Http2::HEADERS, Http2::FIN_FLUJO | Http2::FIN_CABECERAS, 1, Hpack::codificar([[':method', 'GET'], [':scheme', 'http'], [':path', '/']])), 0.0);
    cierto($h->cerrando, 'el flujo 1 ya está usado');
}

function sin_ascenso(string $peticion, string $que): void
{
    [$h, $salida] = ascender($peticion);
    igual(null, $h, $que);
    cierto(str_starts_with($salida, 'HTTP/1.1 200 OK'), "$que: se responde en HTTP/1.1");
}

function prueba_h2c_solo_se_asciende_desde_http11(): void
{
    sin_ascenso(pide_h2c(version: 'HTTP/1.0'), 'HTTP/1.0');
    sin_ascenso(str_replace('Upgrade: h2c', 'Upgrade: websocket', pide_h2c()), 'otro protocolo');
    sin_ascenso(str_replace('Upgrade, HTTP2-Settings', 'Upgrade', pide_h2c()), 'sin HTTP2-Settings en Connection');
}

function prueba_h2c_hace_falta_un_solo_http2_settings_valido(): void
{
    sin_ascenso(pide_h2c(extra: ['HTTP2-Settings: AAMAAABk']), 'dos HTTP2-Settings');
    sin_ascenso(str_replace('HTTP2-Settings: ', 'HTTP2-Settings: ***', pide_h2c()), 'HTTP2-Settings que no es base64url');
    sin_ascenso(pide_h2c(ajustes: 'abcd'), 'HTTP2-Settings que no es múltiplo de seis');
    sin_ascenso(pide_h2c(ajustes: pack('nN', 2, 7)), 'HTTP2-Settings con un ajuste imposible');
    sin_ascenso(preg_replace('/HTTP2-Settings: [^\r]*\r\n/', '', pide_h2c()), 'sin HTTP2-Settings');
    [$h] = ascender(pide_h2c(ajustes: ''));
    cierto($h !== null, 'unos ajustes vacíos sí valen');
}
