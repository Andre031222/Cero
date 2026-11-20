<?php

namespace Cero;

final class Hpack
{
    public const CAMPOS = 256;
    private const ESTATICA = [
        [':authority', ''],
        [':method', 'GET'],
        [':method', 'POST'],
        [':path', '/'],
        [':path', '/index.html'],
        [':scheme', 'http'],
        [':scheme', 'https'],
        [':status', '200'],
        [':status', '204'],
        [':status', '206'],
        [':status', '304'],
        [':status', '400'],
        [':status', '404'],
        [':status', '500'],
        ['accept-charset', ''],
        ['accept-encoding', 'gzip, deflate'],
        ['accept-language', ''],
        ['accept-ranges', ''],
        ['accept', ''],
        ['access-control-allow-origin', ''],
        ['age', ''],
        ['allow', ''],
        ['authorization', ''],
        ['cache-control', ''],
        ['content-disposition', ''],
        ['content-encoding', ''],
        ['content-language', ''],
        ['content-length', ''],
        ['content-location', ''],
        ['content-range', ''],
        ['content-type', ''],
        ['cookie', ''],
        ['date', ''],
        ['etag', ''],
        ['expect', ''],
        ['expires', ''],
        ['from', ''],
        ['host', ''],
        ['if-match', ''],
        ['if-modified-since', ''],
        ['if-none-match', ''],
        ['if-range', ''],
        ['if-unmodified-since', ''],
        ['last-modified', ''],
        ['link', ''],
        ['location', ''],
        ['max-forwards', ''],
        ['proxy-authenticate', ''],
        ['proxy-authorization', ''],
        ['range', ''],
        ['referer', ''],
        ['refresh', ''],
        ['retry-after', ''],
        ['server', ''],
        ['set-cookie', ''],
        ['strict-transport-security', ''],
        ['transfer-encoding', ''],
        ['user-agent', ''],
        ['vary', ''],
        ['via', ''],
        ['www-authenticate', ''],
    ];
    private const CODIGO = [
        0x1ff8, 0x7fffd8, 0xfffffe2, 0xfffffe3, 0xfffffe4, 0xfffffe5, 0xfffffe6, 0xfffffe7, 0xfffffe8, 0xffffea,
        0x3ffffffc, 0xfffffe9, 0xfffffea, 0x3ffffffd, 0xfffffeb, 0xfffffec, 0xfffffed, 0xfffffee, 0xfffffef, 0xffffff0,
        0xffffff1, 0xffffff2, 0x3ffffffe, 0xffffff3, 0xffffff4, 0xffffff5, 0xffffff6, 0xffffff7, 0xffffff8, 0xffffff9,
        0xffffffa, 0xffffffb, 0x14, 0x3f8, 0x3f9, 0xffa, 0x1ff9, 0x15, 0xf8, 0x7fa,
        0x3fa, 0x3fb, 0xf9, 0x7fb, 0xfa, 0x16, 0x17, 0x18, 0x0, 0x1,
        0x2, 0x19, 0x1a, 0x1b, 0x1c, 0x1d, 0x1e, 0x1f, 0x5c, 0xfb,
        0x7ffc, 0x20, 0xffb, 0x3fc, 0x1ffa, 0x21, 0x5d, 0x5e, 0x5f, 0x60,
        0x61, 0x62, 0x63, 0x64, 0x65, 0x66, 0x67, 0x68, 0x69, 0x6a,
        0x6b, 0x6c, 0x6d, 0x6e, 0x6f, 0x70, 0x71, 0x72, 0xfc, 0x73,
        0xfd, 0x1ffb, 0x7fff0, 0x1ffc, 0x3ffc, 0x22, 0x7ffd, 0x3, 0x23, 0x4,
        0x24, 0x5, 0x25, 0x26, 0x27, 0x6, 0x74, 0x75, 0x28, 0x29,
        0x2a, 0x7, 0x2b, 0x76, 0x2c, 0x8, 0x9, 0x2d, 0x77, 0x78,
        0x79, 0x7a, 0x7b, 0x7ffe, 0x7fc, 0x3ffd, 0x1ffd, 0xffffffc, 0xfffe6, 0x3fffd2,
        0xfffe7, 0xfffe8, 0x3fffd3, 0x3fffd4, 0x3fffd5, 0x7fffd9, 0x3fffd6, 0x7fffda, 0x7fffdb, 0x7fffdc,
        0x7fffdd, 0x7fffde, 0xffffeb, 0x7fffdf, 0xffffec, 0xffffed, 0x3fffd7, 0x7fffe0, 0xffffee, 0x7fffe1,
        0x7fffe2, 0x7fffe3, 0x7fffe4, 0x1fffdc, 0x3fffd8, 0x7fffe5, 0x3fffd9, 0x7fffe6, 0x7fffe7, 0xffffef,
        0x3fffda, 0x1fffdd, 0xfffe9, 0x3fffdb, 0x3fffdc, 0x7fffe8, 0x7fffe9, 0x1fffde, 0x7fffea, 0x3fffdd,
        0x3fffde, 0xfffff0, 0x1fffdf, 0x3fffdf, 0x7fffeb, 0x7fffec, 0x1fffe0, 0x1fffe1, 0x3fffe0, 0x1fffe2,
        0x7fffed, 0x3fffe1, 0x7fffee, 0x7fffef, 0xfffea, 0x3fffe2, 0x3fffe3, 0x3fffe4, 0x7ffff0, 0x3fffe5,
        0x3fffe6, 0x7ffff1, 0x3ffffe0, 0x3ffffe1, 0xfffeb, 0x7fff1, 0x3fffe7, 0x7ffff2, 0x3fffe8, 0x1ffffec,
        0x3ffffe2, 0x3ffffe3, 0x3ffffe4, 0x7ffffde, 0x7ffffdf, 0x3ffffe5, 0xfffff1, 0x1ffffed, 0x7fff2, 0x1fffe3,
        0x3ffffe6, 0x7ffffe0, 0x7ffffe1, 0x3ffffe7, 0x7ffffe2, 0xfffff2, 0x1fffe4, 0x1fffe5, 0x3ffffe8, 0x3ffffe9,
        0xffffffd, 0x7ffffe3, 0x7ffffe4, 0x7ffffe5, 0xfffec, 0xfffff3, 0xfffed, 0x1fffe6, 0x3fffe9, 0x1fffe7,
        0x1fffe8, 0x7ffff3, 0x3fffea, 0x3fffeb, 0x1ffffee, 0x1ffffef, 0xfffff4, 0xfffff5, 0x3ffffea, 0x7ffff4,
        0x3ffffeb, 0x7ffffe6, 0x3ffffec, 0x3ffffed, 0x7ffffe7, 0x7ffffe8, 0x7ffffe9, 0x7ffffea, 0x7ffffeb, 0xffffffe,
        0x7ffffec, 0x7ffffed, 0x7ffffee, 0x7ffffef, 0x7fffff0, 0x3ffffee, 0x3fffffff,
    ];
    private const LARGO = [
        13, 23, 28, 28, 28, 28, 28, 28, 28, 24, 30, 28, 28, 30, 28, 28, 28, 28, 28, 28, 28, 28, 30, 28,
        28, 28, 28, 28, 28, 28, 28, 28, 6, 10, 10, 12, 13, 6, 8, 11, 10, 10, 8, 11, 8, 6, 6, 6,
        5, 5, 5, 6, 6, 6, 6, 6, 6, 6, 7, 8, 15, 6, 12, 10, 13, 6, 7, 7, 7, 7, 7, 7,
        7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 8, 7, 8, 13, 19, 13, 14, 6,
        15, 5, 6, 5, 6, 5, 6, 6, 6, 5, 7, 7, 6, 6, 6, 5, 6, 7, 6, 5, 5, 6, 7, 7,
        7, 7, 7, 15, 11, 14, 13, 28, 20, 22, 20, 20, 22, 22, 22, 23, 22, 23, 23, 23, 23, 23, 24, 23,
        24, 24, 22, 23, 24, 23, 23, 23, 23, 21, 22, 23, 22, 23, 23, 24, 22, 21, 20, 22, 22, 23, 23, 21,
        23, 22, 22, 24, 21, 22, 23, 23, 21, 21, 22, 21, 23, 22, 23, 23, 20, 22, 22, 22, 23, 22, 22, 23,
        26, 26, 20, 19, 22, 23, 22, 25, 26, 26, 26, 27, 27, 26, 24, 25, 19, 21, 26, 27, 27, 26, 27, 24,
        21, 21, 26, 26, 28, 27, 27, 27, 20, 24, 20, 21, 22, 21, 21, 23, 22, 22, 25, 25, 24, 24, 26, 23,
        26, 27, 26, 26, 27, 27, 27, 27, 27, 28, 27, 27, 27, 27, 27, 26, 30,
    ];
    private static ?array $huffman = null;
    private static ?array $exactos = null;
    private static ?array $nombres = null;

