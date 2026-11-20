<?php

use Cero\Cabeceras;
use Cero\Conexion;
use Cero\Cors;
use Cero\Csrf;
use Cero\Http;
use Cero\Http2;
use Cero\Limitador;
use Cero\Peticion;
use Cero\Respuesta;
use Cero\Servidor;
use Cero\Sesion;
use function Cero\token_csrf;

function solicitar(Servidor $servidor, string $verbo, string $camino, array $cabeceras = [], string $cuerpo = '', ?string $cliente = null): Respuesta
{
    $lineas = implode('', array_map(fn($c) => "$c[0]: $c[1]\r\n", $cabeceras));
    [$peticion] = Http::cabeza("$verbo $camino HTTP/1.1\r\nHost: x\r\n$lineas\r\n");
    $peticion->cuerpo = $cuerpo;
    $peticion->cliente = $cliente;
    return $servidor->responder($peticion);
}

function valor_de(Respuesta $respuesta, string $nombre): ?string
{
    foreach ($respuesta->cabeceras as [$n, $v]) {
        if (strcasecmp($n, $nombre) === 0) {
            return $v;
        }
    }
    return null;
}

function blindada(string $que, string $cabeza): void
{
    foreach (['X-Content-Type-Options: nosniff', 'X-Frame-Options: DENY', 'Referrer-Policy: ', 'Permissions-Policy: '] as $linea) {
        cierto(stripos($cabeza, "\r\n$linea") !== false, "$que lleva $linea");
    }
}

function salida_de(Servidor $servidor, string $entrada): string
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

function protegido(): Servidor
{
    return Servidor::vacio()->registro(fn() => null)
        ->get('/', fn() => 'ok')
        ->get('/falla', fn() => throw new RuntimeException('x'))
        ->get('/propia', fn() => new Respuesta(200, [['X-Frame-Options', 'SAMEORIGIN'], ['Vary', 'Accept']], 'p'));
}

function prueba_seg_001_nosniff_en_toda_respuesta_del_pipeline(): void
{
    $servidor = protegido();
    foreach ([['GET', '/', 200], ['GET', '/nada', 404], ['POST', '/', 405], ['GET', '/falla', 500], ['OPTIONS', '*', 200]] as [$verbo, $camino, $estado]) {
        $respuesta = solicitar($servidor, $verbo, $camino);
        igual($estado, $respuesta->estado, "$verbo $camino");
        igual('nosniff', valor_de($respuesta, 'X-Content-Type-Options'), "$verbo $camino");
    }
}

function prueba_seg_001_nosniff_tambien_en_los_rechazos_del_parser(): void
{
    $servidor = protegido();
    foreach ([
        'sin Host' => "GET / HTTP/1.1\r\n\r\n",
        'cuerpo de más' => "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 99999999999\r\n\r\n",
        'cabecera enorme' => "GET / HTTP/1.1\r\nHost: x\r\nX: " . str_repeat('a', 9000) . "\r\n\r\n",
        'versión rara' => "GET / HTTP/3.0\r\nHost: x\r\n\r\n",
        'expect raro' => "POST / HTTP/1.1\r\nHost: x\r\nExpect: nada\r\nContent-Length: 1\r\n\r\n",
    ] as $que => $entrada) {
        blindada($que, salida_de($servidor, $entrada));
    }
}

function prueba_seg_001_nosniff_en_el_500_de_una_respuesta_imposible(): void
{
    $servidor = Servidor::vacio()->registro(fn() => null)->get('/', fn() => new Respuesta(200, [['X-Mala', "a\nb"]]));
    $salida = salida_de($servidor, "GET / HTTP/1.1\r\nHost: x\r\n\r\n");
    cierto(str_starts_with($salida, 'HTTP/1.1 500'), 'sale 500');
    blindada('el 500', $salida);
}

