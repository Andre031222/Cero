<?php

namespace Cero;

use InvalidArgumentException;

final class Respuesta
{
    private const FRASES = [
        100 => 'Continue', 101 => 'Switching Protocols', 200 => 'OK', 201 => 'Created', 202 => 'Accepted', 204 => 'No Content',
        206 => 'Partial Content', 301 => 'Moved Permanently', 302 => 'Found', 303 => 'See Other', 304 => 'Not Modified',
        307 => 'Temporary Redirect', 308 => 'Permanent Redirect', 400 => 'Bad Request',
        401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found', 405 => 'Method Not Allowed',
        408 => 'Request Timeout', 409 => 'Conflict', 413 => 'Content Too Large', 415 => 'Unsupported Media Type',
        416 => 'Range Not Satisfiable', 417 => 'Expectation Failed', 422 => 'Unprocessable Content', 426 => 'Upgrade Required', 429 => 'Too Many Requests',
        431 => 'Request Header Fields Too Large', 500 => 'Internal Server Error', 501 => 'Not Implemented',
        503 => 'Service Unavailable', 505 => 'HTTP Version Not Supported',
    ];
    private const ENCUADRE = ['content-length', 'transfer-encoding', 'connection'];

    public function __construct(
        public readonly int $estado = 200,
        public readonly array $cabeceras = [],
        public readonly string|Tramo $cuerpo = '',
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
        $codificado = preg_replace_callback('/%(?![0-9A-Fa-f]{2})|[^\x21-\x7e]/', fn($m) => rawurlencode($m[0]), $destino);
        return new self($estado, [['Location', $codificado]]);
    }

    public static function descarga(string $contenido, string $nombre, string $tipo = 'application/octet-stream'): self
    {
        $nombre = sanear_nombre($nombre, true);
        $ascii = sanear_nombre($nombre);
        $disposicion = "attachment; filename=\"$ascii\"";
        if ($ascii !== $nombre) {
            $disposicion .= "; filename*=UTF-8''" . rawurlencode($nombre);
        }
        return new self(200, [['Content-Type', $tipo], ['Content-Disposition', $disposicion]], $contenido);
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

    public function largo(): int
    {
        return largo($this->cuerpo);
    }

    public function llevaCuerpo(): bool
    {
        return $this->estado !== 204 && $this->estado !== 304 && $this->estado >= 200;
    }

    public function campos(bool $largo = true): array
    {
        if (($this->estado < 200 && $this->estado !== 101) || $this->estado > 599) {
            throw new InvalidArgumentException("estado imposible de enviar: {$this->estado}");
        }
        $campos = [['Date', gmdate('D, d M Y H:i:s') . ' GMT']];
        foreach ($this->cabeceras as [$nombre, $valor]) {
            if (!preg_match(Http::TOKEN, $nombre) || preg_match(Http::CONTROL, $valor)) {
                throw new InvalidArgumentException("cabecera de respuesta imposible de enviar: '$nombre'");
            }
            if (!in_array(strtolower($nombre), self::ENCUADRE, true)) {
                $campos[] = [$nombre, $valor];
            }
        }
        if ($largo && $this->llevaCuerpo()) {
            $campos[] = ['Content-Length', (string) $this->largo()];
        }
        return $campos;
    }

    public function cabeza(?string $conexion = null, bool $largo = true): string
    {
        $cabeza = "HTTP/1.1 {$this->estado} " . (self::FRASES[$this->estado] ?? '') . "\r\n";
        foreach ($this->campos($largo) as [$nombre, $valor]) {
            $cabeza .= "$nombre: $valor\r\n";
        }
        if ($conexion !== null) {
            $cabeza .= "Connection: $conexion\r\n";
        }
        return $cabeza . "\r\n";
    }

    public function serializar(?string $conexion = null): string
    {
        return $this->cabeza($conexion) . ($this->llevaCuerpo() ? $this->cuerpo : '');
    }
}
