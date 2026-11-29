<?php


function certificados(): string
{
    static $carpeta = null;
    if ($carpeta === null) {
        $carpeta = sys_get_temp_dir() . '/cero-tls-' . getmypid();
        @mkdir($carpeta, 0700);
        $curva = '-newkey ec -pkeyopt ec_paramgen_curve:P-256 -days 2';
        $pares = ['uno' => $curva, 'dos' => $curva, 'debil' => '-newkey rsa:1024 -days 2', 'vencido' => '-newkey ec -pkeyopt ec_paramgen_curve:P-256 -not_before 20200101000000Z -not_after 20200102000000Z'];
        foreach ($pares as $nombre => $opciones) {
            exec("openssl req -x509 $opciones -nodes -subj /CN=$nombre"
                . ' -keyout ' . escapeshellarg("$carpeta/$nombre.key") . ' -out ' . escapeshellarg("$carpeta/$nombre.crt") . ' 2>/dev/null', $salida, $estado);
            igual(0, $estado, 'openssl req genera el certificado de prueba');
        }
        register_shutdown_function(function () use ($carpeta) {
            array_map('unlink', glob("$carpeta/*"));
            rmdir($carpeta);
        });
    }
    return $carpeta;
}

function servidor_tls(string $ajustes = ''): array
{
    $carpeta = certificados();
    copy("$carpeta/uno.crt", "$carpeta/vivo.crt");
    copy("$carpeta/uno.key", "$carpeta/vivo.key");
    $certificado = var_export("$carpeta/vivo.crt", true);
    $clave = var_export("$carpeta/vivo.key", true);
    return a_mano("Cero\servidor()->registro(fn() => null)->tls($certificado, $clave)$ajustes"
        . '->get("/", fn() => "hola")'
        . '->get("/version", fn(Cero\Peticion $p) => $p->version)'
        . '->get("/sesion", function (Cero\Peticion $p) { $p->abrirSesion()->poner("a", "b"); return "ok"; })'
        . '->get("/grande", fn() => str_repeat("x", 4 << 20))'
        . '->escuchar((int) $argv[1]);');
}

function cliente_tls(int $puerto, array $ssl = [])
{
    $contexto = stream_context_create(['ssl' => [...['verify_peer' => false, 'verify_peer_name' => false, 'capture_peer_cert' => true], ...$ssl]]);
    $s = @stream_socket_client("tls://127.0.0.1:$puerto", $e, $m, 5, STREAM_CLIENT_CONNECT, $contexto);
    if ($s !== false) {
        stream_set_timeout($s, 5);
    }
    return $s;
}

function hablar_tls(int $puerto, string $peticion): string
{
    $s = cliente_tls($puerto);
    cierto($s !== false, 'el saludo TLS termina');
    fwrite($s, $peticion);
    $respuesta = stream_get_contents($s);
    fclose($s);
    return $respuesta;
}

function curl_tls(string $opciones): string
{
    return (string) shell_exec("curl -sk --max-time 10 $opciones 2>&1");
}

function cerrada_antes_de($s, float $segundos): bool
{
    stream_set_timeout($s, (int) ceil($segundos) + 1);
    $inicio = microtime(true);
    $leido = @fread($s, 1024);
    return ($leido === '' || $leido === false) && microtime(true) - $inicio < $segundos;
}

