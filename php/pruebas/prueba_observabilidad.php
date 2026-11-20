<?php

use Cero\Acceso;
use Cero\Conexion;
use Cero\Http;
use Cero\Metricas;
use Cero\Registro;
use Cero\Respuesta;
use Cero\Salud;
use Cero\Servidor;
use function Cero\interpolar;

const CLF = '/^(\S+) - (\S+) \[(\d{2}\/[A-Z][a-z]{2}\/\d{4}:\d{2}:\d{2}:\d{2} \+0000)\] "((?:[^"\\\\]|\\\\.)*)" (\d{3}) (\d+|-)$/';

final class Interruptor
{
    public string $estado = 'bien';
    public int $llamadas = 0;
    public ?float $plazo = null;

    public function __invoke(float $plazo): bool
    {
        $this->llamadas++;
        $this->plazo = $plazo;
        if ($this->estado === 'lanza') {
            throw new RuntimeException('jdbc://10.0.0.7:5432/interna');
        }
        return $this->estado === 'bien';
    }
}

final class Ilegible
{
    public function __toString(): string
    {
        throw new LogicException('no');
    }
}

function salud(bool $publico = false): array
{
    $bd = new Interruptor();
    $salud = (new Salud(publico: $publico, vigencia: 0.001))->comprobacion('bd', $bd)->comprobacion('disco', fn() => true);
    return [$salud, $bd];
}

function cuerpo(Respuesta $respuesta): array
{
    return json_decode($respuesta->cuerpo, true);
}

function lineas(): array
{
    $lineas = new ArrayObject();
    return [$lineas, fn(string $linea) => $lineas->append($linea)];
}

function hablarle(Servidor $servidor, string $entrada): string
{
    $c = new Conexion($servidor, 0.0);
    $c->recibir($entrada, 0.0);
    $salida = '';
    while ($c->pendiente()) {
        $porcion = $c->porcion(PHP_INT_MAX);
        $salida .= $porcion;
        $c->escrito(strlen($porcion), 0.0);
    }
    return $salida;
}

function observado(array $ignoradas = [], array $acceso = []): array
{
    [$lineas, $destino] = lineas();
    $metricas = new Metricas(ignoradas: $ignoradas);
    $servidor = Servidor::vacio()->registro(fn() => null)
        ->get('/', fn() => 'ok')
        ->get('/rut/a/{x}', fn(string $x) => "x=$x")
        ->get('/falla', fn() => throw new RuntimeException('SECRETO-7f3'))
        ->get('/vista', fn() => new Respuesta(200, [['X-Vista', "a\nb"]], 'nunca'))
        ->get('/salud/vida', fn() => 'vivo')
        ->get('/saludable', fn() => 'si')
        ->post('/eco', fn(Cero\Peticion $p) => $p->cuerpo)
        ->metricas($metricas)
        ->acceso(new Acceso($destino, ...['ignoradas' => $ignoradas, ...$acceso]));
    return [$servidor, $metricas, $lineas];
}

function pide(Servidor $servidor, string $verbo, string $destino, array $cabeceras = []): string
{
    $extra = implode('', array_map(fn($c) => "$c\r\n", $cabeceras));
    return hablarle($servidor, "$verbo $destino HTTP/1.1\r\nHost: x\r\n$extra\r\n");
}

function series(string $texto): array
{
    $muestras = [];
    foreach (explode("\n", $texto) as $linea) {
        if ($linea === '' || $linea[0] === '#') {
            continue;
        }
        cierto((bool) preg_match('/^([a-zA-Z_:][a-zA-Z0-9_:]*)(\{.*\})? (\S+)$/', $linea, $m), "línea de Prometheus: $linea");
        $muestras[$m[1] . $m[2]] = (float) $m[3];
    }
    return $muestras;
}

