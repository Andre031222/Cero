<?php

namespace Cero;

use InvalidArgumentException;
use RuntimeException;

const MIME = [
    'html' => 'text/html; charset=utf-8', 'htm' => 'text/html; charset=utf-8', 'css' => 'text/css; charset=utf-8',
    'js' => 'text/javascript; charset=utf-8', 'mjs' => 'text/javascript; charset=utf-8', 'json' => 'application/json',
    'map' => 'application/json', 'xml' => 'application/xml; charset=utf-8', 'txt' => 'text/plain; charset=utf-8',
    'md' => 'text/markdown; charset=utf-8', 'csv' => 'text/csv; charset=utf-8', 'svg' => 'image/svg+xml',
    'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp',
    'avif' => 'image/avif', 'ico' => 'image/x-icon', 'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf',
    'otf' => 'font/otf', 'pdf' => 'application/pdf', 'zip' => 'application/zip', 'gz' => 'application/gzip',
    'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mp3' => 'audio/mpeg', 'wasm' => 'application/wasm',
];
const HUELLA = '/[.-](?=[A-Za-z0-9_]*\d)(?=[A-Za-z0-9_]*[A-Za-z])[A-Za-z0-9_]{8,}\.[A-Za-z0-9]+$/';
const INMUTABLE = 'public, max-age=31536000, immutable';

function tipo_de(string $nombre): string
{
    $punto = strrpos($nombre, '.');
    return $punto === false ? 'application/octet-stream' : MIME[strtolower(substr($nombre, $punto + 1))] ?? 'application/octet-stream';
}

final class Tramo
{
    public const TROZO = 65536;

    public function __construct(private readonly string $ruta, private int $desde, public int $resta, private readonly array $huella)
    {
    }

    public function leer(int $maximo): string
    {
        $n = min($maximo, $this->resta);
        $archivo = @fopen($this->ruta, 'rb');
        $visto = $archivo === false ? false : fstat($archivo);
        $datos = $visto !== false && huella($visto) === $this->huella ? stream_get_contents($archivo, $n, $this->desde) : false;
        if ($archivo !== false) {
            fclose($archivo);
        }
        if ($datos === false || strlen($datos) !== $n) {
            throw new RuntimeException("el archivo {$this->ruta} cambió mientras se enviaba");
        }
        $this->desde += $n;
        $this->resta -= $n;
        return $datos;
    }
}

function huella(array $estado): array
{
    return [$estado['ino'], $estado['size'], $estado['mtime']];
}

final class Estaticos
{
    private const EN_MEMORIA = 1 << 20;

    private readonly string $raiz;

    public function __construct(
        string $carpeta,
        private readonly bool $spa = false,
        private readonly string $indice = 'index.html',
        private readonly string $cache = 'no-cache',
        private readonly string $documento = 'no-cache',
    ) {
        $raiz = realpath($carpeta);
        if ($raiz === false || !is_dir($raiz)) {
            throw new InvalidArgumentException("la carpeta de estáticos '$carpeta' no existe");
        }
        $this->raiz = $raiz;
    }

    public function servir(Peticion $peticion): Respuesta
    {
        clearstatcache(true);
        $relativo = rawurldecode($peticion->variable('*') ?? '');
        $ruta = $this->buscar($relativo);
        if ($ruta === null && $this->spa && $this->paraLaPagina($peticion, $relativo)) {
            $ruta = $this->buscar($this->indice);
        }
        return $ruta === null ? Respuesta::texto('no encontrado', 404) : $this->archivo($peticion, $ruta);
    }

    private function buscar(string $relativo): ?string
    {
        if (str_contains($relativo, "\0") || preg_match('~(^|[/\\\\])\.~', $relativo)) {
            return null;
        }
        $ruta = realpath($this->raiz . DIRECTORY_SEPARATOR . $relativo);
        if ($ruta !== false && is_dir($ruta)) {
            $ruta = realpath($ruta . DIRECTORY_SEPARATOR . $this->indice);
        }
        if ($ruta === false || !str_starts_with($ruta, $this->raiz . DIRECTORY_SEPARATOR) || !is_file($ruta)) {
            return null;
        }
        return $ruta;
    }

