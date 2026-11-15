<?php

namespace Cero;

use JsonException;
use RuntimeException;

final class Rechazo extends RuntimeException
{
    public function __construct(public readonly int $estado, public readonly string $motivo)
    {
        parent::__construct($motivo);
    }
}

final class Peticion
{
    public string $cuerpo = '';
    public array $variables = [];
    public ?string $patron = null;

    public function __construct(
        public readonly string $verbo,
        public readonly string $destino,
        public readonly string $camino,
        public readonly string $consulta,
        public readonly string $version,
        public readonly array $cabeceras,
    ) {
    }

    public function todas(string $nombre): array
    {
        $nombre = strtolower($nombre);
        $valores = [];
        foreach ($this->cabeceras as [$n, $v]) {
            if ($n === $nombre) {
                $valores[] = $v;
            }
        }
        return $valores;
    }

    public function cabecera(string $nombre): ?string
    {
        $valores = $this->todas($nombre);
        return $valores ? implode(', ', $valores) : null;
    }

    public function variable(string $nombre): ?string
    {
        return $this->variables[$nombre] ?? null;
    }

    public function parametro(string $nombre): ?string
    {
        parse_str($this->consulta, $valores);
        $valor = $valores[$nombre] ?? null;
        return is_string($valor) ? $valor : null;
    }

    public function json(): mixed
    {
        try {
            return json_decode($this->cuerpo, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new Rechazo(400, 'el cuerpo no es JSON válido');
        }
    }

    public function persistente(): bool
    {
        $conexion = array_map(fn($t) => strtolower(trim($t)), explode(',', $this->cabecera('connection') ?? ''));
        return $this->version === 'HTTP/1.1' ? !in_array('close', $conexion, true) : in_array('keep-alive', $conexion, true);
    }
}