function prueba_obs_001_vida_responde_200_y_cuenta_el_tiempo_en_pie(): void
{
    [$salud] = salud();
    $primera = $salud->vivo();
    usleep(20000);
    $segunda = $salud->vivo();
    igual([200, 200], [$primera->estado, $segunda->estado]);
    igual('vivo', cuerpo($primera)['estado']);
    cierto(cuerpo($segunda)['activo_ms'] - cuerpo($primera)['activo_ms'] >= 15, 'el tiempo en pie avanza');
}

function prueba_obs_002_lista_responde_200_y_nombra_cada_comprobacion(): void
{
    [$salud] = salud();
    $respuesta = $salud->listo();
    igual(200, $respuesta->estado);
    igual(['estado' => 'listo', 'comprobaciones' => ['bd' => 'bien', 'disco' => 'bien']], cuerpo($respuesta));
}

function prueba_obs_003_una_comprobacion_caida_no_cambia_la_vida(): void
{
    [$salud, $bd] = salud();
    $bd->estado = 'mal';
    igual(503, $salud->listo()->estado);
    $llamadas = $bd->llamadas;
    igual(200, $salud->vivo()->estado);
    igual($llamadas, $bd->llamadas, 'la vida no corre las comprobaciones');
}

function prueba_obs_004_el_503_dice_cual_fallo_y_cuales_van(): void
{
    [$salud, $bd] = salud();
    $bd->estado = 'mal';
    $cuerpo = cuerpo($salud->listo());
    igual('no listo', $cuerpo['estado']);
    igual('bien', $cuerpo['comprobaciones']['disco']);
    cierto(str_starts_with($cuerpo['comprobaciones']['bd'], 'mal'), json_encode($cuerpo));
}

function prueba_obs_005_una_comprobacion_que_lanza_da_503_y_no_500(): void
{
    [$salud, $bd] = salud();
    $bd->estado = 'lanza';
    $respuesta = $salud->listo();
    igual(503, $respuesta->estado);
    igual('mal: RuntimeException: jdbc://10.0.0.7:5432/interna', cuerpo($respuesta)['comprobaciones']['bd']);
    $rota = (new Salud(publico: false))->comprobacion('tipo', fn() => strlen([]));
    igual(503, $rota->listo()->estado, 'un Error también es fallar');
    igual(503, (new Salud(publico: false))->comprobacion('nada', fn() => null)->listo()->estado, 'sin return está mal');
}

function prueba_obs_006_en_modo_publico_el_503_no_revela_nada(): void
{
    [$salud, $bd] = salud(publico: true);
    foreach (['mal', 'lanza'] as $estado) {
        $bd->estado = $estado;
        usleep(2000);
        $respuesta = $salud->listo();
        igual(503, $respuesta->estado);
        igual('{"estado":"no listo"}', $respuesta->cuerpo);
    }
}

function prueba_obs_006_por_defecto_la_salud_es_publica(): void
{
    $salud = (new Salud())->comprobacion('bd', fn() => throw new RuntimeException('jdbc://10.0.0.7:5432/interna'));
    igual('{"estado":"no listo"}', $salud->listo()->cuerpo);
}

function prueba_obs_007_en_modo_publico_y_en_verde_solo_dice_listo(): void
{
    [$salud] = salud(publico: true);
    $respuesta = $salud->listo();
    igual(200, $respuesta->estado);
    igual('{"estado":"listo"}', $respuesta->cuerpo);
}

function prueba_salud_cada_comprobacion_recibe_lo_que_le_queda_de_plazo(): void
{
    $bd = new Interruptor();
    (new Salud(plazo: 2))->comprobacion('bd', $bd)->listo();
    cierto($bd->plazo > 1.9 && $bd->plazo <= 2, "recibe el plazo restante: $bd->plazo");
}

