<?php

namespace Cero;

use Closure;
use InvalidArgumentException;

final class Socket extends Canal
{
    public const TEXTO = 0x1;
    public const BINARIO = 0x2;
    public const CIERRE = 0x8;
    public const PING = 0x9;
    public const PONG = 0xa;
    private const GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';
    private const COMIENZO = '/^(?:[\xc2-\xdf]|\xe0[\xa0-\xbf]?|[\xe1-\xec\xee\xef][\x80-\xbf]?|\xed[\x80-\x9f]?|\xf0(?:[\x90-\xbf][\x80-\xbf]?)?|[\xf1-\xf3](?:[\x80-\xbf][\x80-\xbf]?)?|\xf4(?:[\x80-\x8f][\x80-\xbf]?)?)?$/';

    private ?Closure $alMensaje = null;
    private string $entrada = '';
    private string $mensaje = '';
    private int $tipo = 0;
    private int $validado = 0;
    private bool $sondeado = false;

    public function __construct(Servidor $servidor, Peticion $peticion, Closure $alAbrir, int $tope, private readonly int $maximo, private readonly float $inactividad)
    {
        parent::__construct($servidor, $peticion, $alAbrir, $tope);
    }

    public static function ruta(Servidor $servidor, callable $alAbrir, array|Closure $origenes = [], int $maximo = 1 << 20, int $tope = 1 << 20, float $inactividad = 60): Closure
    {
        positivos(['maximo' => $maximo, 'tope' => $tope, 'inactividad' => $inactividad], ' del WebSocket');
        $admite = is_array($origenes) ? fn(?string $origen, Peticion $p) => self::mismoOrigen($origen, $p, $origenes) : $origenes;
        $alAbrir = $alAbrir(...);
        return function (Peticion $p) use ($servidor, $alAbrir, $admite, $maximo, $tope, $inactividad) {
            $respuesta = self::apreton($p, $admite);
            if ($respuesta->estado === 101) {
                $p->canal = new self($servidor, $p, $alAbrir, $tope, $maximo, $inactividad);
            }
            return $respuesta;
        };
    }

    public static function aceptacion(string $clave): string
    {
        return base64_encode(sha1($clave . self::GUID, true));
    }

    public static function marco(int $codigo, string $carga): string
    {
        $n = strlen($carga);
        $largo = $n < 126 ? chr($n) : ($n < 65536 ? chr(126) . pack('n', $n) : chr(127) . pack('J', $n));
        return chr(0x80 | $codigo) . $largo . $carga;
    }

    public static function difundir(iterable $sockets, string $mensaje, bool $binario = false): int
    {
        if (!$binario && !preg_match('//u', $mensaje)) {
            throw new InvalidArgumentException('un mensaje de texto tiene que ser UTF-8 válido');
        }
        $sockets = is_array($sockets) ? array_values($sockets) : iterator_to_array($sockets, false);
        if (!$sockets) {
            return 0;
        }
        $difusion = new Difusion($sockets[0]->servidor, self::marco($binario ? self::BINARIO : self::TEXTO, $mensaje));
        return $sockets[0]->servidor->aparte(function () use ($sockets, $difusion) {
            $llegan = 0;
            foreach ($sockets as $socket) {
                $llegan += (int) $socket->meter($difusion->marco, $difusion);
            }
            return $llegan;
        });
    }

    public function alMensaje(callable $accion): self
    {
        $this->alMensaje = $accion(...);
        return $this;
    }

    public function enviar(string $mensaje, bool $binario = false): bool
    {
        return self::difundir([$this], $mensaje, $binario) === 1;
    }

    public function ping(string $datos = ''): bool
    {
        if (strlen($datos) > 125) {
            throw new InvalidArgumentException('un ping no lleva más de 125 octetos');
        }
        return $this->meter(self::marco(self::PING, $datos));
    }

    public function cerrar(int $codigo = 1000, string $motivo = ''): void
    {
        if (!self::cerrable($codigo) || strlen($motivo) > 123 || !preg_match('//u', $motivo)) {
            throw new InvalidArgumentException("cierre imposible de enviar: $codigo con un motivo de " . strlen($motivo) . ' octetos');
        }
        $this->romper($codigo, $motivo);
    }