    public array $tabla = [];
    public int $ocupado = 0;
    private int $tope;

    public function __construct(private readonly int $maximo = 4096, private readonly int $lista = 16384)
    {
        $this->tope = $maximo;
    }

    public function decodificar(string $bloque): array
    {
        $campos = [];
        $tamano = 0;
        $i = 0;
        $largo = strlen($bloque);
        $alPrincipio = true;
        while ($i < $largo) {
            $octeto = ord($bloque[$i]);
            if ($octeto & 0x80) {
                $campo = $this->buscar(self::entero($bloque, $i, 7));
            } elseif ($octeto & 0x40) {
                $campo = $this->literal($bloque, $i, 6);
                $this->meter($campo);
            } elseif ($octeto & 0x20) {
                if (!$alPrincipio) {
                    throw new FalloH2(Http2::COMPRESION, 'actualización de tabla fuera del principio del bloque');
                }
                $this->redimensionar(self::entero($bloque, $i, 5));
                continue;
            } else {
                $campo = $this->literal($bloque, $i, 4);
            }
            $alPrincipio = false;
            $tamano += strlen($campo[0]) + strlen($campo[1]) + 32;
            $campos[] = $campo;
            if ($tamano > $this->lista) {
                throw new FalloH2(Http2::CALMA, 'la lista de cabeceras se pasa del máximo al expandirse');
            }
            if (count($campos) > self::CAMPOS) {
                throw new FalloH2(Http2::CALMA, 'más campos de los que se admiten');
            }
        }
        return $campos;
    }

