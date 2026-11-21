<?php

use Cero\Acceso;
use Cero\Conexion;
use Cero\Metricas;
use Cero\Hpack;
use Cero\Http2;
use Cero\Peticion;
use Cero\Respuesta;
use Cero\Servidor;

const FIN = Http2::FIN_FLUJO | Http2::FIN_CABECERAS;

function servidor_h2(): Servidor
{
    $eco = fn(Peticion $p) => new Respuesta(200, [], $p->cuerpo);
    return Servidor::vacio()
        ->registro(fn() => null)
        ->get('/', fn() => 'ok')
        ->get('/eco', $eco)
        ->post('/eco', $eco)
        ->get('/grande', fn() => str_repeat('x', 1 << 20))
        ->get('/capas', fn() => new Respuesta(200, [['X-Capa', 'Sí'], ['Keep-Alive', 'timeout=5'], ['Upgrade', 'h2c'], ['Content-Length', '99']], 'hola'))
        ->get('/enorme', fn() => new Respuesta(200, [['x-grande', str_repeat('v', 20000)]], 'ok'))
        ->get('/cabeceras', fn(Peticion $p) => Respuesta::json(['host' => $p->cabecera('host'), 'cookie' => $p->cabecera('cookie'), 'version' => $p->version, 'consulta' => $p->consulta]));
}

final class Par
{
    public Http2 $h;
    public float $ahora = 0.0;
    public array $vistas = [];
    private string $resto = '';
    private Hpack $hpack;

    public function __construct(?Servidor $servidor = null, string $ajustes = '', ?string $cliente = null)
    {
        $c = new Conexion($servidor ?? servidor_h2(), 0.0);
        $c->cliente = $cliente;
        $c->recibir(Http2::PREAMBULO . Http2::trama(Http2::SETTINGS, 0, 0, $ajustes), 0.0);
        cierto($c->relevo !== null, 'el preámbulo releva la conexión a HTTP/2');
        $this->h = $c->relevo;
        $this->hpack = new Hpack(4096, 1 << 30);
        $primeras = $this->leer();
        igual(Http2::SETTINGS, $primeras[0]['tipo'] ?? null, 'la primera trama es SETTINGS');
        $this->mandar(Http2::trama(Http2::SETTINGS, Http2::ACK, 0));
    }

    public function mandar(string $octetos): array
    {
        $this->h->recibir($octetos, $this->ahora);
        return $this->leer();
    }

    public function esperar(float $segundos): array
    {
        $this->ahora += $segundos;
        $this->h->vencida($this->ahora);
        return $this->leer();
    }

    public function leer(): array
    {
        $this->resto .= vaciar($this->h, $this->ahora);
        $nuevas = desarmar($this->resto);
        array_push($this->vistas, ...$nuevas);
        return $nuevas;
    }

    public function respuesta(int $flujo): array
    {
        $bloque = '';
        $cuerpo = '';
        $fin = false;
        $campos = [];
        foreach ($this->vistas as $t) {
            if ($t['flujo'] !== $flujo) {
                continue;
            }
            if ($t['tipo'] === Http2::HEADERS || $t['tipo'] === Http2::CONTINUATION) {
                $bloque .= $t['carga'];
                if ($t['banderas'] & Http2::FIN_CABECERAS) {
                    $campos = $this->hpack->decodificar($bloque);
                    $bloque = '';
                }
            }
            if ($t['tipo'] === Http2::DATA) {
                $cuerpo .= $t['carga'];
            }
            $fin = $fin || ($t['tipo'] !== Http2::CONTINUATION && $t['tipo'] !== Http2::RST_STREAM && ($t['banderas'] & Http2::FIN_FLUJO));
        }
        $mapa = [];
        foreach ($campos as [$n, $v]) {
            $mapa[$n] = $v;
        }
        return ['estado' => (int) ($mapa[':status'] ?? 0), 'campos' => $mapa, 'lista' => $campos, 'cuerpo' => $cuerpo, 'fin' => $fin];
    }

    public function viva(): bool
    {
        $respuesta = $this->mandar(Http2::trama(Http2::PING, 0, 0, 'vivavida'));
        return !$this->h->cerrando && array_filter($respuesta, fn($t) => $t['tipo'] === Http2::PING && $t['carga'] === 'vivavida') !== [];
    }
}

function desarmar(string &$octetos): array
{
    $tramas = [];
    while (strlen($octetos) >= 9) {
        $c = unpack('Nlargo/Ctipo/Cbanderas/Nflujo', "\0" . substr($octetos, 0, 9));
        if (strlen($octetos) < 9 + $c['largo']) {
            break;
        }
        $tramas[] = ['tipo' => $c['tipo'], 'banderas' => $c['banderas'], 'flujo' => $c['flujo'] & 0x7fffffff, 'carga' => substr($octetos, 9, $c['largo'])];
        $octetos = substr($octetos, 9 + $c['largo']);
    }
    return $tramas;
}

function bloque(string $camino = '/', string $verbo = 'GET', array $extra = [], ?array $pseudo = null): string
{
    $pseudo ??= [[':method', $verbo], [':scheme', 'http'], [':path', $camino], [':authority', 'x']];
    return Hpack::codificar([...$pseudo, ...$extra]);
}

function cab(int $flujo, string $bloque, int $banderas = FIN): string
{
    return Http2::trama(Http2::HEADERS, $banderas, $flujo, $bloque);
}

function datos(int $flujo, string $carga, bool $fin = false): string
{
    return Http2::trama(Http2::DATA, $fin ? Http2::FIN_FLUJO : 0, $flujo, $carga);
}

function ventana(int $flujo, int $cuanto): string
{
    return Http2::trama(Http2::WINDOW_UPDATE, 0, $flujo, pack('N', $cuanto));
}

function ajuste(int $id, int $valor): string
{
    return pack('nN', $id, $valor);
}

function adios(array $tramas): ?int
{
    foreach ($tramas as $t) {
        if ($t['tipo'] === Http2::GOAWAY) {
            return unpack('N', substr($t['carga'], 4, 4))[1];
        }
    }
    return null;
}

function corte(array $tramas, int $flujo): ?int
{
    foreach ($tramas as $t) {
        if ($t['tipo'] === Http2::RST_STREAM && $t['flujo'] === $flujo) {
            return unpack('N', $t['carga'])[1];
        }
    }
    return null;
}

function cuantos(array $tramas, int $tipo, ?int $flujo = null): int
{
    return count(array_filter($tramas, fn($t) => $t['tipo'] === $tipo && ($flujo === null || $t['flujo'] === $flujo)));
}

