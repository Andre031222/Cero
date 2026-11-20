<?php

namespace Cero;

use InvalidArgumentException;

abstract class Enlace
{
    private const TRAMO = 16384;

    public bool $cerrando = false;
    public bool $cortada = false;
    public bool $finLectura = false;
    public float $limiteLectura;
    public float $limiteEscritura = INF;
    private int $cuenta = 0;
    private int $hito = 0;

    public function __construct(protected readonly Servidor $servidor, public ?string $cliente = null)
    {
    }

    abstract public function pendiente(): bool;

    abstract public function ocupado(): int;

    public function terminada(): bool
    {
        return $this->finLectura && !$this->pendiente();
    }

    public function soltar(): void
    {
        $this->servidor->enVuelo -= $this->cuenta;
        $this->cuenta = 0;
    }

    protected function cuadrar(): void
    {
        $ocupado = $this->ocupado();
        $this->servidor->enVuelo += $ocupado - $this->cuenta;
        $this->cuenta = $ocupado;
    }

    protected function cabe(int $mas = 0): bool
    {
        return $this->servidor->enVuelo - $this->cuenta + $this->ocupado() + $mas <= $this->servidor->presupuesto()
            && $this->servidor->holgura($mas);
    }

    protected function encolar(float $ahora): void
    {
        if (!$this->pendiente()) {
            $this->limiteEscritura = $ahora + $this->servidor->espera;
            $this->hito = self::TRAMO;
        }
    }

    protected function avance(int $octetos, float $ahora): void
    {
        $this->hito -= $octetos;
        if ($this->hito <= 0) {
            $this->hito = self::TRAMO;
            $this->limiteEscritura = $ahora + $this->servidor->espera;
        }
        if (!$this->pendiente()) {
            $this->limiteEscritura = INF;
            if ($this->cerrando) {
                $this->limiteLectura = $ahora + 1;
            }
        }
    }

    protected function contestar(Peticion $peticion, int $inicio): array
    {
        $respuesta = $this->servidor->responder($peticion);
        $sana = true;
        try {
            $respuesta->campos();
        } catch (InvalidArgumentException $fallo) {
            $ruta = "{$peticion->verbo} {$peticion->camino}";
            $this->servidor->anotar("$ruta: respuesta imposible de enviar", $fallo);
            $respuesta = Respuesta::texto("error interno en $ruta", 500);
            $sana = false;
        }
        $cuerpo = $peticion->verbo === 'HEAD' || !$respuesta->llevaCuerpo() ? '' : $respuesta->cuerpo;
        if (!$this->cabe(strlen($cuerpo))) {
            $respuesta = Respuesta::texto('el servidor no tiene memoria para esta respuesta ahora', 503);
            $cuerpo = $peticion->verbo === 'HEAD' ? '' : $respuesta->cuerpo;
            $sana = false;
        }
        $this->servidor->observar($peticion, $respuesta->estado, strlen($cuerpo), $inicio, $this->cliente);
        return [$respuesta, $cuerpo, $sana];
    }
}