function prueba_seg_001_nosniff_en_el_503_por_conexiones_y_en_el_408_por_el_socket(): void
{
    $servidor = a_mano('Cero\Servidor::vacio()->topes(conexiones: 1)->plazos(cabecera: 0.3)->get("/", fn() => "ok")->escuchar((int) $argv[1]);');
    try {
        $primera = conectar($servidor[1]);
        fwrite($primera, 'GET / HTTP/1.1');
        usleep(100000);
        blindada('el 503', hablar($servidor[1], "GET / HTTP/1.1\r\nHost: x\r\n\r\n"));
        blindada('el 408', stream_get_contents($primera));
        fclose($primera);
    } finally {
        parar($servidor);
    }
}

function prueba_seg_002_impide_el_enmarcado(): void
{
    igual('DENY', valor_de(solicitar(protegido(), 'GET', '/'), 'X-Frame-Options'));
}

function prueba_seg_003_declara_politica_de_referente(): void
{
    cierto(valor_de(solicitar(protegido(), 'GET', '/'), 'Referrer-Policy') !== null, 'lleva Referrer-Policy');
}

function prueba_seg_004_deniega_camara_microfono_y_ubicacion(): void
{
    $politica = valor_de(solicitar(protegido(), 'GET', '/'), 'Permissions-Policy') ?? '';
    foreach (['camera=()', 'microphone=()', 'geolocation=()'] as $negada) {
        cierto(str_contains($politica, $negada), "niega $negada");
    }
}

function prueba_seg_005_sin_tls_no_hay_hsts(): void
{
    $servidor = protegido();
    igual(null, valor_de(solicitar($servidor, 'GET', '/'), 'Strict-Transport-Security'));
    cierto(stripos(salida_de($servidor, "GET / HTTP/1.1\r\nHost: x\r\n\r\n"), 'strict-transport') === false, 'por la conexión tampoco');
    [$segura] = Http::cabeza("GET / HTTP/1.1\r\nHost: x\r\n\r\n");
    $segura->segura = true;
    cierto(valor_de($servidor->responder($segura), 'Strict-Transport-Security') !== null, 'con TLS sí');
}

function prueba_seg_006_sin_csp_declarada_no_se_inventa(): void
{
    igual(null, valor_de(solicitar(protegido(), 'GET', '/'), 'Content-Security-Policy'));
}

function prueba_seg_007_aflojar_el_enmarcado_y_declarar_csp_sin_tocar_el_resto(): void
{
    $servidor = protegido()->cabeceras(new Cabeceras(enmarcado: 'SAMEORIGIN', csp: "default-src 'self'"));
    $respuesta = solicitar($servidor, 'GET', '/');
    igual('SAMEORIGIN', valor_de($respuesta, 'X-Frame-Options'));
    igual("default-src 'self'", valor_de($respuesta, 'Content-Security-Policy'));
    igual('nosniff', valor_de($respuesta, 'X-Content-Type-Options'));
    cierto(valor_de($respuesta, 'Permissions-Policy') !== null, 'el resto sigue');
    igual(null, valor_de(solicitar(protegido()->cabeceras(new Cabeceras(enmarcado: null)), 'GET', '/'), 'X-Frame-Options'));
}

function prueba_seg_007_la_accion_que_fija_una_cabecera_la_conserva(): void
{
    $respuesta = solicitar(protegido(), 'GET', '/propia');
    $vistas = array_filter($respuesta->cabeceras, fn($c) => strcasecmp($c[0], 'X-Frame-Options') === 0);
    igual([['X-Frame-Options', 'SAMEORIGIN']], array_values($vistas));
    $descarga = Servidor::vacio()->get('/d', fn() => Respuesta::descarga('x', 'a.txt'));
    igual(1, count(array_filter(solicitar($descarga, 'GET', '/d')->cabeceras, fn($c) => $c[0] === 'X-Content-Type-Options')), 'un solo nosniff');
}

function con_cors(bool $credenciales = false, array|string $origenes = ['https://app.pe']): Servidor
{
    return protegido()->post('/', fn() => 'escrito')->cors(new Cors($origenes, credenciales: $credenciales));
}

