<?php

namespace Cero;

const COMPRIMIBLES = '~^(text/(?!event-stream)|application/(json|javascript|xml|xhtml\+xml|wasm)\b|image/svg\+xml|[a-z]+/[a-z0-9.+-]+\+(json|xml)\b)~i';
const NIVEL = 4;

final class Gzip
{
    private array $guardadas = [];
    private int $guardado = 0;

    public function __construct(private readonly Servidor $servidor, public int $desde = 1024, public int $hasta = 1 << 20, public int $cache = 8 << 20)
    {
    }

    public function aplica(string $tipo, int $largo, ?string $cache): bool
    {
        return $this->desde > 0 && $largo >= $this->desde && $largo <= $this->hasta && preg_match(COMPRIMIBLES, $tipo)
            && !in_array('no-transform', fichas($cache), true) && extension_loaded('zlib');
    }

    public function acepta(Peticion $peticion): bool
    {
        return $peticion->verbo !== 'HEAD' && acepta_gzip($peticion->cabecera('accept-encoding'));
    }

    public function comprimir(Peticion $peticion, Respuesta $respuesta): Respuesta
    {
        $cabeceras = array_change_key_case(array_column($respuesta->cabeceras, 1, 0));
        if (!is_string($respuesta->cuerpo) || $respuesta->estado !== 200 || isset($cabeceras['content-encoding']) || isset($cabeceras['content-range'])
            || !$this->aplica($cabeceras['content-type'] ?? '', strlen($respuesta->cuerpo), $cabeceras['cache-control'] ?? null)) {
            return $respuesta;
        }
        $variada = sumar($respuesta, [['Vary', 'Accept-Encoding']]);
        if (!$this->acepta($peticion)) {
            return $variada;
        }
        $comprimido = $this->comprimido($respuesta->cuerpo, isset($cabeceras['etag']));
        if (strlen($comprimido) >= strlen($respuesta->cuerpo)) {
            return $variada;
        }
        $cabeceras = array_map(fn($c) => strcasecmp($c[0], 'ETag') === 0 && !str_starts_with($c[1], 'W/') ? [$c[0], "W/$c[1]"] : $c, $variada->cabeceras);
        return new Respuesta(200, [...$cabeceras, ['Content-Encoding', 'gzip']], $comprimido);
    }

    private function comprimido(string $cuerpo, bool $estable): string
    {
        $clave = hash('xxh128', $cuerpo);
        if (isset($this->guardadas[$clave])) {
            $comprimido = $this->guardadas[$clave];
            unset($this->guardadas[$clave]);
            return $this->guardadas[$clave] = $comprimido;
        }
        $comprimido = gzencode($cuerpo, NIVEL);
        $largo = strlen($comprimido);
        if (!$estable || $largo > $this->cache) {
            return $comprimido;
        }
        while ($this->guardado + $largo > $this->cache) {
            $this->soltar(array_key_first($this->guardadas));
        }
        if ($this->servidor->reservar($largo)) {
            $this->guardadas[$clave] = $comprimido;
            $this->guardado += $largo;
        }
        return $comprimido;
    }

    private function soltar(string $clave): void
    {
        $largo = strlen($this->guardadas[$clave]);
        unset($this->guardadas[$clave]);
        $this->guardado -= $largo;
        $this->servidor->reservar(-$largo);
    }
}

function acepta_gzip(?string $cabecera): bool
{
    $pesos = [];
    foreach (fichas($cabecera) as $ficha) {
        $partes = array_map('trim', explode(';', $ficha));
        $peso = 1.0;
        foreach (array_slice($partes, 1) as $parametro) {
            if (preg_match('/^q\s*=\s*([01](\.\d{0,3})?)$/D', $parametro, $m)) {
                $peso = (float) $m[1];
            }
        }
        $pesos[$partes[0]] = $peso;
    }
    return ($pesos['gzip'] ?? $pesos['x-gzip'] ?? $pesos['*'] ?? 0) > 0;
}
