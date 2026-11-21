<?php

namespace Cero;

const PARTES = 256;
const CABEZA_DE_PARTE = 8192;

final class Parte
{
    public function __construct(
        public readonly string $nombre,
        public readonly ?string $archivo,
        public readonly string $tipo,
        private readonly string $cuerpo,
        private readonly int $desde,
        public readonly int $tamano,
    ) {
    }

    public function contenido(): string
    {
        return substr($this->cuerpo, $this->desde, $this->tamano);
    }
}

function partes(Peticion $peticion): array
{
    if ($peticion->tipo() !== 'multipart/form-data') {
        throw new Rechazo(415, 'la petición no es multipart/form-data');
    }
    $limite = '--' . frontera($peticion->cabecera('content-type'));
    $cuerpo = $peticion->cuerpo;
    $cursor = str_starts_with($cuerpo, $limite) ? 0 : strpos($cuerpo, "\r\n$limite");
    if ($cursor === false) {
        throw new Rechazo(400, 'multipart sin delimitador inicial');
    }
    $cursor += ($cursor === 0 ? 0 : 2) + strlen($limite);
    $partes = [];
    while (substr($cuerpo, $cursor, 2) !== '--') {
        $cursor += strspn($cuerpo, " \t", $cursor);
        if (substr($cuerpo, $cursor, 2) !== "\r\n") {
            throw new Rechazo(400, 'delimitador multipart mal formado');
        }
        $fin = strpos(substr($cuerpo, $cursor, CABEZA_DE_PARTE + 4), "\r\n\r\n");
        if ($fin === false) {
            throw new Rechazo(400, 'parte multipart sin cabeceras o con cabeceras demasiado largas');
        }
        $fin += $cursor;
        $siguiente = strpos($cuerpo, "\r\n$limite", $fin + 4);
        if ($siguiente === false) {
            throw new Rechazo(400, 'parte multipart sin delimitador de cierre');
        }
        if (count($partes) === PARTES) {
            throw new Rechazo(413, 'demasiadas partes en el multipart');
        }
        $partes[] = parte(substr($cuerpo, $cursor + 2, max(0, $fin - $cursor - 2)), $cuerpo, $fin + 4, $siguiente - $fin - 4);
        $cursor = $siguiente + 2 + strlen($limite);
    }
    return $partes;
}

function frontera(string $tipo): string
{
    if (!preg_match('/;\s*boundary\s*=\s*(?:"([^"]+)"|([^\s;"]+))/i', $tipo, $m)) {
        throw new Rechazo(400, 'multipart sin boundary');
    }
    $frontera = $m[1] !== '' ? $m[1] : $m[2];
    if (strlen($frontera) > 70 || !preg_match("/^[0-9A-Za-z'()+_,.\/:=? -]*[0-9A-Za-z'()+_,.\/:=?-]$/", $frontera)) {
        throw new Rechazo(400, 'boundary mal formado');
    }
    return $frontera;
}

function parte(string $cabeza, string $cuerpo, int $desde, int $tamano): Parte
{
    $disposicion = null;
    $tipo = 'text/plain';
    foreach ($cabeza === '' ? [] : explode("\r\n", $cabeza) as $linea) {
        $dos = strpos($linea, ':');
        if ($dos === false || !preg_match(Http::TOKEN, substr($linea, 0, $dos)) || preg_match(Http::CONTROL, $linea)) {
            throw new Rechazo(400, 'cabecera de parte mal formada');
        }
        $valor = trim(substr($linea, $dos + 1), " \t");
        match (strtolower(substr($linea, 0, $dos))) {
            'content-disposition' => $disposicion = $valor,
            'content-type' => $tipo = $valor,
            default => null,
        };
    }
    $parametros = $disposicion !== null && preg_match('/^form-data\s*(;.*)?$/i', $disposicion, $m) ? parametros($m[1] ?? '') : [];
    if (!isset($parametros['name'])) {
        throw new Rechazo(400, 'parte multipart sin Content-Disposition: form-data con nombre');
    }
    $archivo = $parametros['filename'] ?? null;
    return new Parte($parametros['name'], $archivo === null ? null : sanear_nombre($archivo, true), $tipo, $cuerpo, $desde, $tamano);
}

function parametros(string $lista): array
{
    preg_match_all('/;\s*([^\s=;]+)\s*=\s*(?:"((?:[^"\\\\]|\\\\.)*)"|([^\s;]*))/', $lista, $pares, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
    $parametros = [];
    foreach ($pares as $par) {
        $parametros[strtolower($par[1])] ??= $par[2] === null ? $par[3] : preg_replace('/\\\\(.)/s', '$1', $par[2]);
    }
    return $parametros;
}