function prueba_seg_008_origen_permitido_recibe_el_permiso(): void
{
    igual('https://app.pe', valor_de(solicitar(con_cors(), 'GET', '/', [['Origin', 'https://app.pe']]), 'Access-Control-Allow-Origin'));
}

function prueba_seg_009_lo_que_depende_del_origen_lleva_vary(): void
{
    foreach (['https://app.pe', 'https://malo.pe'] as $origen) {
        igual('Origin', valor_de(solicitar(con_cors(), 'GET', '/', [['Origin', $origen]]), 'Vary'), $origen);
    }
    igual('Origin', valor_de(solicitar(con_cors(), 'GET', '/'), 'Vary'), 'sin Origin la caché tampoco debe mezclar');
    igual('Accept, Origin', valor_de(solicitar(con_cors(), 'GET', '/propia', [['Origin', 'https://app.pe']]), 'Vary'), 'se suma al de la acción');
}

function prueba_seg_010_origen_ajeno_sin_permiso_pero_no_bloqueado(): void
{
    $respuesta = solicitar(con_cors(), 'POST', '/', [['Origin', 'https://malo.pe']]);
    igual([200, 'escrito'], [$respuesta->estado, $respuesta->cuerpo]);
    igual(null, valor_de($respuesta, 'Access-Control-Allow-Origin'));
}

function prueba_seg_011_sin_origin_ninguna_cabecera_cors(): void
{
    foreach (solicitar(con_cors(), 'GET', '/')->cabeceras as [$nombre]) {
        cierto(stripos($nombre, 'access-control-') !== 0, "no lleva $nombre");
    }
}

function prueba_seg_012_preflight_admitido_204_con_metodos_cabeceras_y_cache(): void
{
    $respuesta = solicitar(con_cors(), 'OPTIONS', '/', [['Origin', 'https://app.pe'], ['Access-Control-Request-Method', 'PUT'], ['Access-Control-Request-Headers', 'content-type, x-csrf-token']]);
    igual(204, $respuesta->estado);
    igual('https://app.pe', valor_de($respuesta, 'Access-Control-Allow-Origin'));
    cierto(str_contains(valor_de($respuesta, 'Access-Control-Allow-Methods') ?? '', 'PUT'), 'anuncia PUT');
    cierto(stripos(valor_de($respuesta, 'Access-Control-Allow-Headers') ?? '', 'X-CSRF-Token') !== false, 'anuncia la cabecera');
    cierto((int) valor_de($respuesta, 'Access-Control-Max-Age') > 0, 'anuncia la caché');
}

function prueba_seg_012_solo_se_admite_lo_anunciado(): void
{
    $origen = ['Origin', 'https://app.pe'];
    igual(403, solicitar(con_cors(), 'OPTIONS', '/', [$origen, ['Access-Control-Request-Method', 'TRACE']])->estado);
    igual(403, solicitar(con_cors(), 'OPTIONS', '/', [$origen, ['Access-Control-Request-Method', 'GET'], ['Access-Control-Request-Headers', 'X-Secreta']])->estado);
}

function prueba_seg_013_preflight_ajeno_403(): void
{
    $respuesta = solicitar(con_cors(), 'OPTIONS', '/', [['Origin', 'https://malo.pe'], ['Access-Control-Request-Method', 'POST']]);
    igual(403, $respuesta->estado);
    igual(null, valor_de($respuesta, 'Access-Control-Allow-Origin'));
    igual('nosniff', valor_de($respuesta, 'X-Content-Type-Options'));
}

function prueba_seg_014_comodin_sin_credenciales_responde_comodin(): void
{
    igual('*', valor_de(solicitar(con_cors(origenes: '*'), 'GET', '/', [['Origin', 'https://cualquiera.pe']]), 'Access-Control-Allow-Origin'));
}

function prueba_seg_014_con_credenciales_devuelve_el_origen_concreto(): void
{
    $respuesta = solicitar(con_cors(true), 'GET', '/', [['Origin', 'https://app.pe']]);
    igual('https://app.pe', valor_de($respuesta, 'Access-Control-Allow-Origin'));
    igual('true', valor_de($respuesta, 'Access-Control-Allow-Credentials'));
    lanza(InvalidArgumentException::class, fn() => new Cors('*', credenciales: true), 'comodín con credenciales');
}

