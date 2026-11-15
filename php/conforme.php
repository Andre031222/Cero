<?php

require __DIR__ . '/cero.php';

use Cero\Peticion;
use Cero\Respuesta;
use Cero\Servidor;

$eco = fn(Peticion $p) => new Respuesta(200, [['Content-Type', 'application/octet-stream']], $p->cuerpo);
$servidor = Servidor::vacio()
    ->get('/', fn() => 'ok')
    ->get('/eco', $eco)
    ->post('/eco', $eco)
    ->get('/rut/a/{x}', fn(Peticion $p) => 'x=' . $p->variable('x'))
    ->get('/falla/excepcion', fn() => throw new RuntimeException('SECRETO-7f3'));
if (isset($argv[2])) {
    $plazo = (int) $argv[2] / 1000;
    $servidor->plazos(espera: $plazo, inactividad: 2 * $plazo);
}
try {
    $servidor->validar();
} catch (InvalidArgumentException $fallo) {
    fwrite(STDERR, "cero no arranca: plazo inválido: {$fallo->getMessage()}\n");
    exit(2);
}
$puerto = (int) ($argv[1] ?? 8777);
fwrite(STDERR, "cero escucha en 127.0.0.1:$puerto\n");
$servidor->escuchar($puerto);
