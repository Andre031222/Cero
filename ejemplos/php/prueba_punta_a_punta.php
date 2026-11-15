<?php

function puerto_libre(): int
{
    $oyente = stream_socket_server('tcp://127.0.0.1:0');
    $puerto = (int) substr(strrchr(stream_socket_get_name($oyente, false), ':'), 1);
    fclose($oyente);
    return $puerto;
}

function pedir(int $puerto, string $verbo, string $camino, string $cuerpo = ''): array
{
    $s = stream_socket_client("tcp://127.0.0.1:$puerto", $e, $m, 5);
    stream_set_timeout($s, 5);
    $largo = strlen($cuerpo);
    fwrite($s, "$verbo $camino HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\nContent-Length: $largo\r\n\r\n$cuerpo");
    [$cabeza, $resto] = explode("\r\n\r\n", stream_get_contents($s), 2);
    fclose($s);
    return [(int) substr($cabeza, 9, 3), $resto];
}

$puerto = puerto_libre();
$nulo = ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'];
$proceso = proc_open([PHP_BINARY, __DIR__ . '/app.php'], [0 => ['pipe', 'r'], 1 => $nulo, 2 => $nulo], $tubos, null, ['PUERTO' => (string) $puerto]);
$limite = microtime(true) + 10;
while (($s = @stream_socket_client("tcp://127.0.0.1:$puerto", $e, $m, 0.2)) === false) {
    if (microtime(true) > $limite) {
        proc_terminate($proceso, 9);
        fwrite(STDERR, "el ejemplo no llegó a escuchar\n");
        exit(1);
    }
    usleep(50000);
}
fclose($s);

$enviado = '{"a":[1,2],"b":{"c":"ñ"},"d":{}}';
$casos = [
    'raíz' => [pedir($puerto, 'GET', '/'), [200, '{"hola":"mundo"}']],
    'saludo' => [pedir($puerto, 'GET', '/saludo/ana'), [200, '{"saludo":"hola, ana"}']],
    'eco' => [pedir($puerto, 'POST', '/eco', $enviado), [200, $enviado]],
    'eco mal formado' => [pedir($puerto, 'POST', '/eco', '{"a":'), [400, 'el cuerpo no es JSON válido']],
];
proc_terminate($proceso);
proc_close($proceso);

$fallos = 0;
foreach ($casos as $nombre => [$visto, $esperado]) {
    if ($visto === $esperado) {
        echo "  OK  $nombre\n";
    } else {
        $fallos++;
        echo "  FALLA $nombre: esperado " . json_encode($esperado, JSON_UNESCAPED_UNICODE) . ', visto ' . json_encode($visto, JSON_UNESCAPED_UNICODE) . "\n";
    }
}
exit($fallos ? 1 : 0);