function con_csrf(array $exentas = ['/api/publico']): Servidor
{
    $escribir = fn(Peticion $p) => "hecho {$p->verbo}";
    $servidor = Servidor::vacio()->registro(fn() => null)->csrf(new Csrf($exentas))
        ->get('/token', fn(Sesion $s) => token_csrf($s))
        ->post('/entrar', function (Sesion $s) {
            $s->rotar();
            return token_csrf($s);
        });
    foreach (['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'] as $verbo) {
        $servidor->ruta($verbo, '/api', $escribir);
    }
    foreach (['/api/publico', '/api/publico/{x}', '/api/publicoSECRETO'] as $camino) {
        $servidor->post($camino, $escribir);
    }
    return $servidor;
}

function emitido(Servidor $servidor, array $cabeceras = []): array
{
    $respuesta = solicitar($servidor, 'GET', '/token', $cabeceras);
    $galleta = valor_de($respuesta, 'Set-Cookie');
    return [$galleta === null ? null : ['Cookie', explode(';', $galleta)[0]], $respuesta->cuerpo];
}

function prueba_seg_015_metodo_seguro_pasa_sin_token(): void
{
    foreach (['GET', 'HEAD'] as $verbo) {
        igual(200, solicitar(con_csrf(), $verbo, '/api')->estado, $verbo);
    }
}

function prueba_seg_016_metodo_que_escribe_sin_token_403(): void
{
    $servidor = con_csrf();
    foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $verbo) {
        igual(403, solicitar($servidor, $verbo, '/api')->estado, $verbo);
    }
    [$cookie] = emitido($servidor);
    igual(403, solicitar($servidor, 'POST', '/api', [$cookie])->estado, 'con sesión y sin token');
}

function prueba_seg_016_el_csrf_no_tapa_el_404_ni_el_405(): void
{
    igual(404, solicitar(con_csrf(), 'POST', '/nada')->estado);
    igual(405, solicitar(con_csrf(), 'POST', '/token')->estado);
}

function prueba_seg_017_se_emite_un_token_atado_a_una_sesion(): void
{
    $servidor = con_csrf();
    [$cookie, $token] = emitido($servidor);
    cierto(preg_match('/^[A-Za-z0-9_-]{40,}$/', $token) === 1, "token con forma: $token");
    cierto($cookie !== null && str_starts_with($cookie[1], 'cero_sid='), 'y una sesión que lo ata');
    igual($token, emitido($servidor, [$cookie])[1], 'la misma sesión da el mismo token');
    [$ajena] = emitido($servidor);
    igual(403, solicitar($servidor, 'POST', '/api', [$ajena, ['X-CSRF-Token', $token]])->estado, 'con otra sesión no vale');
    igual(200, solicitar($servidor, 'POST', '/api', [$cookie, ['X-CSRF-Token', $token]])->estado, 'con la suya sí');
}