function rompe(string $octetos, int $codigo, string $que, ?Par $par = null): void
{
    $par ??= new Par();
    igual($codigo, adios($par->mandar($octetos)), $que);
    cierto($par->h->cerrando, "$que: la conexión se cierra");
}

function corta(string $octetos, int $flujo, int $codigo, string $que, ?Par $par = null): Par
{
    $par ??= new Par();
    $vistas = $par->mandar($octetos);
    igual(null, adios($vistas), "$que: no rompe la conexión");
    igual($codigo, corte($vistas, $flujo), $que);
    cierto($par->viva(), "$que: la conexión sigue");
    return $par;
}

function prueba_h2_001_un_preambulo_que_no_es_no_se_atiende(): void
{
    $c = new Conexion(servidor_h2(), 0.0);
    $c->recibir('PRI * HTTP/2.0', 0.0);
    igual([null, false], [$c->relevo, $c->pendiente()], 'medio preámbulo espera al resto');
    $c->recibir("\r\n\r\nSM\r\n\r\n", 0.0);
    cierto($c->relevo !== null, 'el preámbulo entero sí');
    $c = new Conexion(servidor_h2(), 0.0);
    $c->recibir("PRI * HTTP/2.0\r\n\r\nXX\r\n\r\n", 0.0);
    cierto($c->relevo === null && str_starts_with($c->porcion(100), 'HTTP/1.1 505'), 'un preámbulo falso es HTTP/1.1 y se rechaza');
    $h = new Http2(servidor_h2(), 0.0, "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\r", null, new Peticion('GET', '/', '/', '', 'HTTP/1.1', []), '');
    $octetos = substr($h->porcion(PHP_INT_MAX), strpos($h->porcion(PHP_INT_MAX), "\r\n\r\n") + 4);
    igual(Http2::PROTOCOLO, adios(desarmar($octetos)), 'tras un ascenso, el preámbulo malo es un GOAWAY');
}

function prueba_h2_002_settings_sobre_un_flujo(): void
{
    rompe(Http2::trama(Http2::SETTINGS, 0, 1, ''), Http2::PROTOCOLO, 'SETTINGS en el flujo 1');
}

function prueba_h2_003_settings_que_no_es_multiplo_de_seis(): void
{
    rompe(Http2::trama(Http2::SETTINGS, 0, 0, '12345'), Http2::TAMANO, 'cinco octetos');
    rompe(Http2::trama(Http2::SETTINGS, Http2::ACK, 0, ajuste(4, 1)), Http2::TAMANO, 'ACK con carga');
}

function prueba_h2_004_data_sobre_el_flujo_0(): void
{
    rompe(datos(0, 'x'), Http2::PROTOCOLO, 'DATA en 0');
}

function prueba_h2_005_headers_sobre_el_flujo_0(): void
{
    rompe(cab(0, bloque()), Http2::PROTOCOLO, 'HEADERS en 0');
}

function prueba_h2_006_headers_sobre_un_flujo_par(): void
{
    rompe(cab(2, bloque()), Http2::PROTOCOLO, 'HEADERS en 2');
}

function prueba_h2_007_un_identificador_que_no_avanza(): void
{
    rompe(cab(5, bloque()) . cab(3, bloque()), Http2::PROTOCOLO, 'el 3 después del 5');
}

function prueba_h2_008_continuation_sin_headers(): void
{
    rompe(Http2::trama(Http2::CONTINUATION, Http2::FIN_CABECERAS, 1, bloque()), Http2::PROTOCOLO, 'CONTINUATION suelto');
    rompe(cab(1, bloque()) . Http2::trama(Http2::CONTINUATION, Http2::FIN_CABECERAS, 1, ''), Http2::PROTOCOLO, 'CONTINUATION tras un HEADERS terminado');
}

function prueba_h2_009_push_promise_de_un_cliente(): void
{
    rompe(Http2::trama(Http2::PUSH_PROMISE, Http2::FIN_CABECERAS, 1, pack('N', 2) . bloque()), Http2::PROTOCOLO, 'PUSH_PROMISE');
}

function prueba_h2_010_ping_que_no_mide_ocho(): void
{
    rompe(Http2::trama(Http2::PING, 0, 0, 'corto'), Http2::TAMANO, 'PING de cinco');
}

function prueba_h2_011_ping_sobre_un_flujo(): void
{
    rompe(Http2::trama(Http2::PING, 0, 1, '12345678'), Http2::PROTOCOLO, 'PING en el flujo 1');
}

function prueba_h2_012_window_update_que_no_mide_cuatro(): void
{
    rompe(Http2::trama(Http2::WINDOW_UPDATE, 0, 0, 'abc'), Http2::TAMANO, 'WINDOW_UPDATE de tres');
}

function prueba_h2_013_incremento_cero_sobre_la_conexion(): void
{
    rompe(ventana(0, 0), Http2::PROTOCOLO, 'incremento 0 en la conexión');
    corta(cab(1, bloque('/grande')) . ventana(1, 0), 1, Http2::PROTOCOLO, 'incremento 0 en un flujo corta solo el flujo', new Par(null, ajuste(4, 0)));
}

function prueba_h2_014_una_trama_mayor_que_el_maximo(): void
{
    rompe(Http2::trama(Http2::DATA, 0, 1, str_repeat('x', Http2::TRAMA + 1)), Http2::TAMANO, 'DATA de 16 KiB + 1');
    $par = new Par();
    $par->mandar(cab(1, bloque('/eco', 'POST'), Http2::FIN_CABECERAS));
    $par->mandar(Http2::trama(Http2::DATA, Http2::FIN_FLUJO, 1, str_repeat('x', Http2::TRAMA)));
    igual(Http2::TRAMA, strlen($par->respuesta(1)['cuerpo']), 'una de 16 KiB justos sí');
}

function prueba_h2_015_un_indice_fuera_de_la_tabla_rompe_la_conexion(): void
{
    rompe(cab(1, "\x82\x86\x84\xbe"), Http2::COMPRESION, 'índice 62 sin tabla dinámica');
}

function prueba_h2_016_eos_en_una_cabecera_rompe_la_conexion(): void
{
    rompe(cab(1, "\x82\x86\x84\x01\x84\xff\xff\xff\xff"), Http2::COMPRESION, 'EOS en :authority');
}

function prueba_h2_017_un_segundo_bloque_sin_fin_de_flujo(): void
{
    rompe(cab(1, bloque('/eco', 'POST'), Http2::FIN_CABECERAS) . cab(1, Hpack::codificar([['x-a', '1']]), Http2::FIN_CABECERAS), Http2::PROTOCOLO, 'dos bloques sin END_STREAM');
}

