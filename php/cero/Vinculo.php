<?php

namespace Cero;

use Attribute;
use Closure;
use InvalidArgumentException;
use JsonException;
use ReflectionClass;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionParameter;
use Throwable;

#[Attribute(Attribute::TARGET_PARAMETER)]
final class Cabecera
{
    public function __construct(public readonly string $nombre)
    {
    }
}

const ESCALARES = ['int', 'float', 'bool', 'string'];
const PROFUNDIDAD = 64;

function vincular(callable $accion, array $variables): Closure
{
    $funcion = new ReflectionFunction($accion(...));
    $parametros = $funcion->getParameters();
    if (!$parametros) {
        return $accion(...);
    }
    if (count($parametros) === 1 && !$parametros[0]->hasType() && !in_array($parametros[0]->getName(), $variables, true)) {
        return fn(Peticion $p) => $accion($p);
    }
    $fuentes = array_map(fn(ReflectionParameter $r) => fuente($r, $variables), $parametros);
    return function (Peticion $p) use ($accion, $fuentes) {
        return $accion(...array_map(fn(Closure $f) => $f($p), $fuentes));
    };
}

function fuente(ReflectionParameter $parametro, array $variables): Closure
{
    $nombre = $parametro->getName();
    $tipo = $parametro->getType();
    if ($tipo !== null && !$tipo instanceof ReflectionNamedType) {
        throw new InvalidArgumentException("el parámetro \$$nombre tiene un tipo compuesto que Cero no sabe vincular");
    }
    $clase = $tipo?->getName() ?? 'string';
    if ($clase === Peticion::class) {
        return fn(Peticion $p) => $p;
    }
    $nulo = $tipo === null || $tipo->allowsNull();
    if ($clase === Sesion::class) {
        return $nulo ? fn(Peticion $p) => $p->sesion() : fn(Peticion $p) => $p->abrirSesion();
    }
    $defecto = fn() => $parametro->isDefaultValueAvailable() ? $parametro->getDefaultValue() : ($nulo ? null : throw new Rechazo(400, "falta $nombre"));
    if ($atributo = $parametro->getAttributes(Cabecera::class)) {
        $cabecera = $atributo[0]->newInstance()->nombre;
        escalar($clase, $nombre);
        return function (Peticion $p) use ($cabecera, $clase, $nombre, $defecto) {
            $valor = $p->cabecera($cabecera);
            return $valor === null ? $defecto() : convertir($valor, $clase, $nombre);
        };
    }
    if (in_array($nombre, $variables, true)) {
        escalar($clase, $nombre);
        return fn(Peticion $p) => convertir($p->variable($nombre) ?? '', $clase, $nombre);
    }
    if (in_array($clase, ESCALARES, true)) {
        return function (Peticion $p) use ($nombre, $clase, $defecto) {
            $valor = $p->parametro($nombre);
            return $valor === null ? $defecto() : convertir($valor, $clase, $nombre);
        };
    }
    if (!class_exists($clase)) {
        throw new InvalidArgumentException("Cero no sabe de dónde sacar \$$nombre de tipo $clase");
    }
    molde($clase, []);
    return fn(Peticion $p) => objeto($p->json(), $clase, $nombre, 0);
}

function escalar(string $clase, string $nombre): void
{
    if (!in_array($clase, ESCALARES, true)) {
        throw new InvalidArgumentException("\$$nombre viene de un texto y solo puede ser int, float, bool o string, no $clase");
    }
}

function convertir(string $valor, string $clase, string $nombre): int|float|bool|string
{
    $malo = fn() => throw new Rechazo(400, "$nombre no es un $clase válido");
    return match ($clase) {
        'int' => preg_match('/^-?[0-9]{1,19}$/D', $valor) && ($n = filter_var($valor, FILTER_VALIDATE_INT)) !== false ? $n : $malo(),
        'float' => preg_match('/^-?[0-9]+(\.[0-9]+)?([eE][-+]?[0-9]+)?$/D', $valor) && is_finite((float) $valor) ? (float) $valor : $malo(),
        'bool' => match (strtolower($valor)) {
            'true', '1' => true,
            'false', '0' => false,
            default => $malo(),
        },
        default => $valor,
    };
}

function molde(string $clase, array $vistas): void
{
    if (in_array($clase, $vistas, true)) {
        return;
    }
    $constructor = (new ReflectionClass($clase))->getConstructor();
    foreach ($constructor?->getParameters() ?? [] as $campo) {
        $tipo = $campo->getType();
        if (!$tipo instanceof ReflectionNamedType) {
            throw new InvalidArgumentException("$clase::\${$campo->getName()} necesita un tipo simple para leerse del JSON");
        }
        $nombre = $tipo->getName();
        if (!in_array($nombre, [...ESCALARES, 'array'], true)) {
            if (!class_exists($nombre)) {
                throw new InvalidArgumentException("$clase::\${$campo->getName()} es de un tipo que Cero no sabe leer del JSON: $nombre");
            }
            molde($nombre, [...$vistas, $clase]);
        }
    }
}

function objeto(mixed $datos, string $clase, string $ruta, int $hondura): object
{
    if (!is_object($datos)) {
        throw new Rechazo(400, "$ruta debe ser un objeto");
    }
    if ($hondura > PROFUNDIDAD) {
        throw new Rechazo(400, 'el cuerpo está anidado demasiado hondo');
    }
    $argumentos = [];
    foreach ((new ReflectionClass($clase))->getConstructor()?->getParameters() ?? [] as $campo) {
        $nombre = $campo->getName();
        $donde = "$ruta.$nombre";
        if (!property_exists($datos, $nombre)) {
            if (!$campo->isDefaultValueAvailable()) {
                throw new Rechazo(400, "falta $donde");
            }
            continue;
        }
        $argumentos[$nombre] = valor($datos->$nombre, $campo->getType(), $donde, $hondura);
    }
    try {
        return new $clase(...$argumentos);
    } catch (Rechazo $rechazo) {
        throw $rechazo;
    } catch (Throwable) {
        throw new Rechazo(400, "$ruta no es válido");
    }
}

function valor(mixed $valor, ReflectionNamedType $tipo, string $donde, int $hondura): mixed
{
    if ($valor === null) {
        return $tipo->allowsNull() ? null : throw new Rechazo(400, "$donde no puede ser null");
    }
    return match ($tipo->getName()) {
        'int' => is_int($valor) ? $valor : throw new Rechazo(400, "$donde debe ser un entero"),
        'float' => is_int($valor) || is_float($valor) ? (float) $valor : throw new Rechazo(400, "$donde debe ser un número"),
        'bool' => is_bool($valor) ? $valor : throw new Rechazo(400, "$donde debe ser verdadero o falso"),
        'string' => is_string($valor) ? $valor : throw new Rechazo(400, "$donde debe ser texto"),
        'array' => is_array($valor) || is_object($valor) ? json_decode(json_encode($valor), true) : throw new Rechazo(400, "$donde debe ser una lista u objeto"),
        default => objeto($valor, $tipo->getName(), $donde, $hondura + 1),
    };
}

function leer_json(string $cuerpo, int $opciones = JSON_BIGINT_AS_STRING): mixed
{
    try {
        return json_decode($cuerpo, false, PROFUNDIDAD, JSON_THROW_ON_ERROR | $opciones);
    } catch (JsonException) {
        throw new Rechazo(400, 'el cuerpo no es JSON válido');
    }
}