    private function paraLaPagina(Peticion $peticion, string $relativo): bool
    {
        return !str_contains(basename($relativo), '.') || str_contains($peticion->cabecera('accept') ?? '', 'text/html');
    }

    private function archivo(Peticion $peticion, string $ruta): Respuesta
    {
        $estado = @stat($ruta);
        if ($estado === false) {
            return Respuesta::texto('no encontrado', 404);
        }
        $tamano = $estado['size'];
        $etiqueta = '"' . dechex($tamano) . '-' . dechex($estado['mtime']) . '"';
        $fecha = gmdate('D, d M Y H:i:s', $estado['mtime']) . ' GMT';
        $tipo = tipo_de($ruta);
        $cache = str_starts_with($tipo, 'text/html') ? $this->documento : (preg_match(HUELLA, basename($ruta)) ? INMUTABLE : $this->cache);
        $cabeceras = [['ETag', $etiqueta], ['Last-Modified', $fecha], ['Cache-Control', $cache]];
        if (self::fresca($peticion, $etiqueta, $estado['mtime'])) {
            return new Respuesta(304, $cabeceras);
        }
        $cabeceras = [['Content-Type', $tipo], ['Accept-Ranges', 'bytes'], ...$cabeceras];
        $condicion = $peticion->cabecera('if-range');
        $rango = $condicion === null || $condicion === $etiqueta || $condicion === $fecha ? rango($peticion->cabecera('range'), $tamano) : null;
        if ($rango === false) {
            return new Respuesta(416, [...$cabeceras, ['Content-Range', "bytes */$tamano"]]);
        }
        [$desde, $largo] = $rango ?? [0, $tamano];
        if ($rango !== null) {
            $cabeceras[] = ['Content-Range', "bytes $desde-" . ($desde + $largo - 1) . "/$tamano"];
        }
        $cuerpo = $largo > self::EN_MEMORIA ? new Tramo($ruta, $desde, $largo, huella($estado)) : @file_get_contents($ruta, false, null, $desde, $largo);
        if ($cuerpo === false) {
            return Respuesta::texto('no encontrado', 404);
        }
        return new Respuesta($rango === null ? 200 : 206, $cabeceras, $cuerpo);
    }

    private static function fresca(Peticion $peticion, string $etiqueta, int $modificado): bool
    {
        $pedidas = $peticion->cabecera('if-none-match');
        if ($pedidas !== null) {
            $pedidas = array_map(fn(string $e) => preg_replace('~^W/~', '', trim($e)), explode(',', $pedidas));
            return in_array('*', $pedidas, true) || in_array($etiqueta, $pedidas, true);
        }
        $desde = strtotime($peticion->cabecera('if-modified-since') ?? '');
        return $desde !== false && $modificado <= $desde;
    }
}

function rango(?string $pedido, int $tamano): array|false|null
{
    if ($pedido === null || $tamano === 0 || !preg_match('/^bytes=[ \t]*(\d*)[ \t]*-[ \t]*(\d*)[ \t]*$/i', $pedido, $m) || $m[1] . $m[2] === '') {
        return null;
    }
    [, $desde, $hasta] = $m;
    if ($desde === '') {
        $ultimos = (int) $hasta;
        return $ultimos === 0 ? false : [max(0, $tamano - $ultimos), min($ultimos, $tamano)];
    }
    $desde = (int) $desde;
    if ($hasta !== '' && (int) $hasta < $desde) {
        return null;
    }
    $hasta = $hasta === '' ? $tamano - 1 : min((int) $hasta, $tamano - 1);
    return $desde >= $tamano ? false : [$desde, $hasta - $desde + 1];
}
