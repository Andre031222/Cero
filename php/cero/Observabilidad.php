<?php

namespace Cero;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Stringable;
use Throwable;

const NIVELES = ['TRAZA', 'DEPURA', 'INFO', 'AVISO', 'ERROR', 'NADA'];
const SIN_RUTA = '(sin ruta)';
const MUESTRAS = 1024;
const ESCAPABLE = '/\\\\|[\x00-\x1f\x7f]|[\xc2-\xdf][\x80-\xbf]|\xe0[\xa0-\xbf][\x80-\xbf]|[\xe1-\xec\xee\xef][\x80-\xbf]{2}|\xed[\x80-\x9f][\x80-\xbf]|\xf0[\x90-\xbf][\x80-\xbf]{2}|[\xf1-\xf3][\x80-\xbf]{3}|\xf4[\x80-\x8f][\x80-\xbf]{2}|[\x80-\xff]/';

function escapar(string $linea): string
{
    return preg_replace_callback(ESCAPABLE, function (array $m) {
        if ($m[0] === '\\') {
            return '\\\\';
        }
        if (strlen($m[0]) > 1 && !preg_match('/^[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]$/u', $m[0])) {
            return $m[0];
        }
        return implode('', array_map(fn($octeto) => sprintf('\x%02x', ord($octeto)), str_split($m[0])));
    }, $linea);
}

