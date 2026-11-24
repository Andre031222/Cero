<?php

require __DIR__ . '/../cero.php';

use Cero\Eventos;
use Cero\Socket;
use function Cero\servidor;

$sala = new SplObjectStorage();
$servidor = servidor()
    ->topes(conexiones: 1000)
    ->websocket('/ws', function (Socket $s) use ($sala) {
        $sala->offsetSet($s);
        $s->alCerrar(fn() => $sala->offsetUnset($s));
    })
    ->eventos('/e', function (Eventos $e) use ($sala) {
        $sala->offsetSet($e);
        $e->alCerrar(fn() => $sala->offsetUnset($e));
    });
$servidor->get('/estado', function () use ($sala, $servidor) {
    gc_collect_cycles();
    return [count($sala), memory_get_usage(), getmypid(), $servidor->enVuelo];
});
if (isset($argv[2])) {
    $carga = str_repeat('x', (int) ($argv[3] ?? 65536));
    $servidor->cada((float) $argv[2], function () use ($sala, $carga) {
        foreach ($sala as $canal) {
            $canal instanceof Socket ? $canal->enviar($carga, true) : $canal->enviar($carga);
        }
    });
}
$servidor->escuchar((int) $argv[1]);