function prueba_h2_018_un_metodo_no_implementado_corta_el_flujo(): void
{
    $par = new Par();
    $par->mandar(cab(1, bloque('/', 'BREW')));
    igual(501, $par->respuesta(1)['estado']);
    cierto($par->viva(), 'la conexión sigue');
    $par->mandar(cab(3, bloque()));
    igual([200, 'ok'], [$par->respuesta(3)['estado'], $par->respuesta(3)['cuerpo']], 'y atiende la siguiente');
}

function prueba_h2_019_un_nombre_con_mayusculas_es_malformado(): void
{
    corta(cab(1, bloque(extra: [['X-Grande', '1']])), 1, Http2::PROTOCOLO, 'X-Grande');
}

function prueba_h2_020_faltan_pseudo_campos(): void
{
    foreach ([':method', ':scheme', ':path'] as $falta) {
        $pseudo = array_values(array_filter([[':method', 'GET'], [':scheme', 'http'], [':path', '/']], fn($c) => $c[0] !== $falta));
        corta(cab(1, bloque(pseudo: $pseudo)), 1, Http2::PROTOCOLO, "sin $falta");
    }
}

function prueba_h2_021_un_path_vacio_es_malformado(): void
{
    corta(cab(1, bloque('')), 1, Http2::PROTOCOLO, ':path vacío');
}

function prueba_h2_022_un_pseudo_campo_repetido_es_malformado(): void
{
    corta(cab(1, bloque(pseudo: [[':method', 'GET'], [':scheme', 'http'], [':path', '/'], [':path', '/']])), 1, Http2::PROTOCOLO, ':path dos veces');
}

function prueba_h2_023_un_pseudo_campo_tras_uno_normal_es_malformado(): void
{
    corta(cab(1, bloque(pseudo: [[':method', 'GET'], [':scheme', 'http'], ['x-a', '1'], [':path', '/']])), 1, Http2::PROTOCOLO, ':path tras x-a');
}

function prueba_h2_024_un_pseudo_campo_desconocido_es_malformado(): void
{
    corta(cab(1, bloque(extra: [[':protocolo', 'x']], pseudo: [[':method', 'GET'], [':scheme', 'http'], [':path', '/']])), 1, Http2::PROTOCOLO, ':protocolo');
    corta(cab(1, bloque(pseudo: [[':status', '200'], [':method', 'GET'], [':scheme', 'http'], [':path', '/']])), 1, Http2::PROTOCOLO, ':status en una petición');
}

function prueba_h2_025_una_cabecera_de_conexion_es_malformada(): void
{
    foreach (['connection', 'keep-alive', 'proxy-connection', 'transfer-encoding', 'upgrade'] as $nombre) {
        corta(cab(1, bloque(extra: [[$nombre, 'x']])), 1, Http2::PROTOCOLO, $nombre);
    }
    corta(cab(1, bloque(extra: [['x-a', "uno\r\nx-b: dos"]])), 1, Http2::PROTOCOLO, 'un valor con CRLF');
}

function prueba_h2_026_te_que_no_es_trailers_es_malformado(): void
{
    corta(cab(1, bloque(extra: [['te', 'gzip']])), 1, Http2::PROTOCOLO, 'te: gzip');
    $par = new Par();
    $par->mandar(cab(1, bloque(extra: [['te', 'trailers']])));
    igual(200, $par->respuesta(1)['estado'], 'te: trailers sí');
}

function prueba_h2_027_el_servidor_abre_con_sus_settings(): void
{
    $c = new Conexion(servidor_h2(), 0.0);
    $c->recibir(Http2::PREAMBULO, 0.0);
    $octetos = $c->relevo->porcion(PHP_INT_MAX);
    $primera = desarmar($octetos)[0];
    igual([Http2::SETTINGS, 0, 0], [$primera['tipo'], $primera['banderas'], $primera['flujo']]);
    $ajustes = [];
    foreach (str_split($primera['carga'], 6) as $par) {
        ['id' => $id, 'valor' => $valor] = unpack('nid/Nvalor', $par);
        $ajustes[$id] = $valor;
    }
    igual([2 => 0, 3 => Http2::FLUJOS, 4 => Http2::VENTANA, 5 => Http2::TRAMA, 6 => Http2::LISTA], $ajustes, 'sin push, con topes de flujos y de lista');
    $par = new Par();
    igual(1, cuantos($par->mandar(Http2::trama(Http2::SETTINGS, 0, 0, ajuste(0x99, 7))), Http2::SETTINGS), 'unos ajustes desconocidos se reconocen con ACK');
}

function prueba_h2_028_ping_vuelve_con_la_misma_carga(): void
{
    $vistas = (new Par())->mandar(Http2::trama(Http2::PING, 0, 0, 'ochoocho'));
    igual([[Http2::PING, Http2::ACK, 'ochoocho']], array_map(fn($t) => [$t['tipo'], $t['banderas'], $t['carga']], $vistas));
    igual([], (new Par())->mandar(Http2::trama(Http2::PING, Http2::ACK, 0, 'ochoocho')), 'un ACK no se contesta');
}

function prueba_h2_029_una_respuesta_grande_no_tapa_a_las_demas(): void
{
    $par = new Par();
    $par->mandar(cab(1, bloque('/grande')) . cab(3, bloque('/')));
    $orden = array_map(fn($t) => [$t['tipo'], $t['flujo'], $t['banderas'] & Http2::FIN_FLUJO], $par->vistas);
    $termina3 = array_search([Http2::DATA, 3, Http2::FIN_FLUJO], $orden, true);
    $datos1 = array_keys(array_filter($orden, fn($t) => $t[0] === Http2::DATA && $t[1] === 1));
    cierto($termina3 !== false && $termina3 < end($datos1), 'el flujo 3 termina mientras el 1 sigue mandando');
    igual('ok', $par->respuesta(3)['cuerpo']);
    igual(Http2::VENTANA, strlen($par->respuesta(1)['cuerpo']) + 2, 'la ventana de la conexión se reparte entre los dos');
}

function prueba_h2_030_un_flujo_anulado_no_afecta_a_los_demas(): void
{
    $par = new Par(null, ajuste(4, 0));
    $par->mandar(cab(1, bloque('/grande')) . cab(3, bloque('/grande')));
    $par->mandar(Http2::trama(Http2::RST_STREAM, 0, 1, pack('N', Http2::CANCELADO)));
    igual(1, $par->h->activos(), 'solo queda el 3');
    $par->mandar(ventana(3, 1000));
    igual(1000, strlen($par->respuesta(3)['cuerpo']));
    igual('', $par->respuesta(1)['cuerpo']);
}

