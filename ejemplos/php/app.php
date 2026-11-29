<?php

require __DIR__ . '/../../php/cero.php';

use Cero\Peticion;
use function Cero\{json, servidor};

servidor()
    ->get('/', fn() => ['hola' => 'mundo'])
    ->get('/saludo/{nombre}', fn(string $nombre) => ['saludo' => "hola, $nombre"])
    ->post('/eco', fn(Peticion $p) => json($p->json()))
    ->escuchar();