function prueba_salud_la_comprobacion_que_pasa_el_plazo_cuenta_mal_y_reposa(): void
{
    $lenta = new Interruptor();
    $otra = new Interruptor();
    $salud = (new Salud(publico: false, plazo: 0.05, reposo: 0.3, vigencia: 0.001))
        ->comprobacion('lenta', function (float $plazo) use ($lenta) {
            usleep(80000);
            return $lenta($plazo);
        })
        ->comprobacion('otra', $otra);
    $primera = cuerpo($salud->listo());
    igual('no listo', $primera['estado']);
    cierto(str_contains($primera['comprobaciones']['lenta'], 'plazo'), $primera['comprobaciones']['lenta']);
    cierto(str_starts_with($primera['comprobaciones']['otra'], 'mal'), 'sin plazo restante la siguiente no corre');
    igual(0, $otra->llamadas);
    usleep(2000);
    $antes = hrtime(true);
    $segunda = cuerpo($salud->listo());
    cierto((hrtime(true) - $antes) / 1e6 < 40, 'en reposo no vuelve a bloquear el bucle');
    igual(1, $lenta->llamadas);
    igual('bien', $segunda['comprobaciones']['otra']);
    usleep(300000);
    $salud->listo();
    igual(2, $lenta->llamadas, 'pasado el reposo se vuelve a probar');
}

function prueba_salud_plazo_y_reposo_a_cero_no_se_construyen(): void
{
    lanza(InvalidArgumentException::class, fn() => new Salud(plazo: 0));
    lanza(InvalidArgumentException::class, fn() => new Salud(reposo: -1));
    lanza(InvalidArgumentException::class, fn() => new Salud(vigencia: 0));
}

function prueba_salud_las_sondas_dentro_de_la_vigencia_reciben_el_mismo_resultado(): void
{
    $bd = new Interruptor();
    $salud = (new Salud(publico: false, vigencia: 0.2))->comprobacion('bd', $bd);
    igual(200, $salud->listo()->estado);
    $bd->estado = 'mal';
    for ($i = 0; $i < 5; $i++) {
        igual(200, $salud->listo()->estado, 'dentro de la vigencia no se vuelve a probar');
    }
    igual(1, $bd->llamadas);
    usleep(220000);
    igual(503, $salud->listo()->estado);
    $bd->estado = 'bien';
    igual(503, $salud->listo()->estado, 'el fallo también se guarda');
    igual(2, $bd->llamadas);
}

function prueba_salud_una_comprobacion_lenta_no_retiene_el_bucle_en_cada_sonda(): void
{
    $salud = (new Salud(vigencia: 5))->comprobacion('lenta', function () {
        usleep(50000);
        return true;
    });
    $antes = hrtime(true);
    for ($i = 0; $i < 5; $i++) {
        $salud->listo();
    }
    $ms = (hrtime(true) - $antes) / 1e6;
    cierto($ms < 90, "cinco sondas bloquean una sola vez: $ms ms");
}

function prueba_obs_008_la_linea_lleva_nivel_origen_y_valores(): void
{
    [$lineas, $destino] = lineas();
    (new Registro($destino))->escribir('AVISO', 'pagos', 'cobro {} de {}', [42, 'ana']);
    cierto((bool) preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}\+00:00 AVISO pagos cobro 42 de ana$/', $lineas[0]), $lineas[0]);
}

function prueba_obs_009_el_nivel_filtra_debajo_y_nada_calla_todo(): void
{
    [$lineas, $destino] = lineas();
    $registro = new Registro($destino, 'AVISO');
    foreach (['TRAZA', 'DEPURA', 'INFO', 'AVISO', 'ERROR'] as $nivel) {
        $registro->escribir($nivel, 'o', $nivel);
    }
    igual(['AVISO', 'ERROR'], array_map(fn($l) => explode(' ', $l)[1], $lineas->getArrayCopy()));
    [$nada, $destino] = lineas();
    $callado = new Registro($destino, 'NADA');
    $callado->escribir('ERROR', 'o', 'x');
    igual(0, count($nada));
    lanza(InvalidArgumentException::class, fn() => new Registro($destino, 'WARN'));
    lanza(InvalidArgumentException::class, fn() => $callado->escribir('NADA', 'o', 'x'));
}

