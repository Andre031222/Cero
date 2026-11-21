<?php

namespace Cero;

use AssertionError;

final class Prueba
{
    private array $galletas = [];
    private array $cabeceras = [];

    private function __construct(private readonly Servidor $servidor)
    {
    }

    public static function de(Servidor $servidor): self
    {
        return new self($servidor);
    }

    public function cabecera(string $nombre, string $valor): self
    {
        $this->cabeceras[$nombre] = $valor;
        return $this;
    }

    public function galleta(string $nombre): ?string
    {
        return $this->galletas[$nombre] ?? null;
    }

    public function get(string $destino): Recibida
    {
        return $this->enviar('GET', $destino);
    }

    public function delete(string $destino): Recibida
    {
        return $this->enviar('DELETE', $destino);
    }

    public function post(string $destino, mixed $json = null): Recibida
    {
        return $this->conJson('POST', $destino, $json);
    }

    public function put(string $destino, mixed $json = null): Recibida
    {
        return $this->conJson('PUT', $destino, $json);
    }

    public function patch(string $destino, mixed $json = null): Recibida
    {
        return $this->conJson('PATCH', $destino, $json);
    }

    public function formulario(string $destino, array $campos): Recibida
    {
        return $this->enviar('POST', $destino, 'application/x-www-form-urlencoded', http_build_query($campos, '', '&', PHP_QUERY_RFC3986));
    }

    public function enviar(string $verbo, string $destino, string $tipo = '', string $cuerpo = ''): Recibida
    {
        $cabeceras = ['Host' => 'prueba', ...$this->cabeceras, 'Connection' => 'close', 'Content-Length' => (string) strlen($cuerpo)];
        if ($tipo !== '') {
            $cabeceras['Content-Type'] = $tipo;
        }
        if ($this->galletas) {
            $cabeceras['Cookie'] = implode('; ', array_map(fn($n, $v) => "$n=$v", array_keys($this->galletas), $this->galletas));
        }
        $peticion = "$verbo $destino HTTP/1.1\r\n";
        foreach ($cabeceras as $nombre => $valor) {
            $peticion .= "$nombre: $valor\r\n";
        }
        $ahora = reloj();
        $conexion = new Conexion($this->servidor, $ahora);
        $conexion->cliente = '127.0.0.1';
        $conexion->recibir("$peticion\r\n$cuerpo", $ahora);
        $salida = '';
        while ($conexion->pendiente()) {
            $porcion = $conexion->porcion(PHP_INT_MAX);
            $salida .= $porcion;
            $conexion->escrito(strlen($porcion), $ahora);
        }
        $conexion->soltar();
        $recibida = new Recibida("$verbo $destino", $salida);
        foreach ($recibida->todas('set-cookie') as $fijada) {
            [$nombre, $valor] = explode('=', explode(';', $fijada, 2)[0], 2) + [1 => ''];
            if ($valor === '' || stripos($fijada, 'max-age=0') !== false) {
                unset($this->galletas[trim($nombre)]);
            } else {
                $this->galletas[trim($nombre)] = trim($valor);
            }
        }
        return $recibida;
    }

    private function conJson(string $verbo, string $destino, mixed $json): Recibida
    {
        if ($json === null) {
            return $this->enviar($verbo, $destino);
        }
        return $this->enviar($verbo, $destino, 'application/json', json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}

final class Recibida
{
    private const EXTRACTO = 500;

    private int $estado = 0;
    private array $cabeceras = [];
    private string $cuerpo = '';

    public function __construct(private readonly string $peticion, string $salida)
    {
        [$cabeza, $this->cuerpo] = explode("\r\n\r\n", $salida, 2) + [1 => ''];
        $lineas = explode("\r\n", $cabeza);
        $this->estado = (int) substr(array_shift($lineas), 9, 3);
        foreach ($lineas as $linea) {
            [$nombre, $valor] = explode(':', $linea, 2) + [1 => ''];
            $this->cabeceras[] = [strtolower($nombre), trim($valor)];
        }
    }

    public function estado(): int
    {
        return $this->estado;
    }

    public function cuerpo(): string
    {
        return $this->cuerpo;
    }

    public function todas(string $nombre): array
    {
        $nombre = strtolower($nombre);
        return array_values(array_map(fn($c) => $c[1], array_filter($this->cabeceras, fn($c) => $c[0] === $nombre)));
    }

    public function cabecera(string $nombre): ?string
    {
        return $this->todas($nombre)[0] ?? null;
    }

    public function json(?string $camino = null): mixed
    {
        $nodo = json_decode($this->cuerpo, true);
        foreach ($camino === null ? [] : explode('.', $camino) as $paso) {
            if ($nodo === null) {
                return null;
            }
            if (!is_array($nodo)) {
                throw $this->fallo("un objeto o una lista en <$paso> de <$camino>", var_export($nodo, true));
            }
            $nodo = $nodo[$paso] ?? null;
        }
        return $nodo;
    }

    public function ok(): self
    {
        return $this->es(200);
    }

    public function es(int $estado): self
    {
        return $this->estado === $estado ? $this : throw $this->fallo("estado $estado", (string) $this->estado);
    }

    public function trae(string $nombre, string $valor): self
    {
        $visto = $this->cabecera($nombre);
        return $visto === $valor ? $this : throw $this->fallo("$nombre: <$valor>", '<' . ($visto ?? 'nada') . '>');
    }

    public function tipo(string $tipo): self
    {
        $visto = trim(explode(';', $this->cabecera('content-type') ?? '')[0]);
        return $visto === $tipo ? $this : throw $this->fallo("Content-Type <$tipo>", "<$visto>");
    }

    public function contiene(string $trozo): self
    {
        return str_contains($this->cuerpo, $trozo) ? $this : throw $this->fallo("un cuerpo que contenga <$trozo>", 'uno que no lo contiene');
    }

    public function vale(string $camino, mixed $esperado): self
    {
        $visto = $this->json($camino);
        $igual = is_numeric($visto) && is_numeric($esperado) && !is_string($visto) && !is_string($esperado) ? $visto == $esperado : $visto === $esperado;
        return $igual ? $this : throw $this->fallo("json $camino = " . var_export($esperado, true), var_export($visto, true));
    }

    public function fija(string $galleta): self
    {
        foreach ($this->todas('set-cookie') as $fijada) {
            if (str_starts_with($fijada, "$galleta=")) {
                return $this;
            }
        }
        throw $this->fallo("la galleta $galleta", 'Set-Cookie: ' . implode(' | ', $this->todas('set-cookie')));
    }

    private function fallo(string $esperado, string $visto): AssertionError
    {
        $cuerpo = strlen($this->cuerpo) > self::EXTRACTO ? substr($this->cuerpo, 0, self::EXTRACTO) . '… (' . strlen($this->cuerpo) . ' octetos)' : $this->cuerpo;
        return new AssertionError("{$this->peticion}: se esperaba $esperado y llegó $visto\n  estado: {$this->estado}\n  cuerpo: $cuerpo");
    }
}