function prueba_h2_031_la_ventana_de_un_flujo_nuevo_es_la_negociada(): void
{
    $par = new Par(null, ajuste(4, 100));
    $par->mandar(cab(1, bloque('/grande')));
    igual(100, strlen($par->respuesta(1)['cuerpo']));
    $par->mandar(Http2::trama(Http2::SETTINGS, 0, 0, ajuste(4, 300)));
    igual(300, strlen($par->respuesta(1)['cuerpo']), 'subirla mueve la de los flujos abiertos');
}

function prueba_h2_032_un_bloque_que_no_cabe_continua_en_continuation(): void
{
    $par = new Par();
    $b = bloque('/cabeceras', extra: [['cookie', 'a=1'], ['cookie', 'b=2']]);
    $par->mandar(Http2::trama(Http2::HEADERS, Http2::FIN_FLUJO, 1, substr($b, 0, 3))
        . Http2::trama(Http2::CONTINUATION, 0, 1, substr($b, 3, 4))
        . Http2::trama(Http2::CONTINUATION, Http2::FIN_CABECERAS, 1, substr($b, 7)));
    igual(200, $par->respuesta(1)['estado'], 'la petición en tres trozos');
    $par->mandar(cab(3, bloque('/enorme')));
    igual([1, 1], [cuantos($par->vistas, Http2::HEADERS, 3), cuantos($par->vistas, Http2::CONTINUATION, 3)], 'la respuesta de 20 KB de cabeceras');
    igual(20000, strlen($par->respuesta(3)['campos']['x-grande']));
}

function prueba_h2_033_los_nombres_de_la_respuesta_van_en_minuscula(): void
{
    $par = new Par();
    $par->mandar(cab(1, bloque('/capas')));
    $campos = $par->respuesta(1)['campos'];
    igual('Sí', $campos['x-capa'] ?? null);
    foreach (array_keys($campos) as $nombre) {
        igual(strtolower($nombre), $nombre);
    }
}

function prueba_h2_034_las_cabeceras_de_conexion_no_salen(): void
{
    $par = new Par();
    $par->mandar(cab(1, bloque('/capas')));
    $r = $par->respuesta(1);
    igual([false, false], [isset($r['campos']['keep-alive']), isset($r['campos']['upgrade'])]);
    igual(['4', 'hola'], [$r['campos']['content-length'], $r['cuerpo']], 'content-length es el del cuerpo, no el de la acción');
}

function prueba_h2_035_los_trailers_se_decodifican_aunque_se_descarten(): void
{
    $par = new Par();
    $par->mandar(cab(1, bloque('/eco', 'POST'), Http2::FIN_CABECERAS) . datos(1, 'hola'));
    $par->mandar(cab(1, "\x40\x06x-suma\x03abc", FIN));
    igual('hola', $par->respuesta(1)['cuerpo'], 'los trailers cierran el cuerpo');
    $par->mandar(cab(3, bloque('/cabeceras') . "\xbe"));
    igual(200, $par->respuesta(3)['estado'], 'la entrada que metieron los trailers sigue en la tabla');
    corta(cab(5, bloque('/eco', 'POST'), Http2::FIN_CABECERAS) . cab(5, Hpack::codificar([[':path', '/']]), FIN), 5, Http2::PROTOCOLO, 'un pseudo-campo en los trailers', $par);
}

function prueba_h2_036_un_bloque_de_cabeceras_sin_fin(): void
{
    $par = new Par();
    $par->mandar(cab(1, bloque(), Http2::FIN_FLUJO));
    $continuacion = Http2::trama(Http2::CONTINUATION, 0, 1, str_repeat("\x40", Http2::TRAMA));
    for ($i = 0; $i < 3; $i++) {
        igual(null, adios($par->mandar($continuacion)));
    }
    igual(Http2::CALMA, adios($par->mandar($continuacion)), 'pasados los 64 KiB');
    $par = new Par(servidor_h2()->plazos(cabecera: 1, inactividad: 5));
    $par->mandar(cab(1, bloque(), Http2::FIN_FLUJO));
    for ($i = 0; $i < 3; $i++) {
        $par->mandar(Http2::trama(Http2::CONTINUATION, 0, 1, "\x40"));
        igual(null, adios($par->esperar(0.3)));
    }
    igual(Http2::CALMA, adios($par->esperar(0.2)), 'ni con goteo pasado el plazo de cabecera');
}

function prueba_h2_037_abrir_y_anular_en_bucle(): void
{
    $par = new Par(null, ajuste(4, 0));
    $rafaga = '';
    for ($i = 0; $i < Http2::ANULADOS; $i++) {
        $flujo = 2 * $i + 1;
        $rafaga .= cab($flujo, bloque()) . Http2::trama(Http2::RST_STREAM, 0, $flujo, pack('N', Http2::CANCELADO));
    }
    igual(null, adios($par->mandar($rafaga)), 'doscientos se admiten');
    igual(Http2::CALMA, adios($par->mandar(cab(401, bloque()) . Http2::trama(Http2::RST_STREAM, 0, 401, pack('N', Http2::CANCELADO)))), 'el siguiente no');
}

function prueba_h2_038_control_sin_abrir_flujos(): void
{
    $par = new Par();
    igual(null, adios($par->mandar(str_repeat(Http2::trama(Http2::PING, 0, 0, '12345678'), Http2::CONTROL - 1))));
    igual(Http2::CALMA, adios($par->mandar(Http2::trama(Http2::SETTINGS, 0, 0, '') . Http2::trama(Http2::PING, 0, 0, '12345678'))), 'mil y uno');
    $par = new Par(null, ajuste(4, 0));
    $par->mandar(cab(1, bloque('/grande')));
    igual(null, adios($par->mandar(str_repeat(ventana(0, 1) . ventana(1, 1), 2 * Http2::CONTROL))), 'el crédito con un flujo vivo no es control vacío');
    $par = new Par();
    $par->mandar(cab(1, bloque('/eco', 'POST'), Http2::FIN_CABECERAS));
    igual(Http2::CALMA, adios($par->mandar(str_repeat(datos(1, ''), Http2::VACIAS + 1))), 'ni tramas vacías sin tope');
}

function prueba_h2_039_una_lista_que_se_expande_rompe_la_conexion(): void
{
    $b = bloque() . "\x40\x03big\x7f\xa1\x1e" . str_repeat('a', 4000) . str_repeat("\xbe", 4);
    rompe(cab(1, $b), Http2::CALMA, '4 KB que se expanden a 16 KB');
}

