<?php

require __DIR__ . '/../../php/cero.php';

use Cero\Peticion;
use function Cero\{json, servidor};

servidor()
    ->get('/', fn() => ['hola' => 'mundo'])
    ->get('/saludo/{nombre}', fn(Peticion $p) => ['saludo' => 'hola, ' . $p->variable('nombre')])
    ->post('/eco', fn(Peticion $p) => json($p->json()))
    ->escuchar((int) (getenv('PUERTO') ?: 8080));
