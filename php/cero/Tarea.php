<?php

namespace Cero;

use Closure;

final class Tarea
{
    public bool $cancelada = false;

    public function __construct(public readonly float $cada, public readonly Closure $accion, public float $cuando)
    {
    }

    public function cancelar(): void
    {
        $this->cancelada = true;
    }
}