function prueba_h2_040_no_se_manda_mas_que_la_ventana(): void
{
    $par = new Par(null, ajuste(4, 1 << 20));
    $par->mandar(cab(1, bloque('/grande')));
    igual(Http2::VENTANA, strlen($par->respuesta(1)['cuerpo']), 'la de la conexión manda aunque la del flujo sobre');
    $par->mandar(ventana(0, 10));
    igual(Http2::VENTANA + 10, strlen($par->respuesta(1)['cuerpo']));
    $par = new Par(null, ajuste(4, 10) . ajuste(5, 16384));
    $par->mandar(cab(1, bloque('/grande')) . ventana(0, 1 << 20));
    igual(10, strlen($par->respuesta(1)['cuerpo']), 'y la del flujo manda aunque la de la conexión sobre');
    foreach ($par->vistas as $t) {
        cierto(strlen($t['carga']) <= Http2::TRAMA, 'ninguna trama pasa del máximo del cliente');
    }
}

function prueba_h2_041_una_ventana_por_encima_de_2_31(): void
{
    rompe(ventana(0, 0x7fffffff), Http2::CONTROL_DE_FLUJO, 'la conexión');
    corta(cab(1, bloque()) . ventana(1, 0x7fffffff) . ventana(1, 0x7fffffff), 1, Http2::CONTROL_DE_FLUJO, 'un flujo', new Par(null, ajuste(4, 0)));
    rompe(cab(1, bloque()) . ventana(1, 0x7fffffff) . Http2::trama(Http2::SETTINGS, 0, 0, ajuste(4, 10)), Http2::CONTROL_DE_FLUJO, 'unos ajustes que la desbordan', new Par(null, ajuste(4, 0)));
    rompe(Http2::trama(Http2::SETTINGS, 0, 0, ajuste(4, 0x80000000)), Http2::CONTROL_DE_FLUJO, 'una ventana inicial imposible');
    rompe(Http2::trama(Http2::SETTINGS, 0, 0, ajuste(2, 2)), Http2::PROTOCOLO, 'ENABLE_PUSH 2');
    rompe(Http2::trama(Http2::SETTINGS, 0, 0, ajuste(5, 16383)), Http2::PROTOCOLO, 'MAX_FRAME_SIZE corto');
}

function prueba_h2_042_los_ajustes_del_cliente_no_mueven_los_topes(): void
{
    $par = new Par(null, ajuste(6, 0xffffffff) . ajuste(3, 0xffffffff) . ajuste(5, 1 << 20));
    rompe(cab(1, bloque(extra: [['x-a', str_repeat('v', 9000)], ['x-b', str_repeat('v', 9000)]])), Http2::CALMA, 'la lista sigue en 16 KiB', $par);
    $par = new Par(null, ajuste(3, 0xffffffff) . ajuste(4, 0));
    $par->mandar(implode('', array_map(fn($i) => cab(2 * $i + 1, bloque()), range(0, Http2::FLUJOS))));
    igual(Http2::RECHAZADO, corte($par->vistas, 2 * Http2::FLUJOS + 1), 'y los flujos en 128');
    rompe(Http2::trama(Http2::DATA, 0, 1, str_repeat('x', Http2::TRAMA + 1)), Http2::TAMANO, 'y la trama en 16 KiB', new Par(null, ajuste(5, 1 << 20)));
}

function prueba_h2_043_un_content_length_que_no_cuadra(): void
{
    $post = fn(string $largo) => cab(1, bloque('/eco', 'POST', [['content-length', $largo]]), Http2::FIN_CABECERAS);
    corta($post('3') . datos(1, 'hola', true), 1, Http2::PROTOCOLO, 'de más');
    corta($post('5') . datos(1, 'hola', true), 1, Http2::PROTOCOLO, 'de menos');
    corta($post('5') . datos(1, 'hol') . cab(1, Hpack::codificar([['x-a', '1']]), FIN), 1, Http2::PROTOCOLO, 'de menos con trailers');
    corta(cab(1, bloque('/eco', 'POST', [['content-length', '4']])), 1, Http2::PROTOCOLO, 'sin cuerpo que lo respalde');
    corta(cab(1, bloque('/eco', 'POST', [['content-length', 'x']]), Http2::FIN_CABECERAS), 1, Http2::PROTOCOLO, 'que no es un número');
    $par = new Par();
    $par->mandar($post('4') . datos(1, 'ho') . datos(1, 'la', true));
    igual('hola', $par->respuesta(1)['cuerpo'], 'el que cuadra sí');
}

function prueba_h2_044_un_flujo_que_depende_de_si_mismo(): void
{
    corta(cab(1, pack('NC', 1, 15) . bloque(), FIN | Http2::PRIORIDAD), 1, Http2::PROTOCOLO, 'HEADERS');
    corta(Http2::trama(Http2::PRIORITY, 0, 1, pack('NC', 1, 15)), 1, Http2::PROTOCOLO, 'PRIORITY');
    $par = new Par();
    $par->mandar(cab(1, "\x02" . pack('NC', 0, 15) . bloque() . "\0\0", FIN | Http2::PRIORIDAD | Http2::RELLENO));
    igual(200, $par->respuesta(1)['estado'], 'con relleno y prioridad bien puestos se atiende');
}

function prueba_h2_045_window_update_sobre_un_flujo_que_no_ha_existido(): void
{
    rompe(ventana(1, 1), Http2::PROTOCOLO, 'flujo 1 ocioso');
    rompe(Http2::trama(Http2::RST_STREAM, 0, 1, pack('N', 0)), Http2::PROTOCOLO, 'RST_STREAM sobre uno ocioso');
    rompe(datos(1, 'x'), Http2::PROTOCOLO, 'DATA sobre uno ocioso');
}

function prueba_h2_046_el_tope_de_flujos_cuenta_los_que_esperan_respuesta(): void
{
    $par = new Par(null, ajuste(4, 0));
    $par->mandar(implode('', array_map(fn($i) => cab(2 * $i + 1, bloque()), range(0, Http2::FLUJOS - 1))));
    igual([Http2::FLUJOS, 0], [$par->h->activos(), cuantos($par->vistas, Http2::RST_STREAM)], 'ciento veintiocho con su respuesta parada');
    $vistas = $par->mandar(cab(2 * Http2::FLUJOS + 1, bloque()));
    igual(Http2::RECHAZADO, corte($vistas, 2 * Http2::FLUJOS + 1), 'el siguiente se rechaza');
    $par->mandar(cab(2 * Http2::FLUJOS + 3, bloque("/x\xbe")));
    igual(Http2::RECHAZADO, corte($par->vistas, 2 * Http2::FLUJOS + 3), 'y su bloque se decodifica igual: HPACK no se descoloca');
    igual(null, adios($par->vistas));
}

