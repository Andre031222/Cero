<?php

namespace Cero;

use Closure;
use LogicException;

final class Ciclo extends LogicException
{
    public function __construct(public readonly array $cadena)
    {
        parent::__construct('ciclo de dependencias: ' . implode(' → ', $cadena));
    }
}

final class Dependencias
{
    private array $fabricas = [];
    private array $hechas = [];
    private array $enCurso = [];

    public function registrar(string $tipo, callable $fabrica): self
    {
        $this->fabricas[$tipo] = $fabrica(...);
        return $this;
    }

    public function resolver(string $tipo): mixed
    {
        if (array_key_exists($tipo, $this->hechas)) {
            return $this->hechas[$tipo];
        }
        if (in_array($tipo, $this->enCurso, true)) {
            throw new Ciclo([...$this->enCurso, $tipo]);
        }
        $fabrica = $this->fabricas[$tipo] ?? $this->buscar($tipo) ?? throw new LogicException("$tipo no está registrado");
        $this->enCurso[] = $tipo;
        try {
            return $this->hechas[$tipo] = $fabrica($this);
        } finally {
            array_pop($this->enCurso);
        }
    }

    private function buscar(string $contrato): ?Closure
    {
        foreach ($this->fabricas as $tipo => $fabrica) {
            if (is_a($tipo, $contrato, true)) {
                return fn(Dependencias $d) => $d->resolver($tipo);
            }
        }
        return null;
    }
}