function prueba_obs_010_el_error_lleva_tipo_y_mensaje_de_la_excepcion(): void
{
    [$lineas, $destino] = lineas();
    (new Registro($destino))->escribir('ERROR', 'o', 'falló', [], new DomainException('sin saldo'));
    cierto(str_contains($lineas[0], 'ERROR o falló | DomainException: sin saldo en prueba_observabilidad.php:'), $lineas[0]);
}

function prueba_obs_010_el_servidor_registra_la_excepcion_no_controlada(): void
{
    [$lineas, $destino] = lineas();
    $servidor = Servidor::vacio()->registro(new Registro($destino))->get('/falla', fn() => throw new RuntimeException('SECRETO-7f3'));
    $salida = pide($servidor, 'GET', '/falla');
    cierto(str_starts_with($salida, 'HTTP/1.1 500') && !str_contains($salida, 'SECRETO'), $salida);
    cierto(str_contains($lineas[0], 'ERROR cero GET /falla falló | RuntimeException: SECRETO-7f3'), $lineas[0]);
}

function prueba_obs_011_valores_de_menos_conservan_el_marcador_y_de_mas_se_ignoran(): void
{
    igual('a=1 b={}', interpolar('a={} b={}', 1));
    igual('a=1', interpolar('a={}', 1, 2));
    igual('v={} y 2', interpolar('v={} y {}', '{}', 2), 'un valor con {} no se vuelve a interpolar');
}

function prueba_obs_011_interpolar_no_lanza_nunca(): void
{
    igual('<Ilegible ilegible> <stdClass> [1,"a"] null true 1.5', interpolar('{} {} {} {} {} {}', new Ilegible(), new stdClass(), [1, 'a'], null, true, 1.5));
    $ciclo = [];
    $ciclo[] = &$ciclo;
    igual('<array>', interpolar('{}', $ciclo));
    igual('<recurso>', interpolar('{}', STDERR));
}

function prueba_registro_escapa_los_controles_para_no_fabricar_lineas(): void
{
    [$lineas, $destino] = lineas();
    (new Registro($destino))->escribir('INFO', 'o', 'v={}', ["x\n2026-01-01 ERROR falso\e[31m"]);
    igual(1, count($lineas));
    cierto(str_ends_with($lineas[0], 'v=x\x0a2026-01-01 ERROR falso\x1b[31m'), $lineas[0]);
}

function prueba_registro_escapa_la_barra_c1_formato_y_utf8_roto(): void
{
    [$lineas, $destino] = lineas();
    (new Registro($destino))->escribir('INFO', 'o', 'v={}', ["a\\x0a b\u{202E}c d\u{85}e f\xffg ñ\u{200B}\u{2028}"]);
    $fin = substr($lineas[0], strpos($lineas[0], 'v='));
    igual('v=a\\\\x0a b\xe2\x80\xaec d\xc2\x85e f\xffg ñ\xe2\x80\x8b\xe2\x80\xa8', $fin);
}

function prueba_obs_012_se_registra_el_estado_que_de_verdad_sale(): void
{
    [$servidor, $metricas, $lineas] = observado();
    $salida = pide($servidor, 'GET', '/vista');
    cierto(str_starts_with($salida, 'HTTP/1.1 500'), $salida);
    preg_match(CLF, $lineas[0], $m);
    igual('500', $m[5] ?? null, $lineas[0]);
    $muestras = series($metricas->exponer()->cuerpo);
    igual(1.0, $muestras['cero_request_errors_total{ruta="/vista"}'] ?? null);
}

function prueba_obs_013_cuenta_todas_y_aparte_las_que_fallan(): void
{
    [$servidor, $metricas] = observado();
    pide($servidor, 'GET', '/');
    pide($servidor, 'GET', '/');
    pide($servidor, 'GET', '/falla');
    $muestras = series($metricas->exponer()->cuerpo);
    igual(2.0, $muestras['cero_requests_total{ruta="/"}']);
    igual(0.0, $muestras['cero_request_errors_total{ruta="/"}']);
    igual(1.0, $muestras['cero_request_errors_total{ruta="/falla"}']);
    igual(3.0, $muestras['cero_all_requests_total']);
    igual(1.0, $muestras['cero_all_request_errors_total']);
}

