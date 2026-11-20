<?php

use Cero\Hpack;
use Cero\Http2;
use Cero\Servidor;

function prueba_el_banco_responde_por_el_socket(): void
{
    $servidor = conforme();
    try {
        $respuesta = hablar($servidor[1], "GET /rut/a/7 HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        cierto(str_starts_with($respuesta, 'HTTP/1.1 200 OK') && str_ends_with($respuesta, 'x=7'), $respuesta);
    } finally {
        parar($servidor);
    }
}

function prueba_cliente_que_corta_a_mitad_de_una_respuesta_grande(): void
{
    $servidor = conforme();
    try {
        $ocho = 8 * 1024 * 1024;
        $s = conectar($servidor[1]);
        fwrite($s, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: $ocho\r\n\r\n" . str_repeat('a', $ocho));
        fread($s, 1024);
        fclose($s);
        usleep(200000);
        $respuesta = hablar($servidor[1], "GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        cierto(str_starts_with($respuesta, 'HTTP/1.1 200'), 'la conexión siguiente se atiende');
        cierto(proc_get_status($servidor[0])['running'], 'el proceso sigue vivo');
    } finally {
        parar($servidor);
    }
}

function prueba_conexiones_mudas_no_bloquean_a_las_demas(): void
{
    $servidor = conforme();
    try {
        $mudas = [];
        for ($i = 0; $i < 50; $i++) {
            $mudas[] = $s = conectar($servidor[1]);
            fwrite($s, "GET / HTTP/1.1\r\nHo");
        }
        $antes = microtime(true);
        $respuesta = hablar($servidor[1], "GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        cierto(str_starts_with($respuesta, 'HTTP/1.1 200'), 'se atiende');
        cierto(microtime(true) - $antes < 1, 'sin esperar a las mudas');
        array_map('fclose', $mudas);
    } finally {
        parar($servidor);
    }
}

function prueba_cliente_que_no_lee_no_detiene_el_servidor(): void
{
    $servidor = arrancar([dirname(__DIR__) . '/conforme.php'], ['300']);
    try {
        $ocho = 8 * 1024 * 1024;
        $lento = conectar($servidor[1]);
        fwrite($lento, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: $ocho\r\n\r\n" . str_repeat('a', $ocho));
        $respuesta = hablar($servidor[1], "GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        cierto(str_starts_with($respuesta, 'HTTP/1.1 200'), 'otra conexión se atiende mientras');
        usleep(1000000);
        stream_set_timeout($lento, 2);
        $leidos = strlen(stream_get_contents($lento));
        cierto($leidos < $ocho, "pasado el plazo de escritura corta la respuesta: $leidos octetos");
    } finally {
        parar($servidor);
    }
}

function prueba_tope_de_conexiones_responde_503(): void
{
    $servidor = a_mano('Cero\Servidor::vacio()->get("/", fn() => "ok")->topes(conexiones: 2)->escuchar((int) $argv[1]);');
    try {
        usleep(300000);
        $abiertas = [conectar($servidor[1]), conectar($servidor[1])];
        usleep(300000);
        $respuesta = hablar($servidor[1], "GET / HTTP/1.1\r\nHost: x\r\n\r\n");
        cierto(str_starts_with($respuesta, 'HTTP/1.1 503'), "la tercera recibe 503: $respuesta");
        array_map('fclose', $abiertas);
    } finally {
        parar($servidor);
    }
}

function prueba_puerto_ocupado_da_un_error_claro(): void
{
    $ocupado = stream_socket_server('tcp://127.0.0.1:0');
    $puerto = (int) substr(strrchr(stream_socket_get_name($ocupado, false), ':'), 1);
    try {
        Servidor::vacio()->escuchar($puerto);
        throw new Fallo('escuchó en un puerto ocupado');
    } catch (RuntimeException $fallo) {
        cierto(str_contains($fallo->getMessage(), 'ocupado'), $fallo->getMessage());
    } finally {
        fclose($ocupado);
    }
}

function prueba_http_025_el_banco_no_arranca_con_plazo_cero_o_negativo(): void
{
    foreach (['0', '-1'] as $malo) {
        $puerto = puerto_libre();
        $nulo = ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'];
        $proceso = proc_open([PHP_BINARY, dirname(__DIR__) . '/conforme.php', (string) $puerto, $malo], [1 => $nulo, 2 => $nulo], $tubos);
        igual(2, proc_close($proceso), "con $malo");
    }
}

function prueba_sin_descriptores_el_servidor_espera_y_sigue(): void
{
    if (PHP_OS_FAMILY === 'Windows') {
        return;
    }
    $servidor = arrancar([dirname(__DIR__) . '/conforme.php'], [], ['sh', '-c', 'ulimit -n 40 && exec "$0" "$@"']);
    try {
        $muchas = [];
        for ($i = 0; $i < 60; $i++) {
            $muchas[] = conectar($servidor[1]);
        }
        usleep(500000);
        $pid = proc_get_status($servidor[0])['pid'];
        $cpu = (float) shell_exec("ps -o %cpu= -p $pid");
        array_map('fclose', $muchas);
        usleep(300000);
        $respuesta = hablar($servidor[1], "GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        cierto(str_starts_with($respuesta, 'HTTP/1.1 200'), 'al soltar descriptores vuelve a atender');
        cierto($cpu < 50, "sin descriptores no gira en vacío: $cpu % de CPU");
    } finally {
        parar($servidor);
    }
}

function prueba_un_descriptor_mas_alla_de_1024_recibe_503_sin_colgar_el_bucle(): void
{
    if (PHP_OS_FAMILY === 'Windows') {
        return;
    }
    $cero = var_export(dirname(__DIR__) . '/cero.php', true);
    $codigo = "require $cero; \$f = []; for (\$i = 0; \$i < 1000; \$i++) { \$f[] = fopen('/dev/null', 'r'); } Cero\\Servidor::vacio()->get('/', fn() => 'ok')->escuchar((int) \$argv[1]);";
    $servidor = arrancar(['-r', $codigo, '--'], [], ['sh', '-c', 'ulimit -n 2048 && exec "$0" "$@"']);
    try {
        $muchas = [];
        for ($i = 0; $i < 40; $i++) {
            $muchas[] = conectar($servidor[1]);
        }
        $respuesta = hablar($servidor[1], "GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        cierto(str_starts_with($respuesta, 'HTTP/1.1 503'), "más allá de 1024 recibe 503: $respuesta");
        usleep(500000);
        $pid = proc_get_status($servidor[0])['pid'];
        $cpu = (float) shell_exec("ps -o %cpu= -p $pid");
        cierto($cpu < 50, "el bucle no gira en vacío: $cpu % de CPU");
        array_map('fclose', $muchas);
        usleep(300000);
        $respuesta = hablar($servidor[1], "GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        cierto(str_starts_with($respuesta, 'HTTP/1.1 200'), "al soltar vuelve a atender: $respuesta");
    } finally {
        parar($servidor);
    }
}

function prueba_un_oyente_mas_alla_de_1024_no_arranca(): void
{
    if (PHP_OS_FAMILY === 'Windows') {
        return;
    }
    $cero = var_export(dirname(__DIR__) . '/cero.php', true);
    $codigo = "require $cero; \$f = []; for (\$i = 0; \$i < 1030; \$i++) { \$f[] = fopen('/dev/null', 'r'); } try { Cero\\Servidor::vacio()->escuchar(0); } catch (RuntimeException \$e) { echo \$e->getMessage(); exit(3); }";
    $salida = shell_exec('ulimit -n 2048 && ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($codigo) . '; echo " $?"');
    cierto(str_contains($salida, '1024') && str_ends_with(trim($salida), '3'), "dice por qué no arranca: $salida");
}

function leer_h2($s, int $flujo): string
{
    $octetos = '';
    $cuerpo = '';
    $limite = microtime(true) + 5;
    while (microtime(true) < $limite && ($trozo = fread($s, 65536)) !== false && !feof($s)) {
        $octetos .= $trozo;
        while (strlen($octetos) >= 9 && strlen($octetos) >= 9 + ($largo = unpack('N', "\0" . substr($octetos, 0, 3))[1])) {
            $t = unpack('Ctipo/Cbanderas/Nflujo', substr($octetos, 3, 6));
            if ($t['tipo'] === Http2::DATA && $t['flujo'] === $flujo) {
                $cuerpo .= substr($octetos, 9, $largo);
                if ($t['banderas'] & Http2::FIN_FLUJO) {
                    return $cuerpo;
                }
            }
            $octetos = substr($octetos, 9 + $largo);
        }
    }
    return "sin fin: $cuerpo";
}

function prueba_h2_por_el_socket_con_conocimiento_previo_y_con_ascenso(): void
{
    $servidor = conforme();
    try {
        $get = Hpack::codificar([[':method', 'GET'], [':scheme', 'http'], [':path', '/rut/a/7'], [':authority', 'x']]);
        $s = conectar($servidor[1]);
        fwrite($s, Http2::PREAMBULO . Http2::trama(Http2::SETTINGS, 0, 0) . Http2::trama(Http2::HEADERS, 5, 1, $get));
        igual('x=7', leer_h2($s, 1), 'conocimiento previo');
        fclose($s);
        $s = conectar($servidor[1]);
        fwrite($s, "GET /rut/a/8 HTTP/1.1\r\nHost: x\r\nConnection: Upgrade, HTTP2-Settings\r\nUpgrade: h2c\r\nHTTP2-Settings: \r\n\r\n");
        fwrite($s, Http2::PREAMBULO . Http2::trama(Http2::SETTINGS, 0, 0));
        $cabeza = fread($s, 71);
        cierto(str_starts_with($cabeza, 'HTTP/1.1 101 Switching Protocols'), $cabeza);
        igual('x=8', leer_h2($s, 1), 'ascenso');
        fclose($s);
    } finally {
        parar($servidor);
    }
}