function prueba_h2_047_cabeceras_tras_el_fin_de_flujo(): void
{
    $par = new Par(null, ajuste(4, 0));
    corta(cab(1, bloque()) . cab(1, Hpack::codificar([['x-a', '1']])), 1, Http2::FLUJO_CERRADO, 'el flujo espera su respuesta', $par);
    $par = new Par();
    $par->mandar(cab(3, bloque()));
    rompe(cab(3, bloque()), Http2::FLUJO_CERRADO, 'el flujo ya respondió', $par);
    corta(cab(1, bloque()) . datos(1, 'x'), 1, Http2::FLUJO_CERRADO, 'DATA tras el fin', new Par(null, ajuste(4, 0)));
}

function prueba_h2_048_el_goaway_se_puede_leer(): void
{
    $par = new Par();
    $par->mandar(datos(0, 'x'));
    cierto($par->h->cerrando && !$par->h->pendiente(), 'el GOAWAY salió');
    $par->h->cortada = true;
    cierto($par->h->leyendo(), 'se sigue leyendo para que el cierre no sea un RST');
    $par->h->recibir(str_repeat('basura', 100), 0.5);
    igual(false, $par->h->vencida(0.5), 'lo que llega se tira');
    igual(true, $par->h->vencida(1.0), 'y al segundo se cierra');
}

function prueba_h2_049_priority_sobre_el_flujo_0(): void
{
    rompe(Http2::trama(Http2::PRIORITY, 0, 0, pack('NC', 1, 15)), Http2::PROTOCOLO, 'PRIORITY en 0');
    rompe(Http2::trama(Http2::PRIORITY, 0, 1, 'abcd'), Http2::TAMANO, 'PRIORITY de cuatro');
    $par = new Par();
    igual([], $par->mandar(Http2::trama(Http2::PRIORITY, 0, 3, pack('NC', 0, 15))), 'sobre un flujo ocioso se lee y se descarta');
}

function prueba_h2_050_mas_de_256_campos_rompen_la_conexion(): void
{
    $galletas = fn(int $campos) => "\x82\x86\x84\x40\x06cookie\x03a=1" . str_repeat("\xbe", $campos - 4);
    $par = new Par();
    $par->mandar(cab(1, $galletas(256)));
    igual(200, $par->respuesta(1)['estado'], '256 se atienden');
    rompe(cab(1, $galletas(257)), Http2::CALMA, '257 no');
}

function prueba_h2_051_la_lista_anunciada_es_la_que_se_aplica(): void
{
    $par = new Par();
    $par->mandar(cab(1, bloque(extra: [['x-a', str_repeat('v', Http2::LISTA - 166 - 35)]])));
    igual(200, $par->respuesta(1)['estado'], 'una lista de 16 KiB justos');
    rompe(cab(1, bloque(extra: [['x-a', str_repeat('v', Http2::LISTA - 166 - 34)]])), Http2::CALMA, 'un octeto más');
}

function prueba_h2_052_ventana_a_cero_y_goteo(): void
{
    $par = new Par(servidor_h2()->plazos(espera: 1), ajuste(4, 0));
    $par->mandar(cab(1, bloque('/grande')));
    for ($i = 0; $i < 3; $i++) {
        $par->mandar(ventana(1, 1));
        $par->esperar(0.25);
    }
    igual(null, corte($par->vistas, 1), 'antes del plazo no se corta');
    igual(3, strlen($par->respuesta(1)['cuerpo']), 'y el goteo sale');
    $par->mandar(ventana(1, 1));
    igual(Http2::CANCELADO, corte($par->esperar(0.25), 1), 'un octeto por cuarto de segundo no reinicia el plazo');
    $par = new Par(servidor_h2()->plazos(espera: 1), ajuste(4, 0));
    $par->mandar(cab(1, bloque('/grande')));
    for ($i = 0; $i < 4; $i++) {
        $par->mandar(ventana(1, Http2::TRAMA) . ventana(0, Http2::TRAMA));
        $par->esperar(0.6);
    }
    igual(null, corte($par->vistas, 1), 'una trama entera dentro del plazo sí lo reinicia');
}

function prueba_h2_053_lo_que_no_pide_trabajo_no_reinicia_la_inactividad(): void
{
    $par = new Par(servidor_h2()->plazos(inactividad: 2));
    $latido = Http2::trama(Http2::PING, 0, 0, 'latido!!') . ventana(0, 1) . Http2::trama(Http2::SETTINGS, 0, 0, '') . Http2::trama(Http2::PRIORITY, 0, 3, pack('NC', 0, 15));
    for ($i = 0; $i < 7; $i++) {
        $par->mandar($latido);
        igual(null, adios($par->esperar(0.25)), "a los {$par->ahora} s");
    }
    igual(Http2::NINGUNO, adios($par->esperar(0.25)), 'a los 2 s');
    $par = new Par(servidor_h2()->plazos(inactividad: 2));
    $par->esperar(1.5);
    $par->mandar(cab(1, bloque()));
    igual(null, adios($par->esperar(1.5)), 'un HEADERS sí lo reinicia');
    $par = new Par(servidor_h2()->plazos(inactividad: 2), ajuste(4, 0));
    $par->mandar(cab(1, bloque()));
    igual(null, adios($par->esperar(5)), 'y no corre mientras haya una respuesta en marcha');
}

function prueba_h2_054_el_presupuesto_de_respuestas_en_vuelo(): void
{
    $servidor = servidor_h2();
    $servidor->respuestasEnVuelo = 1000;
    $par = new Par($servidor, ajuste(4, 0));
    $par->mandar(cab(1, bloque('/grande')));
    cierto(!$par->h->cerrando, 'una sola respuesta que pasa el presupuesto se admite');
    $par->mandar(Http2::trama(Http2::RST_STREAM, 0, 1, pack('N', Http2::CANCELADO)) . cab(3, bloque('/grande')));
    cierto(!$par->h->cerrando, 'anulada la primera, su sitio queda libre');
    igual(Http2::CALMA, adios($par->mandar(cab(5, bloque('/')))), 'con otra en vuelo no cabe ni una pequeña');
    igual([0, 0], [$par->h->activos(), $servidor->enVuelo - $par->h->ocupado()], 'y la memoria se suelta');
}