function texto(mixed $valor): string
{
    return match (true) {
        is_string($valor) => $valor,
        $valor === null => 'null',
        is_bool($valor) => $valor ? 'true' : 'false',
        is_int($valor), is_float($valor) => (string) $valor,
        is_array($valor) => json_encode($valor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '<array>',
        $valor instanceof Stringable => legible($valor),
        is_object($valor) => '<' . $valor::class . '>',
        default => '<recurso>',
    };
}

function legible(Stringable $valor): string
{
    try {
        return (string) $valor;
    } catch (Throwable) {
        return '<' . $valor::class . ' ilegible>';
    }
}

function interpolar(string $plantilla, mixed ...$valores): string
{
    $partes = explode('{}', $plantilla);
    $salida = array_shift($partes);
    foreach ($partes as $i => $parte) {
        $salida .= (array_key_exists($i, $valores) ? texto($valores[$i]) : '{}') . $parte;
    }
    return $salida;
}

function ignoradas(array $caminos): ?string
{
    $prefijos = array_map(fn($camino) => implode('/', trozos($camino)), $caminos);
    if (in_array('', $prefijos, true)) {
        throw new InvalidArgumentException('ignorar la raíz ignoraría todas las rutas');
    }
    return $prefijos ? '#^/*(?:' . implode('|', array_map(fn($p) => preg_quote($p, '#'), $prefijos)) . ')(?:/|$)#' : null;
}

final class Sumidero
{
    private mixed $destino;
    private string $bufer = '';

    public function __construct(mixed $destino, $flujo, private readonly bool $diferido = false)
    {
        if (is_string($destino)) {
            $archivo = @fopen($destino, 'a');
            if ($archivo === false) {
                throw new RuntimeException("no se puede abrir $destino para escribir el registro");
            }
            $destino = $archivo;
        } elseif (is_callable($destino)) {
            $destino = $destino(...);
        } elseif ($destino !== null && !(is_resource($destino) && get_resource_type($destino) === 'stream' && strpbrk(stream_get_meta_data($destino)['mode'], 'waxc+') !== false)) {
            throw new InvalidArgumentException('el destino tiene que ser un camino, un flujo abierto para escribir o una función, y es ' . get_debug_type($destino));
        }
        $this->destino = $destino ?? $flujo;
    }

    public function __invoke(string $linea): void
    {
        if (!$this->destino instanceof Closure) {
            $this->bufer .= "$linea\n";
            if (!$this->diferido || strlen($this->bufer) > 65536) {
                $this->vaciar();
            }
            return;
        }
        try {
            ($this->destino)($linea);
        } catch (Throwable) {
        }
    }

    public function vaciar(): void
    {
        if ($this->bufer === '') {
            return;
        }
        try {
            @fwrite($this->destino, $this->bufer);
        } catch (Throwable) {
        }
        $this->bufer = '';
    }

    public function __destruct()
    {
        $this->vaciar();
    }
}

final class Registro
{
    private readonly int $minimo;
    private readonly Sumidero $sumidero;

    public function __construct(mixed $destino = null, string $nivel = 'INFO')
    {
        $this->minimo = nivel($nivel, NIVELES);
        $this->sumidero = new Sumidero($destino, STDERR);
    }

    public function escribir(string $nivel, string $origen, string $plantilla, array $valores = [], ?Throwable $fallo = null): void
    {
        if (nivel($nivel, array_slice(NIVELES, 0, -1)) < $this->minimo) {
            return;
        }
        $fecha = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.vP');
        $linea = "$fecha $nivel $origen " . interpolar($plantilla, ...array_values($valores));
        if ($fallo !== null) {
            $linea .= ' | ' . $fallo::class . ': ' . $fallo->getMessage() . ' en ' . basename($fallo->getFile()) . ':' . $fallo->getLine();
        }
        ($this->sumidero)(escapar($linea));
    }
}

function nivel(string $nivel, array $validos): int
{
    $indice = array_search($nivel, $validos, true);
    if ($indice === false) {
        throw new InvalidArgumentException("nivel desconocido: '$nivel'; vale uno de " . implode(', ', $validos));
    }
    return $indice;
}

final class Salud
{
    private array $comprobaciones = [];
    private array $reposos = [];
    private ?Respuesta $ultima = null;
    private float $hasta = 0;
    private readonly int $arranque;

    public function __construct(
        public readonly bool $publico = true,
        public readonly float $plazo = 2,
        public readonly float $reposo = 10,
        public readonly float $vigencia = 5,
    ) {
        if (!($plazo > 0) || !($reposo > 0) || !($vigencia > 0) || !is_finite($plazo + $reposo + $vigencia)) {
            throw new InvalidArgumentException('el plazo, el reposo y la vigencia de la salud tienen que ser mayores que 0 y finitos');
        }
        $this->arranque = hrtime(true);
    }

    public function comprobacion(string $nombre, callable $funcion): self
    {
        $this->comprobaciones[$nombre] = $funcion(...);
        return $this;
    }

    public function vivo(): Respuesta
    {
        return Respuesta::json(['estado' => 'vivo', 'activo_ms' => intdiv(hrtime(true) - $this->arranque, 1000000)]);
    }

    public function listo(): Respuesta
    {
        if ($this->ultima !== null && reloj() < $this->hasta) {
            return $this->ultima;
        }
        $limite = reloj() + $this->plazo;
        $detalle = [];
        foreach ($this->comprobaciones as $nombre => $funcion) {
            $detalle[$nombre] = $this->probar($nombre, $funcion, $limite);
        }
        $listo = !array_filter($detalle, fn($valor) => $valor !== 'bien');
        $cuerpo = ['estado' => $listo ? 'listo' : 'no listo'];
        if (!$this->publico) {
            $cuerpo['comprobaciones'] = $detalle;
        }
        $this->hasta = reloj() + $this->vigencia;
        return $this->ultima = Respuesta::json($cuerpo, $listo ? 200 : 503);
    }

    private function probar(string $nombre, Closure $funcion, float $limite): string
    {
        $antes = reloj();
        if (($this->reposos[$nombre] ?? 0) > $antes) {
            return "mal: pasó el plazo de {$this->plazo} s y no se vuelve a probar hasta dentro de " . round($this->reposos[$nombre] - $antes, 1) . ' s';
        }
        if ($antes >= $limite) {
            return "mal: no quedó tiempo dentro del plazo de {$this->plazo} s";
        }
        try {
            $resultado = $funcion($limite - $antes) ? 'bien' : 'mal';
        } catch (Throwable $fallo) {
            $resultado = 'mal: ' . $fallo::class . ': ' . $fallo->getMessage();
        }
        $despues = reloj();
        if ($despues > $limite) {
            $this->reposos[$nombre] = $despues + $this->reposo;
            return 'mal: tardó ' . round($despues - $antes, 2) . " s, más que el plazo de {$this->plazo} s";
        }
        return $resultado;
    }
}

final class Serie
{
    public int $peticiones = 0;
    public int $errores = 0;
    public float $suma = 0;
    public array $recientes = [];
}

final class Metricas
{
    private const CUANTILES = ['0.5' => 50, '0.95' => 95, '0.99' => 99];

    private readonly ?string $ignoradas;
    private array $series = [];
    private readonly int $arranque;

    public function __construct(array $ignoradas = [])
    {
        $this->ignoradas = ignoradas($ignoradas);
        $this->arranque = hrtime(true);
    }

    public function anotar(?string $patron, string $camino, int $estado, float $milisegundos): void
    {
        if ($this->ignoradas !== null && preg_match($this->ignoradas, $camino)) {
            return;
        }
        $serie = $this->series[$patron ?? SIN_RUTA] ??= new Serie();
        $serie->recientes[$serie->peticiones % MUESTRAS] = $milisegundos;
        $serie->peticiones++;
        $serie->errores += $estado >= 400 ? 1 : 0;
        $serie->suma += $milisegundos;
    }

    public function exponer(): Respuesta
    {
        ksort($this->series, SORT_STRING);
        $lineas = [];
        $familia = function (string $nombre, string $tipo, string $ayuda) use (&$lineas) {
            array_push($lineas, "# HELP $nombre $ayuda", "# TYPE $nombre $tipo");
        };
        $etiquetas = [];
        foreach (array_keys($this->series) as $ruta) {
            $etiquetas[$ruta] = 'ruta="' . str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $ruta) . '"';
        }
        $familia('cero_requests_total', 'counter', 'Peticiones atendidas, por patrón de ruta');
        foreach ($this->series as $ruta => $serie) {
            $lineas[] = "cero_requests_total{{$etiquetas[$ruta]}} $serie->peticiones";
        }
        $familia('cero_request_errors_total', 'counter', 'Respuestas 4xx o 5xx, por patrón de ruta');
        foreach ($this->series as $ruta => $serie) {
            $lineas[] = "cero_request_errors_total{{$etiquetas[$ruta]}} $serie->errores";
        }
        $familia('cero_all_requests_total', 'counter', 'Peticiones atendidas en total');
        $lineas[] = 'cero_all_requests_total ' . array_sum(array_map(fn($s) => $s->peticiones, $this->series));
        $familia('cero_all_request_errors_total', 'counter', 'Respuestas 4xx o 5xx en total');
        $lineas[] = 'cero_all_request_errors_total ' . array_sum(array_map(fn($s) => $s->errores, $this->series));
        $familia('cero_request_duration_ms', 'summary', 'Latencia en milisegundos; cuantiles de las últimas ' . MUESTRAS . ' peticiones');
        foreach ($this->series as $ruta => $serie) {
            $ordenadas = $serie->recientes;
            sort($ordenadas);
            $n = count($ordenadas);
            foreach (self::CUANTILES as $q => $centesimas) {
                $valor = $ordenadas[max(intdiv($centesimas * $n + 99, 100) - 1, 0)];
                $lineas[] = "cero_request_duration_ms{{$etiquetas[$ruta]},quantile=\"$q\"} " . round($valor, 3);
            }
            $lineas[] = "cero_request_duration_ms_sum{{$etiquetas[$ruta]}} " . round($serie->suma, 3);
            $lineas[] = "cero_request_duration_ms_count{{$etiquetas[$ruta]}} $serie->peticiones";
        }
        $familia('cero_uptime_ms', 'gauge', 'Milisegundos desde el arranque');
        $lineas[] = 'cero_uptime_ms ' . intdiv(hrtime(true) - $this->arranque, 1000000);
        return new Respuesta(200, [['Content-Type', 'text/plain; version=0.0.4; charset=utf-8']], implode("\n", $lineas) . "\n");
    }
}