    public function recibir(string $datos, float $ahora): void
    {
        if (!$this->cerrando) {
            $this->entrada .= $datos;
            $this->sondeado = false;
            $this->limiteLectura = $ahora + $this->inactividad;
            $this->avanzar();
        }
        $this->cuadrar();
    }

    protected function aceptar(Respuesta $respuesta, float $ahora): ?string
    {
        return $respuesta->estado === 101 ? $respuesta->cabeza('Upgrade') : null;
    }

    protected function latido(float $ahora): void
    {
        if ($this->sondeado) {
            $this->romper(1001, 'el cliente no responde');
            return;
        }
        $this->sondeado = true;
        $this->limiteLectura = $ahora + $this->inactividad;
        $this->poner(self::marco(self::PING, ''), $ahora);
    }

    public function ocupado(): int
    {
        return parent::ocupado() + strlen($this->entrada) + strlen($this->mensaje);
    }

    protected function romper(int $codigo, string $motivo): void
    {
        if ($this->cerrando) {
            return;
        }
        $this->poner(self::marco(self::CIERRE, $codigo === 1005 ? '' : pack('n', $codigo) . $motivo), reloj());
        $this->entrada = $this->mensaje = '';
        $this->terminar(reloj());
        $this->despedir($codigo, $motivo);
        $this->cuadrar();
    }

    private static function apreton(Peticion $p, Closure $admite): Respuesta
    {
        if ($p->verbo !== 'GET' || $p->version !== 'HTTP/1.1' || !in_array('websocket', fichas($p->cabecera('upgrade')), true)
            || !in_array('upgrade', fichas($p->cabecera('connection')), true)) {
            return Respuesta::texto('no es una petición de cambio a WebSocket', 400);
        }
        $origen = $p->cabecera('origin');
        if (!$admite($origen, $p)) {
            return Respuesta::texto('origen no admitido para WebSocket', 403);
        }
        $claves = $p->todas('sec-websocket-key');
        if (!$claves) {
            return Respuesta::texto('falta Sec-WebSocket-Key', 400);
        }
        if ($p->cabecera('sec-websocket-version') !== '13') {
            return Respuesta::texto('se requiere la versión 13 de WebSocket', 426, [['Sec-WebSocket-Version', '13']]);
        }
        if (count($claves) !== 1 || strlen((string) base64_decode($claves[0], true)) !== 16) {
            return Respuesta::texto('Sec-WebSocket-Key tiene que ser una sola clave de 16 octetos en base64', 400);
        }
        return new Respuesta(101, [['Upgrade', 'websocket'], ['Sec-WebSocket-Accept', self::aceptacion($claves[0])]]);
    }

    private static function mismoOrigen(?string $origen, Peticion $p, array $admitidos): bool
    {
        return $origen === null || $origen === '' || in_array($origen, $admitidos, true)
            || strcasecmp($origen, ($p->segura ? 'https://' : 'http://') . $p->cabecera('host')) === 0;
    }

    private static function cerrable(int $codigo): bool
    {
        return ($codigo >= 1000 && $codigo <= 1003) || ($codigo >= 1007 && $codigo <= 1014) || ($codigo >= 3000 && $codigo <= 4999);
    }