function prueba_h2_055_un_cuerpo_de_mas(): void
{
    $servidor = servidor_h2()->topes(cuerpo: 1000);
    $par = new Par($servidor);
    $vistas = $par->mandar(cab(1, bloque('/eco', 'POST', [['content-length', '1001']]), Http2::FIN_CABECERAS));
    igual([413, Http2::NINGUNO], [$par->respuesta(1)['estado'], corte($vistas, 1)], 'anunciado: 413 antes de la acción y RST NO_ERROR');
    $par->mandar(cab(3, bloque('/eco', 'POST'), Http2::FIN_CABECERAS) . datos(3, str_repeat('x', 600)));
    $vistas = $par->mandar(datos(3, str_repeat('x', 600)));
    igual([413, Http2::NINGUNO], [$par->respuesta(3)['estado'], corte($vistas, 3)], 'sin anunciar: 413 al pasarse');
    $par->mandar(str_repeat(datos(3, str_repeat('x', 16000)), 3));
    igual([], array_filter($par->vistas, fn($t) => $t['tipo'] === Http2::RST_STREAM && $t['flujo'] === 3 && unpack('N', $t['carga'])[1] !== 0), 'lo que ya venía en vuelo se descarta sin más');
    igual(1, cuantos($par->vistas, Http2::WINDOW_UPDATE, 0), 'y devuelve su ventana a la conexión');
    $par->mandar(cab(5, bloque('/eco', 'POST'), Http2::FIN_CABECERAS) . datos(5, 'hola', true));
    igual('hola', $par->respuesta(5)['cuerpo'], 'la subida siguiente tiene crédito');
}

function prueba_h2_la_peticion_llega_como_en_http1(): void
{
    $par = new Par();
    $par->mandar(cab(1, bloque('/cabeceras?a=1', extra: [['cookie', 'a=1'], ['cookie', 'b=2']])));
    igual('{"host":"x","cookie":"a=1; b=2","version":"HTTP/2","consulta":"a=1"}', $par->respuesta(1)['cuerpo']);
    $par->mandar(cab(3, bloque('/nada')) . cab(5, bloque('/', 'DELETE')) . cab(7, bloque('/', 'HEAD')));
    igual([404, 405, 200], [$par->respuesta(3)['estado'], $par->respuesta(5)['estado'], $par->respuesta(7)['estado']], 'el mismo ruteo');
    igual(['', '2'], [$par->respuesta(7)['cuerpo'], $par->respuesta(7)['campos']['content-length']], 'HEAD sin cuerpo y con su longitud');
    $par->mandar(cab(9, bloque('*', 'OPTIONS')));
    igual(200, $par->respuesta(9)['estado'], 'OPTIONS *');
    $par->mandar(cab(11, bloque('sin-barra')));
    igual(400, $par->respuesta(11)['estado'], 'un destino mal formado es 400');
}

function prueba_h2_un_cuerpo_cuenta_en_el_presupuesto_del_proceso(): void
{
    $servidor = servidor_h2()->topes(memoria: 50000);
    $par = new Par($servidor);
    $par->mandar(cab(1, bloque('/eco', 'POST'), Http2::FIN_CABECERAS) . datos(1, str_repeat('x', 16000)) . datos(1, str_repeat('x', 16000)));
    cierto($servidor->enVuelo >= 32000, 'lo recibido cuenta');
    $par->mandar(datos(1, str_repeat('x', 16000)) . datos(1, str_repeat('x', 16000)));
    igual([503, Http2::NINGUNO], [$par->respuesta(1)['estado'], corte($par->vistas, 1)], 'lo que no cabe recibe 503');
    $par->h->soltar();
    igual(0, $servidor->enVuelo, 'al cerrar se suelta todo');
}

function prueba_h2_las_respuestas_cuentan_en_el_presupuesto_del_proceso(): void
{
    $servidor = servidor_h2()->topes(memoria: 5 << 19);
    $par = new Par($servidor, ajuste(4, 0));
    $par->mandar(cab(1, bloque('/grande')) . cab(3, bloque('/grande')) . cab(5, bloque('/grande')));
    igual([200, 200, 503], [$par->respuesta(1)['estado'], $par->respuesta(3)['estado'], $par->respuesta(5)['estado']], 'la tercera ya no cabe en el proceso');
    cierto($servidor->enVuelo <= $servidor->presupuesto(), 'el proceso no pasa de su presupuesto');
    cierto(!$par->h->cerrando, 'y la conexión sigue');
    $solo = servidor_h2()->topes(memoria: 1 << 19);
    $solo->respuestasEnVuelo = 1000;
    $par = new Par($solo, ajuste(4, 0));
    $par->mandar(cab(1, bloque('/grande')));
    igual(503, $par->respuesta(1)['estado'], 'la excepción de la respuesta sola vale solo si cabe en el proceso');
}

function prueba_h2_se_cuenta_la_respuesta_entera_mientras_sale(): void
{
    $par = new Par(null, ajuste(4, 100));
    $par->mandar(cab(1, bloque('/grande')));
    igual(100, strlen($par->respuesta(1)['cuerpo']));
    cierto($par->h->ocupado() >= 1 << 20, 'lo que ocupa es la cadena entera, no lo que falta por mandar');
}

function prueba_http_las_respuestas_cuentan_en_el_presupuesto_del_proceso(): void
{
    $servidor = servidor_h2()->topes(memoria: 3 << 19);
    $lenta = new Conexion($servidor, 0.0);
    $lenta->recibir("GET /grande HTTP/1.1\r\nHost: x\r\n\r\n", 0.0);
    $lenta->escrito(1000, 0.0);
    cierto($lenta->ocupado() >= 1 << 20, 'se cuenta la respuesta entera aunque ya haya salido una parte');
    $otra = new Conexion($servidor, 0.0);
    $otra->recibir("GET /grande HTTP/1.1\r\nHost: x\r\n\r\n", 0.0);
    $salida = $otra->porcion(PHP_INT_MAX);
    cierto(str_starts_with($salida, 'HTTP/1.1 503') && str_contains($salida, "Connection: close\r\n"), "la segunda no cabe: 503 y cierre: $salida");
    cierto($servidor->enVuelo <= $servidor->presupuesto(), 'el proceso no pasa de su presupuesto');
}

function prueba_h2_038_unos_ajustes_repetidos_valen_por_el_ultimo(): void
{
    $par = new Par(null, ajuste(4, 0));
    $vistas = $par->mandar(cab(1, bloque('/grande')) . ventana(1, 0x7fffffff - 10) . Http2::trama(Http2::SETTINGS, 0, 0, ajuste(4, 1000) . ajuste(4, 0)));
    igual(null, adios($vistas), 'un valor intermedio que desbordaría no cuenta: vale el último');
    $par->mandar(ventana(0, 1 << 20));
    igual(1 << 20, strlen($par->respuesta(1)['cuerpo']), 'y la ventana del flujo es la que quedó');
}