final class Acceso
{
    private readonly ?string $ignoradas;
    private readonly Sumidero $sumidero;
    private int $segundo = 0;
    private string $fecha = '';

    public function __construct(mixed $destino = null, array $ignoradas = [], public readonly bool $personales = true, public readonly bool $cliente = false)
    {
        $this->ignoradas = ignoradas($ignoradas);
        $this->sumidero = new Sumidero($destino, STDOUT, true);
    }

    public function vaciar(): void
    {
        $this->sumidero->vaciar();
    }

    public function anotar(?Peticion $peticion, int $estado, int $octetos, ?string $cliente): void
    {
        if ($peticion !== null && $this->ignoradas !== null && preg_match($this->ignoradas, $peticion->camino)) {
            return;
        }
        $destino = $this->personales ? $peticion?->destino : $peticion?->camino;
        $usuario = $this->personales && $peticion?->usuario !== null && $peticion->usuario !== '' ? clf($peticion->usuario) : '-';
        $host = $this->cliente && $cliente !== null ? clf($cliente) : '-';
        $linea = $peticion === null ? '-' : clf("{$peticion->verbo} $destino {$peticion->version}", true);
        if ($this->segundo !== ($ahora = time())) {
            $this->segundo = $ahora;
            $this->fecha = gmdate('d/M/Y:H:i:s', $ahora) . ' +0000';
        }
        ($this->sumidero)("$host - $usuario [$this->fecha] \"$linea\" $estado " . ($octetos ?: '-'));
    }
}

function clf(string $valor, bool $espacio = false): string
{
    $patron = $espacio ? '/["\\\\]|[^\x20-\x7e]/' : '/["\\\\]|[^\x21-\x7e]/';
    if (!preg_match($patron, $valor)) {
        return $valor;
    }
    return preg_replace_callback($patron, fn($m) => $m[0] === '"' || $m[0] === '\\' ? "\\$m[0]" : sprintf('\x%02x', ord($m[0])), $valor);
}
