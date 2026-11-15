<?php

namespace Cero;

use InvalidArgumentException;

final class Respuesta
{
    private const FRASES = [
        100 => 'Continue', 200 => 'OK', 201 => 'Created', 202 => 'Accepted', 204 => 'No Content',
        301 => 'Moved Permanently', 302 => 'Found', 303 => 'See Other', 304 => 'Not Modified',
        307 => 'Temporary Redirect', 308 => 'Permanent Redirect', 400 => 'Bad Request',
        401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found', 405 => 'Method Not Allowed',
        408 => 'Request Timeout', 409 => 'Conflict', 413 => 'Content Too Large', 415 => 'Unsupported Media Type',
        417 => 'Expectation Failed', 422 => 'Unprocessable Content', 429 => 'Too Many Requests',
        431 => 'Request Header Fields Too Large', 500 => 'Internal Server Error', 501 => 'Not Implemented',
        503 => 'Service Unavailable', 505 => 'HTTP Version Not Supported',
    ];
    private const ENCUADRE = ['content-length', 'transfer-encoding', 'connection'];

    public function __construct(
        public readonly int $estado = 200,
        public readonly array $cabeceras = [],
        public readonly string $cuerpo = '',
    ) {
    }

    public static function texto(string $contenido, int $estado = 200, array $cabeceras = []): self
    {
        return new self($estado, [['Content-Type', 'text/plain; charset=utf-8'], ...$cabeceras], $contenido);
    }

    public static function json(mixed $valor, int $estado = 200): self
    {
        $cuerpo = json_encode($valor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        return new self($estado, [['Content-Type', 'application/json']], $cuerpo);
    }

    public static function redirigir(string $destino, int $estado = 302): self
    {
        return new self($estado, [['Location', $destino]]);
    }

    public static function de(mixed $valor): self
    {
        return match (true) {
            $valor instanceof self => $valor,
            $valor === null => new self(204),
            is_string($valor) => self::texto($valor),
            default => self::json($valor),
        };
    }

    public function con(string $nombre, string $valor): self
    {
        return new self($this->estado, [...$this->cabeceras, [$nombre, $valor]], $this->cuerpo);
    }

    public function serializar(bool $sinCuerpo = false, ?string $conexion = null): string
    {
        $frase = self::FRASES[$this->estado] ?? '';
        $cabeza = "HTTP/1.1 {$this->estado} $frase\r\nDate: " . gmdate('D, d M Y H:i:s') . " GMT\r\n";
        foreach ($this->cabeceras as [$nombre, $valor]) {
            if (strpbrk($nombre . $valor, "\r\n\0") !== false || !preg_match(Http::TOKEN, $nombre)) {
                throw new InvalidArgumentException("cabecera de respuesta imposible de enviar: '$nombre'");
            }
            if (!in_array(strtolower($nombre), self::ENCUADRE, true)) {
                $cabeza .= "$nombre: $valor\r\n";
            }
        }
        $lleva = $this->estado !== 204 && $this->estado !== 304;
        if ($lleva) {
            $cabeza .= 'Content-Length: ' . strlen($this->cuerpo) . "\r\n";
        }
        if ($conexion !== null) {
            $cabeza .= "Connection: $conexion\r\n";
        }
        return $cabeza . "\r\n" . ($lleva && !$sinCuerpo ? $this->cuerpo : '');
    }
}
