<?php

namespace Cero;

use Closure;
use InvalidArgumentException;

final class Eventos extends Canal
{
    private const TIPO = ['Content-Type', 'text/event-stream; charset=utf-8'];

    private ?Closure $flujo = null;

    public function __construct(Servidor $servidor, Peticion $peticion, Closure $alAbrir, int $tope, private readonly float $latido)
    {
        parent::__construct($servidor, $peticion, $alAbrir, $tope);
    }

    public static function ruta(Servidor $servidor, callable $alAbrir, int $tope = 1 << 20, float $latido = 30): Closure
    {
        positivos(['tope' => $tope, 'latido' => $latido], ' de los eventos');
        $alAbrir = $alAbrir(...);
        return function (Peticion $p) use ($servidor, $alAbrir, $tope, $latido) {
            if ($p->verbo === 'GET') {
                $p->canal = new self($servidor, $p, $alAbrir, $tope, $latido);
            }
            return new Respuesta(200, [self::TIPO, ['Cache-Control', 'no-cache'], ['X-Accel-Buffering', 'no']]);
        };
    }

    public function propia(Respuesta $respuesta): bool
    {
        return $respuesta->estado === 200 && $respuesta->cuerpo === '' && in_array(self::TIPO, $respuesta->cabeceras, true);
    }

    public function enviar(string $datos, ?string $evento = null, ?string $id = null): bool
    {
        foreach (['evento' => $evento, 'id' => $id] as $nombre => $valor) {
            if ($valor !== null && strpbrk($valor, "\r\n\0") !== false) {
                throw new InvalidArgumentException("el $nombre de un evento no lleva saltos de línea ni nulos");
            }
        }
        return $this->meter(($id === null ? '' : "id: $id\n") . ($evento === null ? '' : "event: $evento\n") . 'data: ' . self::lineas($datos, 'data: ') . "\n\n");
    }

    public function comentario(string $texto = ''): bool
    {
        return $this->meter(': ' . self::lineas($texto, ': ') . "\n\n");
    }

    public function reintento(int $milisegundos): bool
    {
        if ($milisegundos < 0) {
            throw new InvalidArgumentException('el reintento no puede ser negativo');
        }
        return $this->meter("retry: $milisegundos\n\n");
    }

    public function cerrar(): void
    {
        $this->romper(1000, '');
    }

    public function atar(Closure $flujo): void
    {
        $this->flujo = $flujo;
        $this->abrir();
    }

    public function perdido(): void
    {
        $this->flujo = null;
        $this->despedir(1006, '');
    }

    protected function aceptar(Respuesta $respuesta, float $ahora): ?string
    {
        if (!$this->propia($respuesta)) {
            return null;
        }
        $this->limiteLectura = $ahora + $this->latido;
        return $respuesta->cabeza('close', false);
    }

    protected function latido(float $ahora): void
    {
        $this->limiteLectura = $ahora + $this->latido;
        $this->comentario();
    }

    protected function meter(string $octetos, ?Difusion $difusion = null): bool
    {
        return $this->flujo === null ? parent::meter($octetos, $difusion) : ($this->flujo)($octetos);
    }

    protected function romper(int $codigo, string $motivo): void
    {
        if (!$this->abierto()) {
            return;
        }
        $flujo = $this->flujo;
        $this->flujo = null;
        $this->despedir($codigo, $motivo);
        if ($flujo !== null) {
            $flujo(null);
            return;
        }
        $this->terminar(reloj());
        $this->cuadrar();
    }

    private static function lineas(string $texto, string $prefijo): string
    {
        return preg_replace('/\r\n|\r|\n/', "\n$prefijo", $texto);
    }
}