function prueba_obs_014_se_agrupa_por_patron_y_no_por_url(): void
{
    [$servidor, $metricas] = observado();
    foreach (['1', '2', '3'] as $x) {
        pide($servidor, 'GET', "/rut/a/$x");
    }
    $muestras = series($metricas->exponer()->cuerpo);
    igual(3.0, $muestras['cero_requests_total{ruta="/rut/a/{x}"}']);
    cierto(!isset($muestras['cero_requests_total{ruta="/rut/a/1"}']), 'sin serie por url');
}

function prueba_obs_014_lo_no_enrutado_va_a_una_sola_serie(): void
{
    [$servidor, $metricas] = observado();
    for ($i = 0; $i < 50; $i++) {
        pide($servidor, 'GET', "/no/existe/$i");
    }
    pide($servidor, 'DELETE', '/');
    pide($servidor, 'OPTIONS', '*');
    $series = array_filter(array_keys(series($metricas->exponer()->cuerpo)), fn($k) => str_starts_with($k, 'cero_requests_total'));
    igual(['cero_requests_total{ruta="(sin ruta)"}'], array_values($series));
    igual(52.0, series($metricas->exponer()->cuerpo)['cero_requests_total{ruta="(sin ruta)"}']);
}

function prueba_obs_015_latencia_por_ruta_con_percentiles(): void
{
    $metricas = new Metricas();
    for ($i = 0; $i < 19; $i++) {
        $metricas->anotar('/r', '/r', 200, 1.0);
    }
    $metricas->anotar('/r', '/r', 200, 300.0);
    $muestras = series($metricas->exponer()->cuerpo);
    igual(1.0, $muestras['cero_request_duration_ms{ruta="/r",quantile="0.5"}']);
    igual(300.0, $muestras['cero_request_duration_ms{ruta="/r",quantile="0.99"}']);
    igual(319.0, $muestras['cero_request_duration_ms_sum{ruta="/r"}']);
    igual(20.0, $muestras['cero_request_duration_ms_count{ruta="/r"}']);
}

function prueba_obs_015_la_ventana_de_percentiles_tiene_tope(): void
{
    $metricas = new Metricas();
    $metricas->anotar('/r', '/r', 200, 500.0);
    for ($i = 0; $i < 1024; $i++) {
        $metricas->anotar('/r', '/r', 200, 2.0);
    }
    $muestras = series($metricas->exponer()->cuerpo);
    igual(2.0, $muestras['cero_request_duration_ms{ruta="/r",quantile="0.99"}'], 'la más vieja salió de la ventana');
    igual(1025.0, $muestras['cero_request_duration_ms_count{ruta="/r"}']);
}

function prueba_obs_015_la_latencia_se_mide_de_verdad(): void
{
    [$servidor, $metricas] = observado();
    $servidor->get('/lento', function () {
        usleep(20000);
        return 'ok';
    });
    pide($servidor, 'GET', '/lento');
    $suma = series($metricas->exponer()->cuerpo)['cero_request_duration_ms_sum{ruta="/lento"}'];
    cierto($suma >= 19 && $suma < 1000, "mide la acción: $suma ms");
}

function prueba_obs_016_un_404_cuenta_como_error(): void
{
    [$servidor, $metricas] = observado();
    pide($servidor, 'GET', '/nada');
    igual(1.0, series($metricas->exponer()->cuerpo)['cero_request_errors_total{ruta="(sin ruta)"}']);
}

function prueba_obs_017_las_rutas_ignoradas_no_se_cuentan(): void
{
    [$servidor, $metricas] = observado(['/salud']);
    pide($servidor, 'GET', '/salud/vida');
    pide($servidor, 'GET', '/saludable');
    $muestras = series($metricas->exponer()->cuerpo);
    cierto(!isset($muestras['cero_requests_total{ruta="/salud/vida"}']), 'ignorada por segmento');
    igual(1.0, $muestras['cero_requests_total{ruta="/saludable"}'], '/saludable no es /salud');
    igual(1.0, $muestras['cero_all_requests_total']);
    lanza(InvalidArgumentException::class, fn() => new Metricas(ignoradas: ['/']));
}

