<?php

namespace Cero;

use InvalidArgumentException;

function trozos(string $camino): array
{
    $limpio = trim($camino, '/');
    return $limpio === '' ? [] : explode('/', $limpio);
}


final class Patron
{
    public readonly array $segmentos;
    private readonly bool $comodin;

    public function __construct(public readonly string $texto)
    {
        if (!str_starts_with($texto, '/')) {
            throw new InvalidArgumentException("el patrón '$texto' debe empezar por /");
        }
        $segmentos = trozos($texto);
        $ultimo = count($segmentos) - 1;
        foreach ($segmentos as $i => $s) {
            if ($s === '*') {
                if ($i !== $ultimo) {
                    throw new InvalidArgumentException("el comodín de '$texto' solo puede ir al final");
                }
            } elseif (str_contains($s, '{') || str_contains($s, '}')) {
                if (!preg_match('/^\{[^{}*\/]+\}$/', $s)) {
                    throw new InvalidArgumentException("variable mal formada en '$texto': '$s'");
                }
            } elseif ($s === '' || str_contains($s, '*')) {
                throw new InvalidArgumentException("segmento mal formado en '$texto': '$s'");
            }
        }
        $this->segmentos = $segmentos;
        $this->comodin = end($segmentos) === '*';
    }

    public function casar(string $camino): ?array
    {
        $partes = trozos($camino);
        $fijos = $this->comodin ? array_slice($this->segmentos, 0, -1) : $this->segmentos;
        $n = count($fijos);
        if ($this->comodin ? count($partes) <= $n : count($partes) !== $n) {
            return null;
        }
        $variables = [];
        foreach ($fijos as $i => $s) {
            if ($s[0] === '{') {
                if ($partes[$i] === '') {
                    return null;
                }
                $variables[substr($s, 1, -1)] = $partes[$i];
            } elseif ($s !== $partes[$i]) {
                return null;
            }
        }
        if ($this->comodin) {
            $variables['*'] = implode('/', array_slice($partes, $n));
        }
        return $variables;
    }

    public function nombres(): array
    {
        return array_map(fn($s) => substr($s, 1, -1), array_values(array_filter($this->segmentos, fn($s) => $s[0] === '{')));
    }

    public function peso(): array
    {
        return array_map(fn($s) => $s === '*' ? 2 : ($s[0] === '{' ? 1 : 0), $this->segmentos);
    }
}

final class Resuelto
{
    public function __construct(
        public readonly \Closure $accion,
        public readonly array $variables,
        public readonly string $patron,
    ) {
    }
}

final class NoPermitido
{
    public function __construct(public readonly array $verbos)
    {
    }
}

final class Router
{
    private array $rutas = [];

    public function agregar(string $verbo, string $patron, callable $accion): self
    {
        $patron = new Patron($patron);
        foreach ($this->rutas as [$v, $p]) {
            if ($v === $verbo && $p->segmentos === $patron->segmentos) {
                throw new InvalidArgumentException("ruta duplicada: $verbo {$patron->texto}");
            }
        }
        $this->rutas[] = [$verbo, $patron, vincular($accion, $patron->nombres())];
        return $this;
    }

    public function resolver(string $verbo, string $camino): Resuelto|NoPermitido|null
    {
        $casan = [];
        foreach ($this->rutas as [$v, $p, $a]) {
            $variables = $p->casar($camino);
            if ($variables !== null) {
                $casan[] = [$v, $p, $a, $variables];
            }
        }
        if (!$casan) {
            return null;
        }
        foreach ($verbo === 'HEAD' ? ['HEAD', 'GET'] : [$verbo] as $buscado) {
            $candidatos = array_values(array_filter($casan, fn($c) => $c[0] === $buscado));
            if ($candidatos) {
                usort($candidatos, fn($a, $b) => self::antes($a[1]->peso(), $b[1]->peso()));
                [, $patron, $accion, $variables] = $candidatos[0];
                return new Resuelto($accion, $variables, $patron->texto);
            }
        }
        $verbos = array_column($casan, 0);
        if (in_array('GET', $verbos, true)) {
            $verbos[] = 'HEAD';
        }
        $verbos = array_unique($verbos);
        sort($verbos);
        return new NoPermitido($verbos);
    }

    private static function antes(array $a, array $b): int
    {
        foreach ($a as $i => $x) {
            if (!isset($b[$i])) {
                return 1;
            }
            if ($x !== $b[$i]) {
                return $x <=> $b[$i];
            }
        }
        return count($a) <=> count($b);
    }
}
