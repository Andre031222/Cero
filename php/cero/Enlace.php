<?php

namespace Cero;

use Closure;
use Fiber;
use InvalidArgumentException;

const AVANCE = 1 << 20;

abstract class Enlace
{
    public bool $cerrando = false;
    public bool $cortada = false;
    public bool $cerrada = false;
    public bool $finLectura = false;
    public bool $segura = false;
    public float $limiteLectura;
    public float $limiteEscritura = INF;
    private int $cuenta = 0;
    private int $hito = 0;

    public function __construct(public readonly Servidor $servidor, public ?string $cliente = null)
    {
    }

    abstract public function pendiente(): bool;

    abstract public function ocupado(): int;

    public function terminada(): bool
    {
        return $this->finLectura && !$this->pendiente();
    }

    public function apagar(float $ahora): bool
    {
        return true;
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
            && $this->servidor->holgura();
    }

    protected function encolar(float $ahora): void
    {
        if (!$this->pendiente()) {
            $this->limiteEscritura = $ahora + $this->servidor->espera;
            $this->hito = $this->meta();
        }
    }

    protected function meta(): int
    {
        return AVANCE;
    }

    protected function avance(int $octetos, float $ahora): void
    {
        $this->hito -= $octetos;
        if ($this->hito <= 0) {
            $this->hito = $this->meta();
            $this->limiteEscritura = $ahora + $this->servidor->espera;
        }
        if (!$this->pendiente()) {
            $this->limiteEscritura = INF;
            if ($this->cerrando) {
                $this->limiteLectura = $ahora + 1;
            }
        }
    }

    protected function rechazada(Rechazo $rechazo, int $inicio, ?Peticion $peticion = null): Respuesta
    {
        $this->servidor->observar($peticion, $rechazo->estado, strlen($rechazo->motivo), $inicio, $this->cliente);
        return $this->servidor->rehusada($rechazo->estado, $rechazo->motivo);
    }

    protected function enFibra(Peticion $peticion, int $inicio, Closure $luego): void
    {
        $fibra = new Fiber(fn() => $this->contestar($peticion, $inicio));
        $this->servidor->llevar($fibra, $fibra->start(), $luego);
    }

    protected function contestar(Peticion $peticion, int $inicio): array
    {
        $peticion->cliente = $this->cliente;
        $peticion->segura = $this->segura;
        $respuesta = $this->servidor->responder($peticion);
        $sana = true;
        try {
            $respuesta->campos();
            if ($respuesta->estado === 101 && !$peticion->canal instanceof Socket) {
                throw new InvalidArgumentException('101 sin WebSocket');
            }
        } catch (InvalidArgumentException $fallo) {
            $ruta = "{$peticion->verbo} {$peticion->camino}";
            $this->servidor->anotar("$ruta: respuesta imposible de enviar", $fallo);
            $respuesta = $this->servidor->rehusada(500, "error interno en $ruta");
            $sana = false;
        }
        $cuerpo = $peticion->verbo === 'HEAD' || !$respuesta->llevaCuerpo() ? '' : $respuesta->cuerpo;
        if (!$this->cabe(en_memoria($cuerpo))) {
            $respuesta = $this->servidor->rehusada(503, 'el servidor no tiene memoria para esta respuesta ahora');
            $cuerpo = $peticion->verbo === 'HEAD' ? '' : $respuesta->cuerpo;
            $sana = false;
        }
        $this->servidor->observar($peticion, $respuesta->estado, $cuerpo === '' ? 0 : $respuesta->largo(), $inicio, $this->cliente);
        return [$respuesta, $cuerpo, $sana];
    }
}
