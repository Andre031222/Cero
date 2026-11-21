<?php

namespace Cero;

use DateTimeImmutable;
use DateTimeZone;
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
const OCULTO = '~(^|[/\\\\])\.~';
const FECHA_HTTP = 'D, d M Y H:i:s \G\M\T';

function tipo_de(string $nombre): string
{
    $punto = strrpos($nombre, '.');
    return $punto === false ? 'application/octet-stream' : MIME[strtolower(substr($nombre, $punto + 1))] ?? 'application/octet-stream';
}

final class Tramo
{
    public const TROZO = 65536;

    public function __construct(private readonly string $ruta, private readonly int $desde, public readonly int $largo, private readonly array $huella)
    {
    }

    public function leer(int $desde, int $maximo): string
    {
        $n = max(0, min($maximo, $this->largo - $desde));
        $archivo = @fopen($this->ruta, 'rbn');
        $visto = $archivo === false ? false : fstat($archivo);
        $datos = $visto !== false && huella($visto) === $this->huella ? stream_get_contents($archivo, $n, $this->desde + $desde) : false;
        if ($archivo !== false) {
            fclose($archivo);
        }
        if ($datos === false || strlen($datos) !== $n) {
            throw new RuntimeException("el archivo {$this->ruta} no se puede leer o cambió mientras se enviaba");
        }
        return $datos;
    }
}

function huella(array $estado): array
{
    return [$estado['mode'] & 0170000, $estado['ino'], $estado['size'], $estado['mtime']];
}

function largo(string|Tramo $cuerpo): int
{
    return is_string($cuerpo) ? strlen($cuerpo) : $cuerpo->largo;
}

function en_memoria(string|Tramo $cuerpo): int
{
    return is_string($cuerpo) ? strlen($cuerpo) : Tramo::TROZO;
}

function trozo(string|Tramo $cuerpo, int $desde, int $n): string
{
    return is_string($cuerpo) ? substr($cuerpo, $desde, $n) : $cuerpo->leer($desde, $n);
}

function fecha_http(?string $valor): ?int
{
    $fecha = DateTimeImmutable::createFromFormat('!' . FECHA_HTTP, $valor ?? '', new DateTimeZone('UTC'));
    return $fecha !== false && $fecha->format(FECHA_HTTP) === $valor ? $fecha->getTimestamp() : null;
}

final class Estaticos
{
    private const EN_MEMORIA = 1 << 20;

    private readonly string $raiz;

    public function __construct(
        string $carpeta,
        private readonly Gzip $gzip,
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
        return ($ruta === null ? null : $this->archivo($peticion, $ruta)) ?? Respuesta::texto('no encontrado', 404);
    }

    private function buscar(string $relativo): ?string
    {
        if (str_contains($relativo, "\0") || preg_match(OCULTO, $relativo)) {
            return null;
        }
        $ruta = realpath($this->raiz . DIRECTORY_SEPARATOR . $relativo);
        if ($ruta !== false && is_dir($ruta)) {
            $ruta = realpath($ruta . DIRECTORY_SEPARATOR . $this->indice);
        }
        $dentro = $ruta !== false && str_starts_with($ruta, $this->raiz . DIRECTORY_SEPARATOR);
        return $dentro && !preg_match(OCULTO, substr($ruta, strlen($this->raiz))) && is_file($ruta) ? $ruta : null;
    }

    private function paraLaPagina(Peticion $peticion, string $relativo): bool
    {
        return !str_contains(basename($relativo), '.') || str_contains($peticion->cabecera('accept') ?? '', 'text/html');
    }

    private function archivo(Peticion $peticion, string $ruta): ?Respuesta
    {
        $estado = @stat($ruta);
        if ($estado === false) {
            return null;
        }
        $tamano = $estado['size'];
        $fecha = gmdate(FECHA_HTTP, $estado['mtime']);
        $etiqueta = '"' . dechex($tamano) . '-' . dechex($estado['mtime']) . '"';
        $tipo = tipo_de($ruta);
        $cache = str_starts_with($tipo, 'text/html') ? $this->documento : (preg_match(HUELLA, basename($ruta)) ? INMUTABLE : $this->cache);
        $condicion = $peticion->cabecera('if-range');
        $pedido = $condicion === null || $condicion === $etiqueta || $condicion === $fecha ? $peticion->cabecera('range') : null;
        $rango = rango($pedido, $tamano);
        $variante = $this->gzip->aplica($tipo, $tamano, $cache);
        if ($variante && $rango === null && $this->gzip->acepta($peticion)) {
            $etiqueta = "W/$etiqueta";
        }
        $cabeceras = [['ETag', $etiqueta], ['Last-Modified', $fecha], ['Cache-Control', $cache], ...($variante ? [['Vary', 'Accept-Encoding']] : [])];
        if (self::fresca($peticion, $etiqueta, $estado['mtime'])) {
            return new Respuesta(304, $cabeceras);
        }
        $cabeceras = [['Content-Type', $tipo], ['Accept-Ranges', 'bytes'], ...$cabeceras];
        if ($rango === false) {
            return new Respuesta(416, [...$cabeceras, ['Content-Range', "bytes */$tamano"]]);
        }
        [$desde, $largo] = $rango ?? [0, $tamano];
        if ($rango !== null) {
            $cabeceras[] = ['Content-Range', "bytes $desde-" . ($desde + $largo - 1) . "/$tamano"];
        }
        $tramo = new Tramo($ruta, $desde, $largo, huella($estado));
        try {
            $cuerpo = $tramo->leer(0, $largo > self::EN_MEMORIA ? 0 : $largo);
        } catch (RuntimeException) {
            return null;
        }
        return new Respuesta($rango === null ? 200 : 206, $cabeceras, $largo > self::EN_MEMORIA ? $tramo : $cuerpo);
    }

    private static function fresca(Peticion $peticion, string $etiqueta, int $modificado): bool
    {
        $pedidas = $peticion->cabecera('if-none-match');
        if ($pedidas !== null) {
            $pedidas = array_map(fn(string $e) => preg_replace('~^W/~', '', trim($e)), explode(',', $pedidas));
            return in_array('*', $pedidas, true) || in_array(preg_replace('~^W/~', '', $etiqueta), $pedidas, true);
        }
        $desde = fecha_http($peticion->cabecera('if-modified-since'));
        return $desde !== null && $modificado <= $desde;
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