    public function redimensionar(int $nuevo): void
    {
        if ($nuevo > $this->maximo) {
            throw new FalloH2(Http2::COMPRESION, 'actualización de tabla mayor que la negociada');
        }
        $this->tope = $nuevo;
        $this->desalojar(0);
    }

    private function meter(array $campo): void
    {
        $coste = strlen($campo[0]) + strlen($campo[1]) + 32;
        $this->desalojar($coste);
        if ($coste <= $this->tope) {
            array_unshift($this->tabla, $campo);
            $this->ocupado += $coste;
        }
    }

    private function desalojar(int $sitio): void
    {
        while ($this->tabla && $this->ocupado + $sitio > $this->tope) {
            [$nombre, $valor] = array_pop($this->tabla);
            $this->ocupado -= strlen($nombre) + strlen($valor) + 32;
        }
    }

    private function buscar(int $indice): array
    {
        $campo = $indice === 0 ? null : self::ESTATICA[$indice - 1] ?? $this->tabla[$indice - 62] ?? null;
        if ($campo === null) {
            throw new FalloH2(Http2::COMPRESION, "índice de HPACK fuera de la tabla: $indice");
        }
        return $campo;
    }

    private function literal(string $bloque, int &$i, int $bits): array
    {
        $indice = self::entero($bloque, $i, $bits);
        $nombre = $indice === 0 ? self::cadena($bloque, $i) : $this->buscar($indice)[0];
        return [$nombre, self::cadena($bloque, $i)];
    }

    private static function entero(string $bloque, int &$i, int $bits): int
    {
        $mascara = (1 << $bits) - 1;
        $valor = ord($bloque[$i++]) & $mascara;
        if ($valor < $mascara) {
            return $valor;
        }
        $desplazamiento = 0;
        do {
            if ($i >= strlen($bloque)) {
                throw new FalloH2(Http2::COMPRESION, 'entero HPACK cortado');
            }
            if ($desplazamiento > 28) {
                throw new FalloH2(Http2::COMPRESION, 'entero HPACK demasiado grande');
            }
            $octeto = ord($bloque[$i++]);
            $valor += ($octeto & 0x7f) << $desplazamiento;
            $desplazamiento += 7;
        } while ($octeto & 0x80);
        return $valor;
    }

    private static function cadena(string $bloque, int &$i): string
    {
        if ($i >= strlen($bloque)) {
            throw new FalloH2(Http2::COMPRESION, 'cadena HPACK cortada');
        }
        $huffman = (ord($bloque[$i]) & 0x80) !== 0;
        $largo = self::entero($bloque, $i, 7);
        if ($i + $largo > strlen($bloque)) {
            throw new FalloH2(Http2::COMPRESION, 'cadena HPACK cortada');
        }
        $crudo = substr($bloque, $i, $largo);
        $i += $largo;
        return $huffman ? self::descomprimir($crudo) : $crudo;
    }

