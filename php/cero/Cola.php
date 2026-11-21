<?php

namespace Cero;

final class Difusion
{
    private int $quedan = 0;

    public function __construct(private readonly Servidor $servidor, public readonly string $marco)
    {
    }

    public function falta(): int
    {
        return $this->quedan === 0 ? strlen($this->marco) : 0;
    }

    public function sumar(): void
    {
        if ($this->quedan++ === 0) {
            $this->servidor->enVuelo += strlen($this->marco);
        }
    }

    public function restar(): void
    {
        if (--$this->quedan === 0) {
            $this->servidor->enVuelo -= strlen($this->marco);
        }
    }
}

trait Cola
{
    private array $cola = [];
    private array $difusiones = [];
    private int $primero = 0;
    private int $leido = 0;
    private int $enviado = 0;
    private int $pendientes = 0;
    private int $compartido = 0;

    public function pendiente(): bool
    {
        return $this->pendientes > 0;
    }

    public function porcion(int $maximo): string
    {
        $porcion = substr($this->cola[$this->primero] ?? '', $this->enviado, $maximo);
        for ($i = $this->primero + 1; is_string($this->cola[$i] ?? null) && strlen($porcion) < $maximo; $i++) {
            $porcion .= substr($this->cola[$i], 0, $maximo - strlen($porcion));
        }
        return $porcion;
    }

    protected function poner(string|Tramo $datos, float $ahora, ?Difusion $difusion = null): void
    {
        if ($datos === '') {
            return;
        }
        $this->encolar($ahora);
        $i = $this->primero + count($this->cola);
        $this->cola[$i] = $datos;
        if ($datos instanceof Tramo) {
            $this->cargar();
            return;
        }
        $this->pendientes += strlen($datos);
        if ($difusion !== null) {
            $difusion->sumar();
            $this->difusiones[$i] = $difusion;
            $this->compartido += strlen($datos);
        }
    }

    protected function retirar(int $octetos): void
    {
        $this->pendientes -= $octetos;
        $this->enviado += $octetos;
        while (isset($this->cola[$this->primero]) && $this->enviado >= strlen($this->cola[$this->primero])) {
            $this->enviado -= strlen($this->cola[$this->primero]);
            $this->sacar($this->primero++);
            $this->cargar();
        }
        if (!$this->cola) {
            $this->cola = [];
            $this->primero = 0;
        }
    }

    protected function descartar(): void
    {
        foreach (array_keys($this->cola) as $i) {
            $this->sacar($i);
        }
        $this->cola = [];
        $this->primero = $this->enviado = $this->pendientes = $this->leido = 0;
    }

    protected function encolado(): int
    {
        return $this->pendientes + $this->enviado - $this->compartido;
    }

    private function cargar(): void
    {
        $tramo = $this->cola[$this->primero] ?? null;
        if (!$tramo instanceof Tramo) {
            return;
        }
        $trozo = $tramo->leer($this->leido, Tramo::TROZO);
        $this->leido += strlen($trozo);
        $this->pendientes += strlen($trozo);
        if ($this->leido === $tramo->largo) {
            $this->cola[$this->primero] = $trozo;
            $this->leido = 0;
        } else {
            $this->cola[--$this->primero] = $trozo;
        }
    }

    private function sacar(int $i): void
    {
        $difusion = $this->difusiones[$i] ?? null;
        if ($difusion !== null) {
            $this->compartido -= strlen($difusion->marco);
            $difusion->restar();
            unset($this->difusiones[$i]);
        }
        unset($this->cola[$i]);
    }
}
