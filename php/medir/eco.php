<?php

require __DIR__ . '/../cero.php';

use Cero\Servidor;
use Cero\Socket;

Servidor::vacio()
    ->topes(memoria: 512 << 20)
    ->websocket('/', fn(Socket $s) => $s->alMensaje(fn(string $m, bool $b) => $s->enviar($m, $b)), maximo: 16 << 20, tope: 64 << 20)
    ->escuchar((int) ($argv[1] ?? 9001));