    private function avanzar(): void
    {
        $leido = 0;
        $largo = strlen($this->entrada);
        while (!$this->cerrando && $largo - $leido >= 2) {
            $primero = ord($this->entrada[$leido]);
            $segundo = ord($this->entrada[$leido + 1]);
            [$fin, $codigo, $n] = [($primero & 0x80) !== 0, $primero & 0x0f, $segundo & 0x7f];
            $error = match (true) {
                ($primero & 0x70) !== 0 => 'bits reservados en uso',
                ($segundo & 0x80) === 0 => 'el cliente tiene que enmascarar',
                !in_array($codigo, [0, self::TEXTO, self::BINARIO, self::CIERRE, self::PING, self::PONG], true) => "código de operación desconocido: $codigo",
                $codigo >= self::CIERRE && (!$fin || $n > 125) => 'un marco de control no se fragmenta ni pasa de 125 octetos',
                $codigo === 0 && $this->tipo === 0 => 'continuación sin mensaje que continuar',
                $codigo > 0 && $codigo < self::CIERRE && $this->tipo !== 0 => 'llegó un mensaje nuevo con otro a medias',
                default => null,
            };
            if ($error !== null) {
                $this->romper(1002, $error);
                return;
            }
            $extra = [126 => 2, 127 => 8][$n] ?? 0;
            if ($largo - $leido < 2 + $extra) {
                break;
            }
            $n = match ($extra) {
                2 => unpack('n', $this->entrada, $leido + 2)[1],
                8 => unpack('J', $this->entrada, $leido + 2)[1],
                default => $n,
            };
            if (($extra === 2 && $n < 126) || ($extra === 8 && ($n < 0 || $n <= 0xffff))) {
                $this->romper(1002, 'longitud que no es la mínima');
                return;
            }
            $cabeza = 6 + $extra;
            if ($codigo < self::CIERRE && strlen($this->mensaje) + $n > $this->maximo) {
                $this->romper(1009, 'mensaje demasiado grande');
                return;
            }
            if (!$this->cabe(max(0, $n - ($largo - $leido - $cabeza)))) {
                $this->romper(1013, 'el servidor no tiene memoria ahora');
                return;
            }
            if ($largo - $leido < $cabeza + $n) {
                break;
            }
            $mascara = substr($this->entrada, $leido + $cabeza - 4, 4);
            $carga = substr($this->entrada, $leido + $cabeza, $n) ^ str_repeat($mascara, ($n >> 2) + 1);
            $leido += $cabeza + $n;
            match ($codigo) {
                self::PING => $this->meter(self::marco(self::PONG, $carga)),
                self::PONG => null,
                self::CIERRE => $this->cierre($carga),
                default => $this->fragmento($fin, $codigo, $carga),
            };
        }
        $this->entrada = $this->cerrando ? '' : substr($this->entrada, $leido);
    }

    private function cierre(string $carga): void
    {
        $codigo = strlen($carga) >= 2 ? unpack('n', $carga)[1] : null;
        $motivo = (string) substr($carga, 2);
        if (strlen($carga) === 1 || ($codigo !== null && !self::cerrable($codigo))) {
            $this->romper(1002, 'código de cierre inválido');
        } elseif (!preg_match('//u', $motivo)) {
            $this->romper(1007, 'el motivo del cierre no es UTF-8 válido');
        } else {
            $this->romper($codigo ?? 1005, $motivo);
        }
    }

    private function fragmento(bool $fin, int $codigo, string $carga): void
    {
        if ($codigo !== 0) {
            $this->tipo = $codigo;
            $this->validado = 0;
        }
        $this->mensaje .= $carga;
        if ($this->tipo === self::TEXTO && !$this->utf8($fin)) {
            $this->romper(1007, 'el texto no es UTF-8 válido');
            return;
        }
        if ($fin) {
            [$mensaje, $binario] = [$this->mensaje, $this->tipo === self::BINARIO];
            $this->mensaje = '';
            $this->tipo = 0;
            $this->llamar($this->alMensaje, $mensaje, $binario);
        }
    }

    private function utf8(bool $fin): bool
    {
        $resto = substr($this->mensaje, $this->validado);
        $corte = $fin ? strlen($resto) : self::entero($resto);
        if (!preg_match('//u', substr($resto, 0, $corte)) || !preg_match(self::COMIENZO, substr($resto, $corte))) {
            return false;
        }
        $this->validado += $corte;
        return true;
    }

    private static function entero(string $texto): int
    {
        $largo = strlen($texto);
        for ($i = $largo - 1; $i >= max(0, $largo - 3); $i--) {
            $octeto = ord($texto[$i]);
            if ($octeto < 0x80) {
                return $largo;
            }
            if ($octeto >= 0xc0) {
                return $i + ($octeto >= 0xf0 ? 4 : ($octeto >= 0xe0 ? 3 : 2)) > $largo ? $i : $largo;
            }
        }
        return $largo;
    }
}
