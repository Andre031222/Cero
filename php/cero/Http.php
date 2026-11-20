<?php

namespace Cero;

final class Http
{
    public const METODOS = ['GET', 'HEAD', 'POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS', 'TRACE'];
    public const LINEA = 8192;
    public const CABECERAS = 100;
    public const CABEZA = 65536;
    public const CUERPO = 10 * 1024 * 1024;
    public const TOKEN = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/';
    private const CONTROL = '/[\x00-\x08\x0a-\x1f\x7f]/';

    public static function cabeza(string $entrada): ?array
    {
        $inicio = str_starts_with($entrada, "\r\n") ? 2 : 0;
        $fin = strpos($entrada, "\r\n\r\n", $inicio);
        $cabeza = $fin === false ? substr($entrada, $inicio) : substr($entrada, $inicio, $fin - $inicio);
        if (preg_match('/\r(?!\n|$)|(?<!\r)\n/', $cabeza)) {
            throw new Rechazo(400, 'la línea no termina en CRLF');
        }
        if ($fin === false) {
            $primera = strpos($cabeza, "\n");
            if (strlen($cabeza) > self::CABEZA || ($primera === false && strlen($cabeza) > self::LINEA)) {
                throw new Rechazo(431, 'cabecera demasiado larga');
            }
            return null;
        }
        if (strlen($cabeza) > self::CABEZA) {
            throw new Rechazo(431, 'cabecera demasiado larga');
        }
        $lineas = explode("\r\n", $cabeza);
        $linea = array_shift($lineas);
        if (strlen($linea) > self::LINEA) {
            throw new Rechazo(431, 'línea de petición demasiado larga');
        }
        $partes = explode(' ', $linea);
        if (count($partes) !== 3 || in_array('', $partes, true)) {
            throw new Rechazo(400, 'línea de petición mal formada');
        }
        [$verbo, $destino, $version] = $partes;
        if (!preg_match(self::TOKEN, $verbo)) {
            throw new Rechazo(400, 'método mal formado');
        }
        if (!preg_match('/^HTTP\/[0-9]\.[0-9]$/', $version)) {
            throw new Rechazo(400, 'versión mal formada');
        }
        if ($version !== 'HTTP/1.1' && $version !== 'HTTP/1.0') {
            throw new Rechazo(505, 'versión no admitida');
        }
        if (!in_array($verbo, self::METODOS, true)) {
            throw new Rechazo(501, 'método no implementado');
        }
        [$camino, $consulta] = self::destino($verbo, $destino);
        if (count($lineas) > self::CABECERAS) {
            throw new Rechazo(431, 'demasiadas cabeceras');
        }
        $cabeceras = [];
        foreach ($lineas as $l) {
            if (strlen($l) > self::LINEA) {
                throw new Rechazo(431, 'cabecera demasiado larga');
            }
            if ($l === '' || $l[0] === ' ' || $l[0] === "\t") {
                throw new Rechazo(400, 'cabecera plegada');
            }
            $dos = strpos($l, ':');
            if ($dos === false || !preg_match(self::TOKEN, substr($l, 0, $dos))) {
                throw new Rechazo(400, 'nombre de cabecera mal formado');
            }
            $valor = trim(substr($l, $dos + 1), " \t");
            if (preg_match(self::CONTROL, $valor)) {
                throw new Rechazo(400, 'valor de cabecera con caracteres de control');
            }
            $cabeceras[] = [strtolower(substr($l, 0, $dos)), $valor];
        }
        $peticion = new Peticion($verbo, $destino, $camino, $consulta, $version, $cabeceras);
        $hosts = count($peticion->todas('host'));
        if ($hosts > 1 || ($version === 'HTTP/1.1' && $hosts === 0)) {
            throw new Rechazo(400, 'Host ausente o duplicado');
        }
        return [$peticion, $fin + 4];
    }

    private static function destino(string $verbo, string $destino): array
    {
        if ($destino === '*') {
            if ($verbo !== 'OPTIONS') {
                throw new Rechazo(400, 'el destino * solo vale para OPTIONS');
            }
            return ['*', ''];
        }
        if (!preg_match('/^[\x21-\x7e]+$/', $destino)) {
            throw new Rechazo(400, 'destino con caracteres no admitidos');
        }
        if (preg_match('/^https?:\/\/[^\/?#]*(.*)$/i', $destino, $m)) {
            $destino = $m[1] === '' || $m[1][0] !== '/' ? '/' . $m[1] : $m[1];
        }
        if ($destino[0] !== '/') {
            throw new Rechazo(400, 'destino mal formado');
        }
        $destino = explode('#', $destino, 2)[0];
        [$camino, $consulta] = array_pad(explode('?', $destino, 2), 2, '');
        return [$camino, $consulta];
    }