function prueba_obs_018_exposicion_legible_con_total_y_detalle(): void
{
    [$servidor, $metricas] = observado();
    pide($servidor, 'GET', '/');
    $respuesta = $metricas->exponer();
    igual('text/plain; version=0.0.4; charset=utf-8', cabecera($respuesta, 'Content-Type'));
    cierto(str_contains($respuesta->cuerpo, "# TYPE cero_requests_total counter\n"), $respuesta->cuerpo);
    cierto(str_contains($respuesta->cuerpo, "# TYPE cero_request_duration_ms summary\n"), $respuesta->cuerpo);
    $muestras = series($respuesta->cuerpo);
    igual(1.0, $muestras['cero_all_requests_total']);
    igual(1.0, $muestras['cero_requests_total{ruta="/"}']);
    cierto(isset($muestras['cero_uptime_ms']), 'tiempo en pie');
}

function prueba_metricas_escapan_la_etiqueta(): void
{
    $metricas = new Metricas();
    $metricas->anotar("/a\"b\\c\nd", '/a', 200, 1.0);
    cierto(str_contains($metricas->exponer()->cuerpo, 'cero_requests_total{ruta="/a\"b\\\\c\nd"} 1'), $metricas->exponer()->cuerpo);
}

function prueba_obs_019_una_linea_por_peticion_con_verbo_ruta_y_estado(): void
{
    [$servidor, , $lineas] = observado();
    pide($servidor, 'GET', '/rut/a/7');
    pide($servidor, 'HEAD', '/');
    igual(2, count($lineas));
    cierto((bool) preg_match(CLF, $lineas[0], $m), $lineas[0]);
    igual(['GET /rut/a/7 HTTP/1.1', '200', '3'], [$m[4], $m[5], $m[6]]);
    preg_match(CLF, $lineas[1], $m);
    igual(['HEAD / HTTP/1.1', '200', '-'], [$m[4], $m[5], $m[6]], 'HEAD no manda cuerpo');
}

function prueba_obs_020_la_ruta_registrada_conserva_la_consulta(): void
{
    [$servidor, , $lineas] = observado();
    pide($servidor, 'GET', '/rut/a/7?q=1&dni=4');
    preg_match(CLF, $lineas[0], $m);
    igual('GET /rut/a/7?q=1&dni=4 HTTP/1.1', $m[4]);
}

function prueba_obs_020_sin_personales_la_consulta_y_el_usuario_no_se_guardan(): void
{
    [$servidor, , $lineas] = observado([], ['personales' => false]);
    $servidor->usar(function (Cero\Peticion $p, callable $siguiente) {
        $p->usuario = 'ana';
        return $siguiente($p);
    });
    pide($servidor, 'GET', '/rut/a/7?dni=4');
    preg_match(CLF, $lineas[0], $m);
    igual(['-', 'GET /rut/a/7 HTTP/1.1'], [$m[2], $m[4]]);
}

function prueba_obs_021_el_usuario_no_identificado_es_una_marca_explicita(): void
{
    [$servidor, , $lineas] = observado();
    pide($servidor, 'GET', '/');
    $servidor->usar(function (Cero\Peticion $p, callable $siguiente) {
        $p->usuario = 'ana maría';
        return $siguiente($p);
    });
    pide($servidor, 'GET', '/');
    preg_match(CLF, $lineas[0], $anonimo);
    preg_match(CLF, $lineas[1], $ana);
    igual('-', $anonimo[2]);
    igual('ana\x20mar\xc3\xada', $ana[2]);
}

