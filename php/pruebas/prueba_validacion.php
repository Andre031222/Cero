<?php

use Cero\Campo;
use Cero\Http;
use Cero\Peticion;
use Cero\Respuesta;
use Cero\Servidor;
use function Cero\validado;

function registro_validado(array &$recibidas): Servidor
{
    $esquema = [
        'nombre' => new Campo('string', maximo: 20),
        'edad' => new Campo('int', requerido: false, minimo: 0, maximo: 150),
        'correo' => new Campo('string', requerido: false, patron: '/^[^@\s]+@[^@\s]+$/'),
        'activo' => new Campo('bool', requerido: false),
        'peso' => new Campo('float', requerido: false, minimo: 0.5),
    ];
    return Servidor::vacio()->post('/registro', validado($esquema, function (object $datos, Peticion $p) use (&$recibidas) {
        $recibidas[] = [$p->cuerpo, $datos];
        return $datos->nombre;
    }));
}

function enviar(Servidor $servidor, mixed $cuerpo, ?string $tipo = 'application/json'): Respuesta
{
    $cuerpo = is_string($cuerpo) ? $cuerpo : json_encode($cuerpo);
    $linea = $tipo === null ? '' : "Content-Type: $tipo\r\n";
    [$peticion] = Http::cabeza("POST /registro HTTP/1.1\r\nHost: x\r\n$linea\r\n");
    $peticion->cuerpo = $cuerpo;
    return $servidor->responder($peticion);
}

function errores(Respuesta $respuesta): array
{
    igual(422, $respuesta->estado, $respuesta->cuerpo);
    cierto(in_array(['Content-Type', 'application/json'], $respuesta->cabeceras, true), 'es JSON');
    return json_decode($respuesta->cuerpo, true)['campos'];
}

function prueba_seg_027_un_cuerpo_valido_llega_sin_alterar(): void
{
    $recibidas = [];
    $crudo = '{"nombre": "Ana",  "edad": 30, "correo": "ana@x.pe", "activo": true, "peso": 61}';
    $respuesta = enviar(registro_validado($recibidas), $crudo, 'application/json; charset=utf-8');
    igual([200, 'Ana'], [$respuesta->estado, $respuesta->cuerpo]);
    igual($crudo, $recibidas[0][0], 'el cuerpo crudo no cambia');
    igual(['nombre' => 'Ana', 'edad' => 30, 'correo' => 'ana@x.pe', 'activo' => true, 'peso' => 61], (array) $recibidas[0][1]);
}

function prueba_seg_027_los_opcionales_pueden_faltar(): void
{
    $recibidas = [];
    igual(200, enviar(registro_validado($recibidas), ['nombre' => 'Ana'])->estado);
    igual(['nombre' => 'Ana'], (array) $recibidas[0][1]);
}

function prueba_seg_028_invalido_es_422_y_dice_que_campo_y_por_que(): void
{
    $recibidas = [];
    igual(['nombre' => 'es obligatorio'], errores(enviar(registro_validado($recibidas), ['nombre' => '  '])));
    igual([], $recibidas, 'la acción no corre');
}

function prueba_seg_028_detalla_todos_los_campos_que_fallan(): void
{
    $recibidas = [];
    igual([
        'nombre' => 'es obligatorio',
        'edad' => 'debe ser al menos 0',
        'correo' => 'no tiene el formato esperado',
        'activo' => 'debe ser verdadero o falso',
        'peso' => 'debe ser al menos 0.5',
        'rol' => 'no se admite',
    ], errores(enviar(registro_validado($recibidas), ['edad' => -1, 'correo' => 'sin-arroba', 'activo' => 'si', 'peso' => 0.1, 'rol' => 'admin'])));
}

function prueba_seg_028_los_tipos_no_se_confunden(): void
{
    $recibidas = [];
    $servidor = registro_validado($recibidas);
    igual(['edad' => 'debe ser un entero'], errores(enviar($servidor, ['nombre' => 'Ana', 'edad' => true])));
    igual(['edad' => 'debe ser un entero'], errores(enviar($servidor, ['nombre' => 'Ana', 'edad' => 1.5])));
    igual(['edad' => 'debe ser un entero'], errores(enviar($servidor, '{"nombre": "Ana", "edad": 1' . str_repeat('0', 40) . '}')));
    igual(['edad' => 'debe ser un entero'], errores(enviar($servidor, ['nombre' => 'Ana', 'edad' => '30'])));
    igual(['nombre' => 'debe ser texto'], errores(enviar($servidor, ['nombre' => 7])));
    igual(['nombre' => 'debe tener como mucho 20 caracteres'], errores(enviar($servidor, ['nombre' => str_repeat('a', 21)])));
    igual(200, enviar($servidor, ['nombre' => str_repeat('ñ', 20)])->estado, 'se cuentan caracteres, no octetos');
    igual(['peso' => 'debe ser un número'], errores(enviar($servidor, ['nombre' => 'Ana', 'peso' => '1'])));
    igual(['nombre' => 'debe ser texto'], errores(enviar($servidor, '{"nombre": 1' . str_repeat('0', 40) . '}')), 'un número grande es un número');
    igual(['peso' => 'debe ser un número'], errores(enviar($servidor, '{"nombre": "Ana", "peso": 1e400}')), 'un número infinito no lo es');
    igual(200, enviar($servidor, '{"nombre": "Ana", "peso": 1' . str_repeat('0', 40) . '}')->estado, 'un entero grande es un número');
}

function prueba_seg_028_un_json_que_no_es_objeto_es_422(): void
{
    $recibidas = [];
    $respuesta = enviar(registro_validado($recibidas), [1, 2]);
    igual(422, $respuesta->estado);
    cierto(str_contains(json_decode($respuesta->cuerpo)->error, 'objeto'), 'dice que espera un objeto');
    igual('{}', json_encode(json_decode($respuesta->cuerpo)->campos));
}

function prueba_seg_028_lo_que_no_se_entiende_es_400_y_no_422(): void
{
    $recibidas = [];
    $servidor = registro_validado($recibidas);
    foreach (['{', "\xff\xfe", '{"nombre": NaN}', str_repeat('[', 100000), ''] as $crudo) {
        igual(400, enviar($servidor, $crudo)->estado, substr($crudo, 0, 10));
    }
    igual(415, enviar($servidor, ['nombre' => 'Ana'], 'text/plain')->estado, 'sin tipo JSON');
    igual(415, enviar($servidor, ['nombre' => 'Ana'], null)->estado, 'sin tipo');
    igual([], $recibidas);
}

function prueba_seg_028_un_esquema_mal_hecho_falla_al_construirlo(): void
{
    lanza(InvalidArgumentException::class, fn() => new Campo('fecha'), 'tipo desconocido');
    lanza(InvalidArgumentException::class, fn() => new Campo('string', patron: '/sin cerrar'), 'patrón roto');
}
