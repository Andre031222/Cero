<?php

namespace Cero;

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
    public ?string $usuario = null;
    public bool $segura = false;
    public ?string $cliente = null;
    public ?Almacen $almacen = null;
    public Socket|Eventos|null $canal = null;
    private ?Sesion $abierta = null;
    private bool $buscada = false;
    private ?array $partes = null;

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
        return de_formulario($this->consulta, $nombre);
    }

    public function tipo(): string
    {
        return strtolower(trim(explode(';', $this->cabecera('content-type') ?? '')[0]));
    }

    public function json(): mixed
    {
        return leer_json($this->cuerpo);
    }

    public function partes(): array
    {
        return $this->partes ??= partes($this);
    }

    public function parte(string $nombre): ?Parte
    {
        return array_find($this->partes(), fn(Parte $parte) => $parte->nombre === $nombre);
    }

    public function sesion(): ?Sesion
    {
        if (!$this->buscada && $this->almacen !== null) {
            $this->buscada = true;
            $id = id_de_cookie($this->todas('cookie'));
            $this->abierta = $id === null ? null : $this->almacen->recuperar($id);
        }
        return $this->abierta;
    }

    public function abrirSesion(): Sesion
    {
        $actual = $this->sesion();
        if ($actual !== null && $actual->viva()) {
            return $actual;
        }
        if ($this->almacen === null) {
            throw new RuntimeException('esta petición no tiene almacén de sesiones');
        }
        return $this->abierta = nueva_sesion($this->almacen);
    }

    public function soltarSesion(): ?Sesion
    {
        $sesion = $this->abierta;
        $this->abierta = null;
        $this->buscada = true;
        return $sesion;
    }

    public function persistente(): bool
    {
        $conexion = fichas($this->cabecera('connection'));
        if (in_array('close', $conexion, true)) {
            return false;
        }
        return $this->version === 'HTTP/1.1' || (in_array('keep-alive', $conexion, true) && !$this->todas('transfer-encoding'));
    }
}

function de_formulario(string $codificado, string $nombre): ?string
{
    parse_str($codificado, $valores);
    $valor = $valores[$nombre] ?? null;
    return is_string($valor) ? $valor : null;
}

function fichas(?string $lista): array
{
    return array_map(fn($ficha) => strtolower(trim($ficha)), explode(',', $lista ?? ''));
}