function prueba_tls_https_por_el_mismo_bucle_y_ses_009_seg_005_marca_la_conexion_segura(): void
{
    $servidor = servidor_tls();
    try {
        $respuesta = hablar_tls($servidor[1], "GET /sesion HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        cierto(str_starts_with($respuesta, 'HTTP/1.1 200'), 'responde por TLS');
        cierto(preg_match('/\r\nSet-Cookie: [^\r]*; Secure\r\n/i', $respuesta) === 1, 'la cookie de sesión sale Secure');
        cierto(stripos($respuesta, "\r\nStrict-Transport-Security: max-age=") !== false, 'y sale HSTS');
    } finally {
        parar($servidor);
    }
}

function prueba_tls_solo_desde_tls_12(): void
{
    $servidor = servidor_tls();
    try {
        $s = cliente_tls($servidor[1]);
        $protocolo = stream_get_meta_data($s)['crypto']['protocol'];
        fclose($s);
        cierto(in_array($protocolo, ['TLSv1.2', 'TLSv1.3'], true), "negocia $protocolo");
        $doce = cliente_tls($servidor[1], ['crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT]);
        cierto($doce !== false, 'un cliente de TLS 1.2 entra');
        fclose($doce);
        foreach (['-tls1', '-tls1_1'] as $version) {
            $viejo = (string) shell_exec("openssl s_client $version -cipher DEFAULT:@SECLEVEL=0 -connect 127.0.0.1:{$servidor[1]} < /dev/null 2>&1");
            cierto(str_contains($viejo, 'alert protocol version'), "openssl s_client $version: el servidor lo rechaza por la versión");
        }
    } finally {
        parar($servidor);
    }
}

function prueba_tls_alpn_lleva_a_http2_o_a_http11(): void
{
    $servidor = servidor_tls();
    try {
        $url = "https://127.0.0.1:{$servidor[1]}/version";
        igual('HTTP/2 2', curl_tls("--http2 -w ' %{http_version}' $url"), 'h2 por ALPN');
        igual('HTTP/1.1 1.1', curl_tls("--http1.1 -w ' %{http_version}' $url"), 'http/1.1 por ALPN');
        $h2 = cliente_tls($servidor[1], ['alpn_protocols' => 'h2']);
        igual('h2', stream_get_meta_data($h2)['crypto']['alpn_protocol'] ?? null, 'el servidor elige h2');
        fclose($h2);
        $sin = hablar_tls($servidor[1], "GET /version HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        cierto(str_ends_with($sin, 'HTTP/1.1'), 'sin ALPN, HTTP/1.1');
    } finally {
        parar($servidor);
    }
}

function prueba_tls_h2_059_sin_upgrade_h2c_ni_conocimiento_previo(): void
{
    $servidor = servidor_tls();
    try {
        $respuesta = hablar_tls($servidor[1], "GET /version HTTP/1.1\r\nHost: x\r\nConnection: Upgrade, HTTP2-Settings, close\r\nUpgrade: h2c\r\nHTTP2-Settings: AAMAAABk\r\n\r\n");
        cierto(str_starts_with($respuesta, 'HTTP/1.1 200') && str_ends_with($respuesta, 'HTTP/1.1'), 'Upgrade: h2c se ignora sobre TLS');
        $previo = hablar_tls($servidor[1], "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n");
        cierto(str_starts_with($previo, 'HTTP/1.1 '), 'el preámbulo sin ALPN h2 es una petición HTTP/1.1 más');
    } finally {
        parar($servidor);
    }
}

function prueba_tls_respuestas_grandes_y_peticiones_seguidas(): void
{
    $servidor = servidor_tls();
    try {
        $url = "https://127.0.0.1:{$servidor[1]}/grande";
        igual((string) (4 << 20), curl_tls("--http1.1 -o /dev/null -w '%{size_download}' $url"), 'HTTP/1.1');
        igual((string) (4 << 20), curl_tls("--http2 -o /dev/null -w '%{size_download}' $url"), 'h2');
        $dos = hablar_tls($servidor[1], "GET / HTTP/1.1\r\nHost: x\r\n\r\nGET /version HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        igual(2, substr_count($dos, 'HTTP/1.1 200'), 'dos peticiones en un mismo registro TLS');
    } finally {
        parar($servidor);
    }
}

function prueba_tls_un_registro_partido_en_dos_paquetes_no_es_un_cierre(): void
{
    $partido = <<<'PY'
        import socket, ssl, sys, time
        c = ssl.create_default_context()
        c.check_hostname, c.verify_mode = False, ssl.CERT_NONE
        s = socket.create_connection(('127.0.0.1', int(sys.argv[1])), timeout=5)
        entrada, salida = ssl.MemoryBIO(), ssl.MemoryBIO()
        t = c.wrap_bio(entrada, salida)
        while True:
            try:
                t.do_handshake()
                break
            except ssl.SSLWantReadError:
                s.sendall(salida.read())
                entrada.write(s.recv(65536))
        t.write(b'GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n')
        registro = salida.read()
        s.sendall(registro[:-10])
        time.sleep(0.3)
        s.sendall(registro[-10:])
        datos = b''
        while trozo := s.recv(65536):
            entrada.write(trozo)
            try:
                datos += t.read(65536)
            except ssl.SSLError:
                pass
        print(datos.decode())
        PY;
    $servidor = servidor_tls();
    try {
        $respuesta = (string) shell_exec('python3 -I -c ' . escapeshellarg($partido) . " {$servidor[1]} 2>&1");
        cierto(str_starts_with($respuesta, 'HTTP/1.1 200'), "responde: $respuesta");
    } finally {
        parar($servidor);
    }
}

function prueba_tls_http_en_claro_al_puerto_tls_se_cierra(): void
{
    $servidor = servidor_tls();
    try {
        $s = conectar($servidor[1]);
        fwrite($s, "GET / HTTP/1.1\r\nHost: x\r\n\r\n");
        cierto(cerrada_antes_de($s, 2), 'se cierra sin esperar al plazo');
        fclose($s);
        cierto(str_ends_with(hablar_tls($servidor[1], "GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n"), 'hola'), 'y el servidor sigue');
    } finally {
        parar($servidor);
    }
}

function prueba_tls_el_saludo_tiene_plazo_y_cuenta_en_el_tope(): void
{
    $servidor = servidor_tls('->plazos(cabecera: 2)->topes(conexiones: 2)');
    try {
        usleep(300000);
        $muda = conectar($servidor[1]);
        $lenta = conectar($servidor[1]);
        fwrite($lenta, "\x16\x03\x01");
        usleep(300000);
        igual(false, cliente_tls($servidor[1]), 'dos saludos a medias llenan el tope');
        for ($i = 0; $i < 3; $i++) {
            usleep(200000);
            @fwrite($lenta, "\x00");
        }
        cierto(cerrada_antes_de($muda, 3), 'el que no saluda se cierra al plazo');
        cierto(cerrada_antes_de($lenta, 3), 'el que saluda octeto a octeto, también');
        fclose($muda);
        fclose($lenta);
        cierto(str_ends_with(hablar_tls($servidor[1], "GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n"), 'hola'), 'y deja sitio');
    } finally {
        parar($servidor);
    }
}

function prueba_tls_el_certificado_se_cambia_sin_reiniciar(): void
{
    $servidor = servidor_tls();
    $nombre = function () use ($servidor) {
        $s = cliente_tls($servidor[1]);
        $certificado = stream_context_get_params($s)['options']['ssl']['peer_certificate'];
        fclose($s);
        return openssl_x509_parse($certificado)['subject']['CN'];
    };
    try {
        igual('uno', $nombre(), 'arranca con el primero');
        $carpeta = certificados();
        copy("$carpeta/dos.key", "$carpeta/nuevo.key");
        copy("$carpeta/dos.crt", "$carpeta/nuevo.crt");
        rename("$carpeta/nuevo.key", "$carpeta/vivo.key");
        rename("$carpeta/nuevo.crt", "$carpeta/vivo.crt");
        igual('dos', $nombre(), 'la conexión siguiente ya lleva el nuevo');
    } finally {
        parar($servidor);
    }
}

function prueba_tls_un_certificado_malo_no_arranca(): void
{
    $carpeta = certificados();
    $con = fn(string $certificado, string $clave) => fn() => callado()->tls("$carpeta/$certificado", "$carpeta/$clave")->validar();
    file_put_contents("$carpeta/basura.pem", "no es un certificado\n");
    $casos = [
        'no existe' => ['falta.crt', 'uno.key', 'falta.crt'],
        'no es PEM' => ['basura.pem', 'uno.key', 'basura.pem'],
        'la clave no es' => ['uno.crt', 'basura.pem', 'basura.pem'],
        'no son pareja' => ['uno.crt', 'dos.key', 'no corresponde'],
        'clave débil' => ['debil.crt', 'debil.key', 'RSA de 1024 bits'],
        'vencido' => ['vencido.crt', 'vencido.key', 'venció el 2020-01-02'],
    ];
    foreach ($casos as $que => [$certificado, $clave, $mensaje]) {
        try {
            $con($certificado, $clave)();
            throw new Fallo("$que: arrancó");
        } catch (InvalidArgumentException $fallo) {
            cierto(str_contains($fallo->getMessage(), $mensaje), "$que: {$fallo->getMessage()}");
        }
    }
    $con('uno.crt', 'uno.key')();
}

function prueba_tls_la_primera_peticion_cuenta_el_plazo_desde_que_se_acepta(): void
{
    $servidor = servidor_tls('->plazos(cabecera: 1)');
    try {
        $inicio = microtime(true);
        $s = conectar($servidor[1]);
        usleep(700000);
        stream_context_set_options($s, ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'alpn_protocols' => 'http/1.1']]);
        stream_set_blocking($s, true);
        cierto(stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT), 'saluda a los 0,7 s');
        fwrite($s, "GET / HTTP/1.1\r\nHost: x\r\n");
        $respuesta = stream_get_contents($s);
        $tardo = microtime(true) - $inicio;
        cierto(str_starts_with($respuesta, 'HTTP/1.1 408'), "una cabecera a medias recibe 408: $respuesta");
        cierto($tardo < 1.5, "el plazo de la cabecera sigue al del saludo: cerró a los $tardo s");
    } finally {
        parar($servidor);
    }
}

function prueba_tls_una_clave_que_otros_pueden_leer_se_avisa(): void
{
    $registro = certificados() . '/registro.log';
    $servidor = servidor_tls('->registro(new Cero\\Registro(' . var_export($registro, true) . '))');
    try {
        cierto(str_contains((string) @file_get_contents($registro), 'AVISO cero la clave'), 'con permisos de lectura para otros se avisa');
    } finally {
        parar($servidor);
    }
}

function prueba_tls_websocket_por_wss(): void
{
    $servidor = servidor_tls('->websocket("/ws", fn(Cero\\Socket $s) => $s->alMensaje(fn(string $m) => $s->enviar("eco:" . $m)))');
    try {
        $s = cliente_tls($servidor[1]);
        ws_cliente($servidor[1], '/ws', $s);
        fwrite($s, ws_marco(1, 'hola'));
        igual('eco:hola', ws_leer($s)[0]['carga'] ?? null, 'el eco va y vuelve cifrado');
        fclose($s);
        $origen = function (string $origen) use ($servidor) {
            $s = cliente_tls($servidor[1]);
            fwrite($s, ws_pedido(["Origin: $origen"]));
            $linea = (string) fgets($s);
            fclose($s);
            return substr($linea, 9, 3);
        };
        igual('101', $origen('https://x'), 'por TLS el mismo origen es https');
        igual('403', $origen('http://x'), 'y uno http es otro origen');
    } finally {
        parar($servidor);
    }
}
