<?php

namespace Cero;

use Closure;
use InvalidArgumentException;

const TIPOS = ['string' => 'texto', 'int' => 'un entero', 'float' => 'un número', 'bool' => 'verdadero o falso'];

final class Campo
{
    public function __construct(
        public readonly string $tipo = 'string',
        public readonly bool $requerido = true,
        public readonly int|float|null $minimo = null,
        public readonly int|float|null $maximo = null,
        public readonly ?string $patron = null,
    ) {
        if (!isset(TIPOS[$tipo])) {
            throw new InvalidArgumentException('un campo es ' . implode(', ', array_keys(TIPOS)) . ", no $tipo");
        }
        if ($patron !== null && @preg_match($patron, '') === false) {
            throw new InvalidArgumentException("el patrón $patron no es una expresión regular válida");
        }
    }

    public function motivo(mixed $valor): ?string
    {
        if ($valor === null || ($this->tipo === 'string' && is_string($valor) && trim($valor) === '')) {
            return $this->requerido ? 'es obligatorio' : null;
        }
        $es = match ($this->tipo) {
            'string' => is_string($valor),
            'int' => is_int($valor),
            'float' => is_int($valor) || (is_float($valor) && is_finite($valor)),
            'bool' => is_bool($valor),
        };
        if (!$es) {
            return 'debe ser ' . TIPOS[$this->tipo];
        }
        if (is_bool($valor)) {
            return null;
        }
        [$medida, $verbo, $unidad] = is_string($valor) ? [preg_match_all('/./su', $valor), 'tener', ' caracteres'] : [$valor, 'ser', ''];
        if ($this->minimo !== null && $medida < $this->minimo) {
            return "debe $verbo al menos {$this->minimo}$unidad";
        }
        if ($this->maximo !== null && $medida > $this->maximo) {
            return "debe $verbo como mucho {$this->maximo}$unidad";
        }
        if ($this->patron !== null && is_string($valor) && !preg_match($this->patron, $valor)) {
            return 'no tiene el formato esperado';
        }
        return null;
    }
}

function validado(array $esquema, callable $accion): Closure
{
    return function (Peticion $peticion) use ($esquema, $accion) {
        if ($peticion->tipo() !== 'application/json') {
            return Respuesta::texto('el cuerpo debe ser application/json', 415);
        }
        $datos = leer_json($peticion->cuerpo, 0);
        if (!is_object($datos)) {
            return invalido('el cuerpo debe ser un objeto JSON', []);
        }
        $campos = [];
        foreach ($esquema as $nombre => $campo) {
            $motivo = $campo->motivo($datos->$nombre ?? null);
            if ($motivo !== null) {
                $campos[$nombre] = $motivo;
            }
        }
        foreach (get_object_vars($datos) as $nombre => $valor) {
            if (!isset($esquema[$nombre])) {
                $campos[$nombre] = 'no se admite';
            }
        }
        return $campos ? invalido('el cuerpo no es válido', $campos) : $accion($datos, $peticion);
    };
}

function invalido(string $error, array $campos): Respuesta
{
    return Respuesta::json(['error' => $error, 'campos' => (object) $campos], 422);
}