    public static function descomprimir(string $datos): string
    {
        [$destinos, $textos, $finales] = self::$huffman ??= self::tabular();
        $salida = '';
        $nodo = 0;
        $largo = strlen($datos);
        for ($i = 0; $i < $largo; $i++) {
            $salto = $nodo << 8 | ord($datos[$i]);
            $nodo = $destinos[$salto];
            if ($nodo < 0) {
                throw new FalloH2(Http2::COMPRESION, 'EOS dentro de una cadena Huffman');
            }
            $salida .= $textos[$salto];
        }
        if (!isset($finales[$nodo])) {
            throw new FalloH2(Http2::COMPRESION, 'relleno Huffman de ocho bits o más, o que no son unos');
        }
        return $salida;
    }

    private static function tabular(): array
    {
        $arbol = [[0, 0]];
        foreach (self::CODIGO as $simbolo => $codigo) {
            $nodo = 0;
            for ($b = self::LARGO[$simbolo] - 1; $b > 0; $b--) {
                $bit = ($codigo >> $b) & 1;
                if ($arbol[$nodo][$bit] === 0) {
                    $arbol[$nodo][$bit] = count($arbol);
                    $arbol[] = [0, 0];
                }
                $nodo = $arbol[$nodo][$bit];
            }
            $arbol[$nodo][$codigo & 1] = -$simbolo - 1;
        }
        $finales = [0 => true];
        for ($nodo = 0, $bits = 0; $bits < 7 && $arbol[$nodo][1] > 0; $bits++) {
            $finales[$nodo = $arbol[$nodo][1]] = true;
        }
        $destinos = $textos = [];
        foreach (array_keys($arbol) as $desde) {
            for ($octeto = 0; $octeto < 256; $octeto++) {
                $nodo = $desde;
                $texto = '';
                for ($b = 7; $b >= 0 && $nodo >= 0; $b--) {
                    $siguiente = $arbol[$nodo][($octeto >> $b) & 1];
                    if ($siguiente > 0) {
                        $nodo = $siguiente;
                    } elseif ($siguiente === -257) {
                        $nodo = -1;
                    } else {
                        $texto .= chr(-$siguiente - 1);
                        $nodo = 0;
                    }
                }
                $destinos[] = $nodo;
                $textos[] = $texto;
            }
        }
        return [$destinos, $textos, $finales];
    }

    public static function comprimir(string $datos): string
    {
        $salida = '';
        $acumulado = 0;
        $bits = 0;
        $largo = strlen($datos);
        for ($i = 0; $i < $largo; $i++) {
            $simbolo = ord($datos[$i]);
            $acumulado = ($acumulado << self::LARGO[$simbolo]) | self::CODIGO[$simbolo];
            $bits += self::LARGO[$simbolo];
            while ($bits >= 8) {
                $bits -= 8;
                $salida .= chr(($acumulado >> $bits) & 0xff);
            }
            $acumulado &= (1 << $bits) - 1;
        }
        if ($bits > 0) {
            $salida .= chr((($acumulado << (8 - $bits)) | ((1 << (8 - $bits)) - 1)) & 0xff);
        }
        return $salida;
    }

    public static function codificar(array $campos): string
    {
        if (self::$exactos === null) {
            self::$exactos = self::$nombres = [];
            foreach (self::ESTATICA as $i => [$nombre, $valor]) {
                self::$exactos["$nombre\0$valor"] ??= $i + 1;
                self::$nombres[$nombre] ??= $i + 1;
            }
        }
        $salida = '';
        foreach ($campos as [$nombre, $valor]) {
            $exacto = self::$exactos["$nombre\0$valor"] ?? null;
            if ($exacto !== null) {
                $salida .= self::numero($exacto, 7, 0x80);
                continue;
            }
            $indice = self::$nombres[$nombre] ?? null;
            $salida .= $indice === null ? "\x00" . self::texto($nombre) : self::numero($indice, 4, 0);
            $salida .= self::texto($valor);
        }
        return $salida;
    }

    private static function numero(int $valor, int $bits, int $bandera): string
    {
        $mascara = (1 << $bits) - 1;
        if ($valor < $mascara) {
            return chr($bandera | $valor);
        }
        $salida = chr($bandera | $mascara);
        for ($valor -= $mascara; $valor >= 0x80; $valor >>= 7) {
            $salida .= chr(($valor & 0x7f) | 0x80);
        }
        return $salida . chr($valor);
    }

    private static function texto(string $texto): string
    {
        $comprimido = self::comprimir($texto);
        return strlen($comprimido) < strlen($texto)
            ? self::numero(strlen($comprimido), 7, 0x80) . $comprimido
            : self::numero(strlen($texto), 7, 0) . $texto;
    }

    public static function kraft(): float
    {
        return array_sum(array_map(fn($l) => 2 ** -$l, self::LARGO));
    }

    public static function estatica(): array
    {
        return self::ESTATICA;
    }
}
