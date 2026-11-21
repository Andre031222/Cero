<?php

namespace Cero;

const COMPRIMIBLES = '~^(text/|application/(json|javascript|xml|xhtml\+xml|wasm)\b|image/svg\+xml|[a-z]+/[a-z0-9.+-]+\+(json|xml)\b)~i';

function comprimida(Peticion $peticion, Respuesta $respuesta, int $desde): Respuesta
{
    $cabeceras = array_change_key_case(array_column($respuesta->cabeceras, 1, 0));
    if ($desde <= 0 || !is_string($respuesta->cuerpo) || strlen($respuesta->cuerpo) < $desde || $respuesta->estado !== 200
        || isset($cabeceras['content-encoding']) || isset($cabeceras['content-range'])
        || !preg_match(COMPRIMIBLES, $cabeceras['content-type'] ?? '') || !extension_loaded('zlib')) {
        return $respuesta;
    }
    $variada = sumar($respuesta, [['Vary', 'Accept-Encoding']]);
    if (!acepta_gzip($peticion->cabecera('accept-encoding'))) {
        return $variada;
    }
    $comprimido = gzencode($respuesta->cuerpo, 6);
    if (strlen($comprimido) >= strlen($respuesta->cuerpo)) {
        return $variada;
    }
    $cabeceras = array_map(fn($c) => strcasecmp($c[0], 'ETag') === 0 && !str_starts_with($c[1], 'W/') ? [$c[0], "W/$c[1]"] : $c, $variada->cabeceras);
    return new Respuesta(200, [...$cabeceras, ['Content-Encoding', 'gzip']], $comprimido);
}

function acepta_gzip(?string $cabecera): bool
{
    $pesos = [];
    foreach (fichas($cabecera) as $ficha) {
        $partes = array_map('trim', explode(';', $ficha));
        $peso = 1.0;
        foreach (array_slice($partes, 1) as $parametro) {
            if (preg_match('/^q\s*=\s*([01](\.\d{0,3})?)$/', $parametro, $m)) {
                $peso = (float) $m[1];
            }
        }
        $pesos[$partes[0]] = $peso;
    }
    return ($pesos['gzip'] ?? $pesos['x-gzip'] ?? $pesos['*'] ?? 0) > 0;
}