    public static function tamano(string $cifras, int $base, int $limite): int
    {
        $cifras = ltrim($cifras, '0');
        if (strlen($cifras) > 15 || ($valor = (int) ($base === 16 ? hexdec($cifras ?: '0') : $cifras)) > $limite) {
            throw new Rechazo(413, 'cuerpo demasiado grande');
        }
        return $valor;
    }

    public static function encuadre(Peticion $peticion, int $limite): int|string
    {
        $codificaciones = $peticion->todas('transfer-encoding');
        $longitudes = $peticion->todas('content-length');
        if (!$codificaciones) {
            if (!$longitudes) {
                return 0;
            }
            $valores = array_unique(array_map(fn($v) => trim($v, " \t"), explode(',', implode(',', $longitudes))));
            if (count($valores) !== 1 || !preg_match('/^[0-9]+$/', $valores[0])) {
                throw new Rechazo(400, 'Content-Length inválido');
            }
            return self::tamano($valores[0], 10, $limite);
        }
        if ($longitudes) {
            throw new Rechazo(400, 'Content-Length y Transfer-Encoding juntos');
        }
        $lista = array_map(fn($c) => strtolower(trim($c, " \t")), explode(',', implode(',', $codificaciones)));
        if (end($lista) !== 'chunked' || count(array_keys($lista, 'chunked', true)) !== 1) {
            throw new Rechazo(400, 'chunked debe ser la última codificación');
        }
        if ($lista !== ['chunked']) {
            throw new Rechazo(501, 'codificación de transferencia no implementada');
        }
        return 'chunked';
    }
}

final class Trozos
{
    public string $cuerpo = '';
    private string $fase = 'tamano';
    private int $resta = 0;
    private int $trailers = 0;

    public function __construct(private readonly int $limite)
    {
    }

    public function comer(string $entrada, int &$desde): bool
    {
        $largo = strlen($entrada);
        while ($desde < $largo) {
            if ($this->fase === 'datos') {
                $tomar = min($this->resta, $largo - $desde);
                $this->cuerpo .= substr($entrada, $desde, $tomar);
                $desde += $tomar;
                $this->resta -= $tomar;
                if ($this->resta === 0) {
                    $this->fase = 'cierre';
                }
                continue;
            }
            if ($this->fase === 'cierre') {
                if ($largo - $desde < 2) {
                    return false;
                }
                if (substr($entrada, $desde, 2) !== "\r\n") {
                    throw new Rechazo(400, 'trozo sin CRLF al final');
                }
                $desde += 2;
                $this->fase = 'tamano';
                continue;
            }
            $linea = $this->linea($entrada, $desde);
            if ($linea === null) {
                return false;
            }
            if ($this->fase === 'trailers') {
                if ($linea === '') {
                    return true;
                }
                if (++$this->trailers > Http::CABECERAS) {
                    throw new Rechazo(431, 'demasiados trailers');
                }
                continue;
            }
            [$tamano, $extension] = array_pad(explode(';', $linea, 2), 2, '');
            $tamano = rtrim($tamano, " \t");
            if (!preg_match('/^[0-9A-Fa-f]+$/', $tamano) || preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $extension)) {
                throw new Rechazo(400, 'línea de trozo mal formada');
            }
            $this->resta = Http::tamano($tamano, 16, $this->limite - strlen($this->cuerpo));
            $this->fase = $this->resta === 0 ? 'trailers' : 'datos';
        }
        return false;
    }

    private function linea(string $entrada, int &$desde): ?string
    {
        $fin = strpos($entrada, "\n", $desde);
        if ($fin === false) {
            if (strlen($entrada) - $desde > Http::LINEA) {
                throw new Rechazo(400, 'línea de trozo demasiado larga');
            }
            return null;
        }
        if ($fin - $desde > Http::LINEA || $fin === $desde || $entrada[$fin - 1] !== "\r") {
            throw new Rechazo(400, 'la línea no termina en CRLF');
        }
        $linea = substr($entrada, $desde, $fin - $desde - 1);
        $desde = $fin + 1;
        return $linea;
    }
}