function prueba_h2_038_los_flujos_rechazados_no_reinician_el_control_y_tienen_tope(): void
{
    $abrir = fn() => implode('', array_map(fn($i) => cab(2 * $i + 1, bloque()), range(0, Http2::FLUJOS - 1)));
    $par = new Par(null, ajuste(4, 0));
    $par->mandar($abrir());
    for ($i = 0, $flujo = 2 * Http2::FLUJOS + 1; $i < 120 && !$par->h->cerrando; $i++, $flujo += 2) {
        $par->mandar(cab($flujo, bloque()) . str_repeat(Http2::trama(Http2::PING, 0, 0, '12345678'), 10));
    }
    igual(Http2::CALMA, adios($par->vistas), 'abrir flujos que se rechazan no reinicia la cuenta de control');
    $par = new Par(null, ajuste(4, 0));
    $par->mandar($abrir());
    $rafaga = implode('', array_map(fn($i) => cab(2 * (Http2::FLUJOS + $i) + 1, bloque()), range(0, Http2::CORTES)));
    igual(Http2::CALMA, adios($par->mandar($rafaga)), 'y los rechazados cuentan contra el tope de cortes');
}

function prueba_h2_001_el_preambulo_solo_vale_al_principio_de_la_conexion(): void
{
    $c = new Conexion(servidor_h2(), 0.0);
    $c->recibir("GET / HTTP/1.1\r\nHost: x\r\n\r\n", 0.0);
    vaciar($c);
    $c->recibir(Http2::PREAMBULO, 0.0);
    igual(null, $c->relevo, 'a mitad de una conexión HTTP/1.1 no se releva');
    cierto(str_starts_with($c->porcion(100), 'HTTP/1.1 505'), 'es una petición HTTP/1.1 con una versión que no se admite');
}

function prueba_ses_010_por_http2_la_sesion_se_guarda_y_la_cookie_sale_igual(): void
{
    $servidor = servidor_h2()
        ->get('/entrar', function (Cero\Sesion $s) {
            $s->poner('usuario', 'ana');
            return 'dentro';
        })
        ->get('/quien', fn(?Cero\Sesion $s) => $s?->leer('usuario') ?? 'nadie');
    $par = new Par($servidor);
    $par->mandar(cab(1, bloque('/entrar')));
    $galleta = $par->respuesta(1)['campos']['set-cookie'] ?? '';
    igual(1, preg_match('/^(cero_sid=[0-9a-f]{64}); Path=\/; HttpOnly; SameSite=Lax$/', $galleta, $m), $galleta);
    $par->mandar(cab(3, bloque('/quien', extra: [['cookie', $m[1]]])));
    igual('ana', $par->respuesta(3)['cuerpo']);
    cierto(!isset($par->respuesta(3)['campos']['set-cookie']), 'no se reemite');
}

function prueba_h2_cada_flujo_se_observa_como_en_http1(): void
{
    $lineas = new ArrayObject();
    $metricas = new Metricas();
    $servidor = servidor_h2()->metricas($metricas)->acceso(new Acceso(fn(string $l) => $lineas->append($l)));
    $par = new Par($servidor);
    $par->mandar(cab(1, bloque('/')) . cab(3, bloque('/nada')));
    igual(2, count($lineas), 'una línea de acceso por flujo');
    cierto(str_contains($lineas[0], '"GET / HTTP/2" 200 2') && str_contains($lineas[1], '"GET /nada HTTP/2" 404'), implode(' | ', (array) $lineas));
    $expuesto = $metricas->exponer()->cuerpo;
    cierto(str_contains($expuesto, "cero_all_requests_total 2\n") && str_contains($expuesto, "cero_all_request_errors_total 1\n"), 'y sus métricas');
}

function con_memoria(string $limite, string $codigo): string
{
    $cero = var_export(dirname(__DIR__) . '/cero.php', true);
    $previo = "require $cero; use Cero\\Conexion; use Cero\\Servidor; function estado(Servidor \$s, string \$camino): string { \$c = new Conexion(\$s, 0.0); \$c->recibir(\"GET \$camino HTTP/1.1\\r\\nHost: x\\r\\n\\r\\n\", 0.0); return substr(\$c->porcion(100), 9, 3); }";
    return (string) shell_exec(escapeshellarg(PHP_BINARY) . " -d memory_limit=$limite -r " . escapeshellarg("$previo $codigo") . ' 2>&1');
}

function prueba_h2_la_memoria_que_se_suelta_vuelve_a_servir(): void
{
    $salida = con_memoria('128M', '$s = Servidor::vacio()->get("/", fn() => "ok"); $muchas = []; for ($i = 0; $i < 450000; $i++) { $muchas[] = str_repeat("a", 200) . $i; } unset($muchas); echo estado($s, "/");');
    igual('200', $salida, 'los bloques pequeños que PHP guarda tras soltarlos no dejan el servidor en 503');
}

function prueba_h2_la_respuesta_ya_construida_no_se_cuenta_dos_veces_en_el_monton(): void
{
    $salida = con_memoria('64M', '$s = Servidor::vacio()->get("/m", fn() => str_repeat("x", 30 << 20)); echo estado($s, "/m");');
    igual('200', $salida, '30 MiB con un presupuesto de 32 MiB y el montón en 31 MiB caben');
}

function prueba_h2_las_listas_de_cabeceras_cuentan_en_el_presupuesto(): void
{
    $campos = array_map(fn($j) => [sprintf('x%03d', $j), str_repeat('v', 28)], range(0, 249));
    $servidor = servidor_h2()->topes(memoria: 1 << 20);
    $par = new Par($servidor);
    $par->mandar(cab(1, bloque('/eco', 'POST', $campos), Http2::FIN_CABECERAS));
    cierto($par->h->ocupado() >= 250 * 448, 'una lista de 250 campos que espera su cuerpo ocupa lo que ocupa en PHP: ' . $par->h->ocupado());
    for ($flujo = 3; $flujo < 2 * Http2::FLUJOS && corte($par->vistas, $flujo - 2) === null; $flujo += 2) {
        $par->mandar(cab($flujo, bloque('/eco', 'POST', $campos), Http2::FIN_CABECERAS));
    }
    igual(Http2::RECHAZADO, corte($par->vistas, $flujo - 2), 'el flujo cuya lista no cabe se rechaza');
    cierto($flujo < 20 && $servidor->enVuelo <= $servidor->presupuesto(), "y el proceso no pasa de su presupuesto: $flujo flujos");
    $par->mandar(datos(1, 'hola', true));
    igual('hola', $par->respuesta(1)['cuerpo'], 'los que ya estaban siguen');
}

function prueba_h2_el_preambulo_se_ve_tambien_en_la_conexion(): void
{
    $c = new Conexion(servidor_h2(), 0.0);
    $c->recibir("GET / HTTP/1.1\r\nHost: x\r\n\r\n", 0.0);
    cierto(str_starts_with($c->porcion(100), 'HTTP/1.1 200'), 'una petición HTTP/1.1');
    igual(null, $c->relevo);
}
