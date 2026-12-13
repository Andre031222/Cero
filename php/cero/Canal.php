<?php

namespace Cero;

use Closure;
use Throwable;

abstract class Canal extends Enlace
{
    use Cola;

    public array $datos = [];
    private ?Closure $alCerrar = null;
    private ?bool $abierto = null;

    public function __construct(Servidor $servidor, public readonly Peticion $peticion, private readonly Closure $alAbrir, public readonly int $tope)
    {
        parent::__construct($servidor, $peticion->cliente);
        $this->segura = $peticion->segura;
        $this->limiteLectura = INF;
    }

    abstract public function cerrar(): void;

    abstract protected function aceptar(Respuesta $respuesta, float $ahora): ?string;

    abstract protected function latido(float $ahora): void;

    abstract protected function romper(int $codigo, string $motivo): void;

    public function abierto(): bool
    {
        return $this->abierto === true;
    }

    public function alCerrar(callable $accion): static
    {
        $this->alCerrar = $accion(...);
        return $this;
    }

    public function tomar(Respuesta $respuesta, string $antes, string $entrada, float $ahora): bool
    {
        $cabeza = $this->aceptar($respuesta, $ahora);
        if ($cabeza === null) {
            return false;
        }
        $this->poner($antes . $cabeza, $ahora);
        $this->abrir();
        $this->recibir($entrada, $ahora);
        return true;
    }

    public function leyendo(): bool
    {
        return !$this->finLectura && (!$this->cerrando || $this->cortada);
    }

    public function recibir(string $datos, float $ahora): void
    {
        $this->cuadrar();
    }

    public function fin(float $ahora): void
    {
        $this->finLectura = true;
        $this->despedir(1006, '');
        $this->cuadrar();
    }

    public function escrito(int $octetos, float $ahora): void
    {
        $this->retirar($octetos);
        $this->avance($octetos, $ahora);
        $this->cuadrar();
    }

    public function vencida(float $ahora): bool
    {
        if ($this->pendiente() && $ahora >= $this->limiteEscritura) {
            return true;
        }
        if (!$this->leyendo() || $ahora < $this->limiteLectura) {
            return false;
        }
        if ($this->cerrando) {
            return true;
        }
        $this->latido($ahora);
        $this->cuadrar();
        return false;
    }

    public function apagar(float $ahora): bool
    {
        $this->romper(1001, 'el servidor se apaga');
        return false;
    }

    public function ocupado(): int
    {
        return $this->encolado();
    }

    public function soltar(): void
    {
        $this->descartar();
        $this->despedir(1006, '');
        parent::soltar();
    }

    protected function meta(): int
    {
        return max(1, min(AVANCE, $this->pendientes));
    }

    protected function abrir(): void
    {
        $this->abierto = true;
        $this->llamar($this->alAbrir, $this);
    }

    protected function despedir(int $codigo, string $motivo): void
    {
        if ($this->abierto === false) {
            return;
        }
        $this->abierto = false;
        $alCerrar = $this->alCerrar;
        $this->servidor->avisar(fn() => $this->llamar($alCerrar, $codigo, $motivo));
    }

    protected function llamar(?Closure $accion, mixed ...$argumentos): void
    {
        try {
            $accion?->__invoke(...$argumentos);
        } catch (Throwable $fallo) {
            $this->servidor->anotar("{$this->peticion->camino}: falló la aplicación", $fallo);
            $this->romper(1011, 'error del servidor');
        }
    }

    protected function meter(string $octetos, ?Difusion $difusion = null): bool
    {
        if (!$this->abierto() || $this->cerrando) {
            return false;
        }
        $lleno = $this->pendientes + strlen($octetos) > $this->tope;
        if ($lleno || !$this->cabe($difusion?->falta() ?? strlen($octetos))) {
            $this->descartar();
            $this->romper(...($lleno ? [1008, 'el cliente no lee lo que se le manda'] : [1013, 'el servidor no tiene memoria ahora']));
            return false;
        }
        $this->poner($octetos, reloj(), $difusion);
        $this->cuadrar();
        return true;
    }

    protected function terminar(float $ahora): void
    {
        $this->cerrando = true;
        if (!$this->pendiente()) {
            $this->limiteLectura = $ahora + 1;
        }
    }
}