function prueba_seg_017_el_token_viaja_por_el_socket(): void
{
    $servidor = a_mano('Cero\Servidor::vacio()->csrf(new Cero\Csrf())->get("/token", fn(Cero\Sesion $s) => Cero\token_csrf($s))->post("/api", fn() => "hecho")->escuchar((int) $argv[1]);');
    try {
        $emision = hablar($servidor[1], "GET /token HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        preg_match('/\r\nSet-Cookie: ([^;]+)/i', $emision, $cookie);
        $token = substr($emision, strpos($emision, "\r\n\r\n") + 4);
        $sin = hablar($servidor[1], "POST /api HTTP/1.1\r\nHost: x\r\nCookie: $cookie[1]\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        $con = hablar($servidor[1], "POST /api HTTP/1.1\r\nHost: x\r\nCookie: $cookie[1]\r\nX-CSRF-Token: $token\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        igual(['200', '403', '200'], [substr($emision, 9, 3), substr($sin, 9, 3), substr($con, 9, 3)]);
    } finally {
        parar($servidor);
    }
}

function prueba_seg_018_token_valido_pasa(): void
{
    $servidor = con_csrf();
    [$cookie, $token] = emitido($servidor);
    $respuesta = solicitar($servidor, 'PUT', '/api', [$cookie, ['X-CSRF-Token', $token]]);
    igual([200, 'hecho PUT'], [$respuesta->estado, $respuesta->cuerpo]);
}

function prueba_seg_018_token_en_un_formulario_pasa(): void
{
    $servidor = con_csrf();
    [$cookie, $token] = emitido($servidor);
    $formulario = ['Content-Type', 'application/x-www-form-urlencoded'];
    igual(200, solicitar($servidor, 'POST', '/api', [$cookie, $formulario], "nombre=ana&_csrf=$token")->estado);
    igual(403, solicitar($servidor, 'POST', '/api', [$cookie, ['Content-Type', 'text/plain']], "_csrf=$token")->estado, 'solo en un formulario');
}

function prueba_seg_018_token_erroneo_403(): void
{
    $servidor = con_csrf();
    [$cookie, $token] = emitido($servidor);
    [, $ajeno] = emitido($servidor);
    foreach ([
        'inventado' => [$cookie, ['X-CSRF-Token', 'token-inventado']],
        'recortado' => [$cookie, ['X-CSRF-Token', substr($token, 0, -1)]],
        'de otra sesión' => [$cookie, ['X-CSRF-Token', $ajeno]],
        'sin sesión' => [['X-CSRF-Token', $token]],
        'repetido' => [$cookie, ['X-CSRF-Token', $token], ['X-CSRF-Token', $token]],
        'vacío' => [$cookie, ['X-CSRF-Token', '']],
    ] as $que => $cabeceras) {
        igual(403, solicitar($servidor, 'POST', '/api', $cabeceras)->estado, $que);
    }
}

function prueba_seg_018_se_compara_en_tiempo_constante(): void
{
    $fuente = file_get_contents(dirname(__DIR__) . '/cero/Seguridad.php');
    cierto(str_contains($fuente, 'hash_equals('), 'la comparación del token es hash_equals');
}

function prueba_seg_018_rotar_al_entrar_cambia_el_token(): void
{
    $servidor = con_csrf();
    [$cookie, $viejo] = emitido($servidor);
    $entrada = solicitar($servidor, 'POST', '/entrar', [$cookie, ['X-CSRF-Token', $viejo]]);
    igual(200, $entrada->estado);
    $nueva = ['Cookie', explode(';', valor_de($entrada, 'Set-Cookie'))[0]];
    cierto($entrada->cuerpo !== $viejo, 'el token cambia al rotar');
    igual(403, solicitar($servidor, 'POST', '/api', [$nueva, ['X-CSRF-Token', $viejo]])->estado, 'el viejo ya no vale');
    igual(200, solicitar($servidor, 'POST', '/api', [$nueva, ['X-CSRF-Token', $entrada->cuerpo]])->estado, 'el nuevo sí');
}

function prueba_seg_019_exencion_por_segmento_completo(): void
{
    foreach (['' => [con_csrf()], ' con barra final' => [con_csrf(['/api/publico/'])]] as $que => [$servidor]) {
        igual(200, solicitar($servidor, 'POST', '/api/publico')->estado, "exento$que");
        igual(200, solicitar($servidor, 'POST', '/api/publico/x')->estado, "lo de debajo$que");
        igual(403, solicitar($servidor, 'POST', '/api/publicoSECRETO')->estado, "el prefijo pelado no$que");
        igual(403, solicitar($servidor, 'POST', '/api')->estado, "el padre no$que");
    }
}

function prueba_seg_019_eximir_la_raiz_no_se_deja_construir(): void
{
    foreach ([['/'], [''], ['//'], ['/api', '/']] as $exentas) {
        lanza(InvalidArgumentException::class, fn() => new Csrf($exentas), json_encode($exentas));
    }
}

function limitado(int $cupo = 3, float $ventana = 30): Servidor
{
    return protegido()->get('/otra/{x}', fn() => 'otra')->limitador(new Limitador($cupo, $ventana));
}

function prueba_seg_021_anuncia_el_limite_y_lo_que_queda(): void
{
    $servidor = limitado();
    foreach (['2', '1', '0'] as $queda) {
        $respuesta = solicitar($servidor, 'GET', '/', cliente: '10.0.0.1');
        igual(['3', $queda], [valor_de($respuesta, 'X-RateLimit-Limit'), valor_de($respuesta, 'X-RateLimit-Remaining')]);
    }
}

function prueba_seg_020_al_alcanzar_el_limite_429_con_retry_after(): void
{
    $servidor = limitado();
    for ($i = 0; $i < 3; $i++) {
        igual(200, solicitar($servidor, 'GET', '/', cliente: '10.0.0.1')->estado);
    }
    $respuesta = solicitar($servidor, 'GET', '/', cliente: '10.0.0.1');
    igual(429, $respuesta->estado);
    igual('0', valor_de($respuesta, 'X-RateLimit-Remaining'));
    $espera = (int) valor_de($respuesta, 'Retry-After');
    cierto($espera >= 1 && $espera <= 30, "Retry-After razonable: $espera");
    igual('nosniff', valor_de($respuesta, 'X-Content-Type-Options'));
}

function prueba_seg_020_el_429_lleva_cors(): void
{
    $servidor = limitado(1)->cors(new Cors(['https://app.pe']));
    $origen = [['Origin', 'https://app.pe']];
    solicitar($servidor, 'GET', '/', $origen, cliente: '10.0.0.1');
    $respuesta = solicitar($servidor, 'GET', '/', $origen, cliente: '10.0.0.1');
    igual(429, $respuesta->estado);
    igual('https://app.pe', valor_de($respuesta, 'Access-Control-Allow-Origin'), 'el navegador puede leer el 429');
}

function prueba_seg_020_la_ventana_vuelve_a_dar_cupo(): void
{
    $servidor = limitado(1, 0.05);
    igual(200, solicitar($servidor, 'GET', '/', cliente: '10.0.0.1')->estado);
    igual(429, solicitar($servidor, 'GET', '/', cliente: '10.0.0.1')->estado);
    usleep(80000);
    igual(200, solicitar($servidor, 'GET', '/', cliente: '10.0.0.1')->estado);
}

function prueba_seg_022_cambiar_de_ruta_no_da_cupo_nuevo(): void
{
    $servidor = limitado();
    for ($i = 0; $i < 3; $i++) {
        solicitar($servidor, 'GET', '/', cliente: '10.0.0.1');
    }
    foreach (['/otra/1', '/otra/2', '/nada', '/OTRA', '//'] as $camino) {
        igual(429, solicitar($servidor, 'GET', $camino, cliente: '10.0.0.1')->estado, $camino);
    }
    igual(200, solicitar($servidor, 'GET', '/', cliente: '10.0.0.2')->estado, 'otro cliente sí');
}

function prueba_seg_022_un_bloque_ipv6_es_un_solo_cliente(): void
{
    $servidor = limitado();
    for ($i = 1; $i <= 3; $i++) {
        igual(200, solicitar($servidor, 'GET', '/', cliente: "2001:db8:1:2::$i")->estado);
    }
    igual(429, solicitar($servidor, 'GET', '/', cliente: '2001:db8:1:2:ffff:ffff:ffff:ffff')->estado, 'la misma /64');
    igual(200, solicitar($servidor, 'GET', '/', cliente: '2001:db8:1:3::1')->estado, 'otra /64');
    for ($i = 0; $i < 3; $i++) {
        solicitar($servidor, 'GET', '/', cliente: '10.0.0.9');
    }
    igual(429, solicitar($servidor, 'GET', '/', cliente: '::ffff:10.0.0.9')->estado, 'IPv4 dentro de IPv6 es la misma');
}

function prueba_seg_022_otra_conexion_del_mismo_cliente_no_da_cupo_nuevo(): void
{
    $servidor = a_mano('Cero\Servidor::vacio()->limitador(new Cero\Limitador(3, 30))->get("/otra/{x}", fn() => "ok")->escuchar((int) $argv[1]);');
    try {
        $estados = [];
        for ($i = 0; $i < 5; $i++) {
            $estados[] = substr(hablar($servidor[1], "GET /otra/$i HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n"), 9, 3);
        }
        igual(['200', '200', '200', '429', '429'], $estados);
    } finally {
        parar($servidor);
    }
}

function prueba_seg_022_las_cuentas_se_reservan_enteras_al_poner_el_limitador(): void
{
    $servidor = Servidor::vacio()->get('/', fn() => 'ok')->limitador($limitador = new Limitador(5, 30, maximo: 100));
    igual((100 + Limitador::RANURAS) * Limitador::CUENTA, $servidor->enVuelo, 'el tope entero cuenta desde el principio');
    for ($i = 0; $i < 1000; $i++) {
        solicitar($servidor, 'GET', '/', cliente: '10.1.' . intdiv($i, 256) . '.' . $i % 256);
    }
    igual(100, $limitador->cuantas(), 'no pasa del tope');
    igual((100 + Limitador::RANURAS) * Limitador::CUENTA, $servidor->enVuelo, 'y no crece');
    $servidor->limitador(null);
    igual(0, $servidor->enVuelo, 'quitarlo lo suelta');
    lanza(InvalidArgumentException::class, fn() => Servidor::vacio()->topes(memoria: 10 * Limitador::CUENTA)->limitador(new Limitador(5, 30, maximo: 100)), 'si no cabe, no arranca');
}

function prueba_seg_022_quien_no_cabe_comparte_una_cuenta_que_tambien_se_limita(): void
{
    $servidor = Servidor::vacio()->get('/', fn() => 'ok')->limitador(new Limitador(10, 30, maximo: 2));
    $admitidas = 0;
    for ($i = 0; $i < 60; $i++) {
        $admitidas += solicitar($servidor, 'GET', '/', cliente: '10.4.0.' . $i % 3)->estado === 200 ? 1 : 0;
    }
    igual(30, $admitidas, 'tres direcciones que rotan no se devuelven el cupo');
    $otras = 0;
    for ($i = 0; $i < 100; $i++) {
        $otras += solicitar($servidor, 'GET', '/', cliente: "10.4.1.$i")->estado === 200 ? 1 : 0;
    }
    igual(0, $otras, 'cien direcciones nuevas de la misma /16 tampoco: su cuenta compartida ya está llena');
}

function prueba_seg_022_quien_llena_la_tabla_no_comparte_cuenta_con_todos_los_demas(): void
{
    $servidor = Servidor::vacio()->get('/', fn() => 'ok')->limitador(new Limitador(5, 30, maximo: 100));
    for ($i = 0; $i < 2000; $i++) {
        solicitar($servidor, 'GET', '/', cliente: sprintf('2001:db8:%x:%x::1', $i & 1, $i));
    }
    igual(429, solicitar($servidor, 'GET', '/', cliente: '2001:db8:1:ffff::1')->estado, 'el atacante sigue limitado');
    $completos = 0;
    for ($c = 0; $c < 50; $c++) {
        $estados = [];
        for ($r = 0; $r < 5; $r++) {
            $estados[] = solicitar($servidor, 'GET', '/', cliente: "10.$c.0.1")->estado;
        }
        $completos += $estados === [200, 200, 200, 200, 200] ? 1 : 0;
    }
    cierto($completos >= 40, "de 50 clientes nuevos de otras redes, $completos tienen su cupo entero");
}

function prueba_seg_022_un_limitador_es_de_un_solo_servidor(): void
{
    $limitador = new Limitador(5, 30, maximo: 10);
    Servidor::vacio()->limitador($limitador);
    lanza(InvalidArgumentException::class, fn() => Servidor::vacio()->limitador($limitador), 'atarlo a otro');
}

function prueba_seg_022_el_limitador_tiene_que_caber_en_el_presupuesto_al_arrancar(): void
{
    $servidor = Servidor::vacio()->get('/', fn() => 'ok')->limitador(new Limitador(5, 30))->topes(memoria: 1 << 20);
    lanza(InvalidArgumentException::class, fn() => $servidor->validar(), 'un presupuesto menor que lo reservado');
}

function prueba_seg_022_al_pasar_la_ventana_se_vacia_y_sigue_limitando(): void
{
    $servidor = Servidor::vacio()->get('/', fn() => 'ok')->limitador($limitador = new Limitador(2, 0.05, maximo: 4));
    for ($i = 0; $i < 20; $i++) {
        solicitar($servidor, 'GET', '/', cliente: "10.3.0.$i");
    }
    usleep(80000);
    igual(200, solicitar($servidor, 'GET', '/', cliente: '10.3.1.1')->estado);
    igual(1, $limitador->cuantas());
    igual((4 + Limitador::RANURAS) * Limitador::CUENTA, $servidor->enVuelo);
    $estados = [];
    for ($i = 0; $i < 3; $i++) {
        $estados[] = solicitar($servidor, 'GET', '/', cliente: '10.3.1.1')->estado;
    }
    igual([200, 429, 429], $estados, 'tras vaciarse se sigue contando');
}

function prueba_seg_022_por_http2_la_cuota_es_del_cliente(): void
{
    $servidor = servidor_h2()->limitador(new Limitador(2, 30));
    $uno = new Par($servidor, cliente: '10.6.0.1');
    $estados = [];
    foreach ([1, 3, 5] as $flujo) {
        $uno->mandar(cab($flujo, bloque('/')));
        $estados[] = $uno->respuesta($flujo)['estado'];
    }
    igual([200, 200, 429], $estados, 'cada flujo cuenta');
    $otra = new Par($servidor, cliente: '10.6.0.1');
    $otra->mandar(cab(1, bloque('/')));
    igual(429, $otra->respuesta(1)['estado'], 'otra conexión del mismo cliente no da cupo');
    $ajeno = new Par($servidor, cliente: '10.6.0.2');
    $ajeno->mandar(cab(1, bloque('/')));
    igual(200, $ajeno->respuesta(1)['estado'], 'otro cliente sí');
}

function prueba_seg_001_por_http2_tambien_en_el_rechazo_de_un_flujo(): void
{
    $par = new Par(servidor_h2()->topes(cuerpo: 1000));
    $par->mandar(cab(1, bloque('/')));
    igual('nosniff', $par->respuesta(1)['campos']['x-content-type-options'] ?? null, 'en la respuesta');
    $par->mandar(cab(3, bloque('/eco', 'POST', [['content-length', '1001']]), Http2::FIN_CABECERAS));
    $rechazo = $par->respuesta(3);
    igual(413, $rechazo['estado']);
    igual('nosniff', $rechazo['campos']['x-content-type-options'] ?? null, 'en el 413 del flujo');
    igual('DENY', $rechazo['campos']['x-frame-options'] ?? null);
}

function prueba_seg_009_vary_no_se_repite(): void
{
    $servidor = Servidor::vacio()->get('/', fn() => new Respuesta(200, [['Vary', 'Accept, origin']], 'x'))->cors(new Cors(['https://app.pe']));
    igual('Accept, origin', valor_de(solicitar($servidor, 'GET', '/', [['Origin', 'https://app.pe']]), 'Vary'));
}

function prueba_seg_014_los_origenes_se_comprueban_al_construir(): void
{
    foreach (['https://app.pe/', 'HTTPS://App.pe', 'https://app.pe/x', 'null', 'app.pe', 'https://app.pe:x', ''] as $malo) {
        lanza(InvalidArgumentException::class, fn() => new Cors([$malo]), $malo);
    }
    new Cors(['https://app.pe', 'http://127.0.0.1:8080', 'http://[::1]:3000', '*']);
}