function prueba_acceso_la_ip_del_cliente_solo_si_se_pide(): void
{
    [$servidor, , $lineas] = observado();
    $c = new Conexion($servidor, 0.0);
    $c->cliente = '10.1.2.3';
    $c->recibir("GET / HTTP/1.1\r\nHost: x\r\n\r\n", 0.0);
    igual('-', explode(' ', $lineas[0])[0], 'sin pedirla no se guarda');
    [$servidor, , $lineas] = observado([], ['cliente' => true]);
    $c = new Conexion($servidor, 0.0);
    $c->cliente = '10.1.2.3';
    $c->recibir("GET / HTTP/1.1\r\nHost: x\r\n\r\n", 0.0);
    igual('10.1.2.3', explode(' ', $lineas[0])[0]);
}

function prueba_obs_022_se_registran_los_errores_y_las_excepciones(): void
{
    [$servidor, , $lineas] = observado();
    pide($servidor, 'GET', '/falla');
    pide($servidor, 'GET', '/nada');
    hablarle($servidor, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 99999999999\r\n\r\n");
    $estados = array_map(fn($l) => preg_match(CLF, $l, $m) ? $m[5] : $l, $lineas->getArrayCopy());
    igual(['500', '404', '413'], $estados);
}

function prueba_obs_023_las_rutas_ignoradas_no_se_registran(): void
{
    [$servidor, , $lineas] = observado(['/salud']);
    pide($servidor, 'GET', '/salud/vida');
    pide($servidor, 'GET', '/saludable');
    igual(1, count($lineas));
    cierto(str_contains($lineas[0], '/saludable'), $lineas[0]);
}

function prueba_obs_022_los_rechazos_al_leer_la_cabeza_tambien_se_registran(): void
{
    [$servidor, $metricas, $lineas] = observado();
    hablarle($servidor, "GET / HTTP/1.1\r\n\r\n");
    hablarle($servidor, "GET / HTTP/1.1\r\nHost: x\r\n plegada\r\n\r\n");
    hablarle($servidor, "GET / HTTP/1.1\r\nHost: x\r\nX: " . str_repeat('a', 70000) . "\r\n\r\n");
    hablarle($servidor, "GET /\"x HTTP/9.9\r\nHost: x\r\n\r\n");
    igual(4, count($lineas));
    foreach ([400, 400, 431, 505] as $i => $estado) {
        cierto((bool) preg_match(CLF, $lineas[$i], $m), $lineas[$i]);
        igual(['-', (string) $estado], [$m[4], $m[5]], $lineas[$i]);
    }
    $muestras = series($metricas->exponer()->cuerpo);
    igual(4.0, $muestras['cero_request_errors_total{ruta="(sin ruta)"}']);
}

function prueba_obs_022_la_cabeza_que_vence_se_registra_con_408(): void
{
    [$servidor, , $lineas] = observado();
    $c = new Conexion($servidor, 0.0);
    $c->recibir("GET / HTTP/1.1\r\nHo", 0.0);
    $c->vencida(100.0);
    cierto((bool) preg_match(CLF, $lineas[0] ?? '', $m), $lineas[0] ?? 'sin línea');
    igual('408', $m[5]);
}

function prueba_acceso_y_registro_rechazan_un_destino_que_no_sirve(): void
{
    foreach ([42, [], new stdClass(), 1.5, true] as $malo) {
        lanza(InvalidArgumentException::class, fn() => new Acceso($malo), get_debug_type($malo));
        lanza(InvalidArgumentException::class, fn() => new Registro($malo), get_debug_type($malo));
    }
    $cerrado = fopen('php://memory', 'w');
    fclose($cerrado);
    lanza(InvalidArgumentException::class, fn() => new Acceso($cerrado), 'un recurso cerrado');
}

function prueba_acceso_escapa_comillas_y_controles(): void
{
    $lineas = new ArrayObject();
    $acceso = new Acceso(fn($l) => $lineas->append($l));
    [$peticion] = Http::cabeza("GET /a\"b\\c%0a HTTP/1.1\r\nHost: x\r\n\r\n");
    $acceso->anotar($peticion, 200, 0, null);
    cierto((bool) preg_match(CLF, $lineas[0], $m), $lineas[0]);
    igual('GET /a\"b\\\\c%0a HTTP/1.1', $m[4]);
}

function prueba_observar_un_destino_que_falla_no_cambia_la_respuesta(): void
{
    $roto = fn() => throw new RuntimeException('disco lleno');
    foreach (['funcion', 'cerrado'] as $caso) {
        $destino = $caso === 'funcion' ? $roto : fopen('php://memory', 'w');
        $registro = new Registro($destino);
        $acceso = new Acceso($destino);
        if ($caso === 'cerrado') {
            fclose($destino);
        }
        $servidor = Servidor::vacio()->registro($registro)->acceso($acceso)->metricas(new Metricas())
            ->get('/', fn() => 'ok')
            ->get('/falla', fn() => throw new RuntimeException('x'));
        cierto(str_starts_with(pide($servidor, 'GET', '/'), 'HTTP/1.1 200'), 'el 200 sigue siendo 200');
        $salida = pide($servidor, 'GET', '/falla');
        cierto(str_starts_with($salida, 'HTTP/1.1 500') && str_ends_with($salida, 'error interno en GET /falla'), $salida);
    }
}

function prueba_observar_un_archivo_recibe_las_lineas_al_final_de_cada_vuelta(): void
{
    $archivo = tempnam(sys_get_temp_dir(), 'cero');
    try {
        $acceso = new Acceso($archivo);
        $servidor = Servidor::vacio()->acceso($acceso)->get('/', fn() => 'ok');
        pide($servidor, 'GET', '/');
        igual('', file_get_contents($archivo), 'la vuelta todavía no terminó');
        $acceso->vaciar();
        $linea = file_get_contents($archivo);
        cierto(preg_match(CLF, rtrim($linea, "\n")) && str_ends_with($linea, "\n"), $linea);
        lanza(RuntimeException::class, fn() => new Acceso('/no/existe/acceso.log'));
    } finally {
        unlink($archivo);
    }
}

function prueba_observar_por_el_socket_salud_metricas_y_acceso(): void
{
    $archivo = tempnam(sys_get_temp_dir(), 'cero');
    putenv("CERO_CONF_ACCESO=$archivo");
    try {
        $servidor = conforme();
    } finally {
        putenv('CERO_CONF_ACCESO');
    }
    try {
        $vida = hablar($servidor[1], "GET /salud/vida HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        cierto(str_starts_with($vida, 'HTTP/1.1 200') && str_contains($vida, '"estado":"vivo"'), $vida);
        hablar($servidor[1], "POST /control/salud/uno?estado=lanza HTTP/1.1\r\nHost: x\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        $lista = hablar($servidor[1], "GET /salud/lista HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        cierto(str_starts_with($lista, 'HTTP/1.1 503') && str_contains($lista, '"dos":"bien"'), $lista);
        hablar($servidor[1], "GET /rut/a/9?k=v HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        $metricas = hablar($servidor[1], "GET /metricas HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        cierto(str_contains($metricas, 'cero_requests_total{ruta="/rut/a/{x}"} 1'), $metricas);
        $lineas = file($archivo, FILE_IGNORE_NEW_LINES);
        igual(1, count($lineas), 'salud, control y métricas se ignoran');
        cierto(str_starts_with($lineas[0], '- - - [') && str_contains($lineas[0], '"GET /rut/a/9?k=v HTTP/1.1" 200 3'), $lineas[0]);
    } finally {
        parar($servidor);
        unlink($archivo);
    }
}

function prueba_obs_la_vigencia_infinita_y_un_flujo_de_solo_lectura_se_rechazan(): void
{
    lanza(InvalidArgumentException::class, fn() => new Cero\Salud(vigencia: INF), 'vigencia infinita');
    lanza(InvalidArgumentException::class, fn() => new Cero\Salud(plazo: INF), 'plazo infinito');
    $lectura = fopen(__FILE__, 'r');
    try {
        lanza(InvalidArgumentException::class, fn() => new Cero\Acceso($lectura), 'flujo de solo lectura');
    } finally {
        fclose($lectura);
    }
}
