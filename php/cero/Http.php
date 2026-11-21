<?php

namespace Cero;

final class Http
{
    public const METODOS = ['GET', 'HEAD', 'POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS', 'TRACE'];
    public const LINEA = 8192;
    public const CABECERAS = 100;
    private const CABEZA = 65536;
    public const CUERPO = 10 * 1024 * 1024;
    public const TOKEN = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/';
    public const CONTROL = '/[\x00-\x08\x0a-\x1f\x7f]/';

    public static function cabeza(string $entrada): ?array
    {
        $inicio = str_starts_with($entrada, "\r\n") ? 2 : 0;
        $fin = strpos($entrada, "\r\n\r\n", $inicio);
        $cabeza = $fin === false ? substr($entrada, $inicio) : substr($entrada, $inicio, $fin - $inicio);
        if (preg_match('/\r(?!\n|$)|(?<!\r)\n/', $cabeza)) {
            throw new Rechazo(400, 'la línea no termina en CRLF');
        }
        if (strlen($cabeza) > self::CABEZA || ($fin === false && !str_contains($cabeza, "\n") && strlen($cabeza) > self::LINEA)) {
            throw new Rechazo(431, 'cabecera demasiado larga');
        }
        if ($fin === false) {
            return null;
        }
        $lineas = explode("\r\n", $cabeza);
        [$verbo, $destino, $version] = self::linea(array_shift($lineas));
        [$camino, $consulta] = self::destino($verbo, $destino);
        $peticion = new Peticion($verbo, $destino, $camino, $consulta, $version, self::campos($lineas));
        $hosts = count($peticion->todas('host'));
        if ($hosts > 1 || ($version === 'HTTP/1.1' && $hosts === 0)) {
            throw new Rechazo(400, 'Host ausente o duplicado');
        }
        return [$peticion, $fin + 4];
    }

    private static function linea(string $linea): array
    {
        if (strlen($linea) > self::LINEA) {
            throw new Rechazo(431, 'línea de petición demasiado larga');
        }
        $partes = explode(' ', $linea);
        if (count($partes) !== 3 || in_array('', $partes, true)) {
            throw new Rechazo(400, 'línea de petición mal formada');
        }
        self::token($partes[0]);
        if (!preg_match('/^HTTP\/[0-9]\.[0-9]$/', $partes[2])) {
            throw new Rechazo(400, 'versión mal formada');
        }
        if ($partes[2] !== 'HTTP/1.1' && $partes[2] !== 'HTTP/1.0') {
            throw new Rechazo(505, 'versión no admitida');
        }
        return $partes;
    }

    private static function campos(array $lineas): array
    {
        if (count($lineas) > self::CABECERAS) {
            throw new Rechazo(431, 'demasiadas cabeceras');
        }
        $campos = [];
        foreach ($lineas as $linea) {
            if (strlen($linea) > self::LINEA) {
                throw new Rechazo(431, 'cabecera demasiado larga');
            }
            if ($linea === '' || $linea[0] === ' ' || $linea[0] === "\t") {
                throw new Rechazo(400, 'cabecera plegada');
            }
            $dos = strpos($linea, ':');
            if ($dos === false || !preg_match(self::TOKEN, substr($linea, 0, $dos))) {
                throw new Rechazo(400, 'nombre de cabecera mal formado');
            }
            $valor = trim(substr($linea, $dos + 1), " \t");
            if (preg_match(self::CONTROL, $valor)) {
                throw new Rechazo(400, 'valor de cabecera con caracteres de control');
            }
            $campos[] = [strtolower(substr($linea, 0, $dos)), $valor];
        }
        return $campos;
    }

    public static function token(string $verbo): void
    {
        if (!preg_match(self::TOKEN, $verbo)) {
            throw new Rechazo(400, 'método mal formado');
        }
    }

    public static function destino(string $verbo, string $destino): array
    {
        if (!in_array($verbo, self::METODOS, true)) {
            throw new Rechazo(501, 'método no implementado');
        }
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
        return array_pad(explode('?', explode('#', $destino, 2)[0], 2), 2, '');
    }

    public static function longitud(array $valores): ?string
    {
        $distintos = array_unique(array_map(fn($v) => trim($v, " \t"), explode(',', implode(',', $valores))));
        return count($distintos) === 1 && preg_match('/^[0-9]+$/', $distintos[0]) ? $distintos[0] : null;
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
            return self::tamano(self::longitud($longitudes) ?? throw new Rechazo(400, 'Content-Length inválido'), 10, $limite);
        }
        if ($longitudes) {
            throw new Rechazo(400, 'Content-Length y Transfer-Encoding juntos');
        }
        $lista = fichas(implode(',', $codificaciones));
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
            if (!preg_match('/^[0-9A-Fa-f]+$/', $tamano) || preg_match(Http::CONTROL, $extension)) {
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
