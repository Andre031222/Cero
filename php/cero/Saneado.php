<?php

namespace Cero;

const PERMITIDAS = ['p', 'b', 'i', 'em', 'strong', 'a', 'ul', 'ol', 'li', 'br', 'code', 'pre', 'blockquote', 'div', 'span'];
const DE_ENLACE = ['href', 'title'];
const ESQUEMAS = ['http', 'https', 'mailto'];
const CON_CONTENIDO = ['script', 'style', 'template', 'iframe', 'frameset', 'object', 'applet', 'svg', 'math', 'noscript', 'noembed', 'noframes', 'xmp', 'plaintext', 'textarea', 'select', 'title'];
const HONDURA = 100;
const PIEZA = '~\G(?:<!--|<(/?)([a-zA-Z][^\s/>]*+)((?:[\s/]*+[^\s/>][^\s/>=]*+(?:\s*+=\s*+(?:"[^"]*+"?|\'[^\']*+\'?|[^\s>]*+))?){0,64}+[\s/]*+)(>|\z)|<[a-zA-Z][^>]*+>?|<[!?/][^>]*+>?|[^<]++|<)~s';
const ATRIBUTO = '~([^\s/>][^\s/>=]*+)(?:\s*+=\s*+(?:"([^"]*+)"?|\'([^\']*+)\'?|([^\s>]*+)))?~';
const RESERVADOS = ['con', 'prn', 'aux', 'nul', 'com1', 'com2', 'com3', 'com4', 'com5', 'com6', 'com7', 'com8', 'com9', 'lpt1', 'lpt2', 'lpt3', 'lpt4', 'lpt5', 'lpt6', 'lpt7', 'lpt8', 'lpt9'];

function sanear_html(string $html): string
{
    return sanear($html, true);
}

function sanear_texto(string $html): string
{
    return sanear($html, false);
}

function sanear_nombre(string $nombre, bool $unicode = false): string
{
    $base = substr(strrchr('/' . strtr($nombre, '\\', '/'), '/'), 1);
    $patron = $unicode && preg_match('//u', $base) ? '/[^\p{L}\p{M}\p{N}._-]+/u' : '/[^A-Za-z0-9._-]+/';
    $limpio = preg_replace('/^_+(?=\.[A-Za-z0-9]+$)/', 'archivo', preg_replace($patron, '_', $base));
    $limpio = trim($limpio, '._');
    if ($limpio === '') {
        return 'archivo';
    }
    if (in_array(strtolower(explode('.', $limpio)[0]), RESERVADOS, true)) {
        $limpio = "_$limpio";
    }
    $limpio = substr($limpio, 0, 255);
    while (!preg_match('//u', $limpio)) {
        $limpio = substr($limpio, 0, -1);
    }
    return $limpio;
}

function sanear(string $html, bool $marcado): string
{
    $salida = '';
    $abiertas = [];
    $cuantas = [];
    $largo = strlen($html);
    $pos = 0;
    while ($pos < $largo) {
        if (!preg_match(PIEZA, $html, $m, PREG_UNMATCHED_AS_NULL, $pos)) {
            $siguiente = strpos($html, '<', $pos + 1);
            $pos = $siguiente === false ? $largo : $siguiente;
            continue;
        }
        $pos += strlen($m[0]);
        if ($m[0] === '<!--') {
            $fin = strpos($html, '-->', $pos);
            $pos = $fin === false ? $largo : $fin + 3;
            continue;
        }
        if ($m[2] === null) {
            if ($m[0] === '<' || $m[0][0] !== '<') {
                $salida .= htmlspecialchars($m[0], ENT_NOQUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8', false);
            }
            continue;
        }
        $nombre = strtolower($m[2]);
        if ($m[4] !== '>' || $m[1] === '/' && !isset($cuantas[$nombre])) {
            continue;
        }
        if ($m[1] === '/') {
            do {
                $cima = array_pop($abiertas);
                $salida .= "</$cima>";
                if (--$cuantas[$cima] === 0) {
                    unset($cuantas[$cima]);
                }
            } while ($cima !== $nombre);
        } elseif (in_array($nombre, CON_CONTENIDO, true)) {
            $pos = cierre($html, $nombre, $pos);
        } elseif ($marcado && in_array($nombre, PERMITIDAS, true) && ($nombre === 'br' || count($abiertas) < HONDURA)) {
            $salida .= "<$nombre" . ($nombre === 'a' ? atributos_de_enlace($m[3]) : '') . '>';
            if ($nombre === 'br') {
                continue;
            }
            if (str_ends_with(rtrim($m[3]), '/')) {
                $salida .= "</$nombre>";
                continue;
            }
            $abiertas[] = $nombre;
            $cuantas[$nombre] = ($cuantas[$nombre] ?? 0) + 1;
        }
    }
    while ($abiertas) {
        $salida .= '</' . array_pop($abiertas) . '>';
    }
    return $salida;
}

function cierre(string $html, string $nombre, int $desde): int
{
    $largo = strlen($html);
    while (($fin = stripos($html, "</$nombre", $desde)) !== false) {
        $desde = $fin + strlen($nombre) + 2;
        if ($desde >= $largo || strpbrk($html[$desde], " \t\n\f\r/>") !== false) {
            return $fin;
        }
    }
    return $largo;
}

function atributos_de_enlace(string $crudos): string
{
    preg_match_all(ATRIBUTO, $crudos, $pares, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
    $vistos = [];
    $salida = '';
    foreach ($pares as $par) {
        $nombre = strtolower($par[1]);
        if (isset($vistos[$nombre])) {
            continue;
        }
        $vistos[$nombre] = true;
        $valor = html_entity_decode($par[2] ?? $par[3] ?? $par[4] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (in_array($nombre, DE_ENLACE, true) && ($nombre !== 'href' || enlace_seguro($valor))) {
            $salida .= " $nombre=\"" . htmlspecialchars($valor, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8') . '"';
        }
    }
    return $salida;
}

function enlace_seguro(string $destino): bool
{
    $limpio = strtolower(preg_replace('/[\x00-\x20\x7f]+/', '', $destino));
    return !preg_match('/^([a-z][a-z0-9+.-]*):/', $limpio, $esquema) || in_array($esquema[1], ESQUEMAS, true);
}
