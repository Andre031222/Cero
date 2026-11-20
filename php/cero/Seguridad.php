<?php

namespace Cero;

use InvalidArgumentException;

const SEGUROS = ['GET', 'HEAD', 'OPTIONS', 'TRACE'];
const FORMULARIO = 'application/x-www-form-urlencoded';

final class Cabeceras
{
    private readonly array $siempre;

    public function __construct(?string $enmarcado = 'DENY', ?string $csp = null, private readonly string $hsts = 'max-age=31536000; includeSubDomains')
    {
        $this->siempre = array_values(array_filter([
            ['X-Content-Type-Options', 'nosniff'],
            ['Referrer-Policy', 'strict-origin-when-cross-origin'],
            ['Permissions-Policy', 'camera=(), microphone=(), geolocation=()'],
            ['X-Frame-Options', $enmarcado],
            ['Content-Security-Policy', $csp],
        ], fn($cabecera) => $cabecera[1] !== null));
    }

    public function para(bool $segura): array
    {
        return $segura ? [...$this->siempre, ['Strict-Transport-Security', $this->hsts]] : $this->siempre;
    }
}

final class Cors
{
    private readonly array $origenes;
    private readonly bool $todos;
    private readonly array $admitidas;

    public function __construct(
        array|string $origenes,
        private readonly bool $credenciales = false,
        private readonly array $metodos = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'],
        private readonly array $cabeceras = ['Content-Type', 'X-CSRF-Token'],
        private readonly int $cache = 600,
    ) {
        $this->origenes = (array) $origenes;
        $this->todos = in_array('*', $this->origenes, true);
        if ($credenciales && $this->todos) {
            throw new InvalidArgumentException('CORS con credenciales necesita una lista de orígenes, no el comodín');
        }
        $this->admitidas = array_map('strtolower', $cabeceras);
    }

    public function decidir(Peticion $peticion): array
    {
        $origen = $peticion->cabecera('origin');
        $metodo = $peticion->cabecera('access-control-request-method');
        $preflight = $peticion->verbo === 'OPTIONS' && $origen !== null && $metodo !== null;
        $extra = [['Vary', 'Origin']];
        if ($origen === null) {
            return [null, $extra];
        }
        if (!$this->todos && !in_array($origen, $this->origenes, true)) {
            return [$preflight ? 403 : null, $extra];
        }
        if ($preflight && !$this->admite($metodo, $peticion->cabecera('access-control-request-headers') ?? '')) {
            return [403, $extra];
        }
        $extra[] = ['Access-Control-Allow-Origin', $this->todos ? '*' : $origen];
        if ($this->credenciales) {
            $extra[] = ['Access-Control-Allow-Credentials', 'true'];
        }
        if (!$preflight) {
            return [null, $extra];
        }
        $extra[] = ['Access-Control-Allow-Methods', implode(', ', $this->metodos)];
        $extra[] = ['Access-Control-Allow-Headers', implode(', ', $this->cabeceras)];
        $extra[] = ['Access-Control-Max-Age', (string) $this->cache];
        return [204, $extra];
    }

    private function admite(string $metodo, string $cabeceras): bool
    {
        $pedidas = array_filter(array_map(fn($c) => strtolower(trim($c)), explode(',', $cabeceras)));
        return in_array($metodo, $this->metodos, true) && !array_diff($pedidas, $this->admitidas);
    }
}

final class Csrf
{
    private readonly ?string $exentas;

    public function __construct(array $exentas = [])
    {
        $this->exentas = prefijos($exentas);
    }

    public function admite(Peticion $peticion): bool
    {
        if (in_array($peticion->verbo, SEGUROS, true) || ($this->exentas !== null && preg_match($this->exentas, $peticion->camino))) {
            return true;
        }
        $esperado = $peticion->sesion()?->leer(CSRF);
        $dado = $peticion->cabecera('x-csrf-token') ?? campo_csrf($peticion);
        return $esperado !== null && $dado !== null && hash_equals($esperado, $dado);
    }
}

function campo_csrf(Peticion $peticion): ?string
{
    if ($peticion->tipo() !== FORMULARIO) {
        return null;
    }
    parse_str($peticion->cuerpo, $campos);
    return is_string($campos['_csrf'] ?? null) ? $campos['_csrf'] : null;
}

function token_csrf(Sesion $sesion): string
{
    $token = $sesion->leer(CSRF);
    if ($token === null) {
        $token = identificador();
        $sesion->poner(CSRF, $token);
    }
    return $token;
}

final class Limitador
{
    public const CUENTA = 128;

    private array $cuentas = [];
    private float $fin = 0;
    private Servidor $servidor;

    public function __construct(public readonly int $cupo, private readonly float $ventana, private readonly int $maximo = 100000)
    {
        foreach (['cupo' => $cupo, 'ventana' => $ventana, 'maximo' => $maximo] as $nombre => $valor) {
            if (!($valor > 0) || !is_finite($valor)) {
                throw new InvalidArgumentException("$nombre del limitador tiene que ser mayor que 0");
            }
        }
    }

    public function atar(Servidor $servidor): void
    {
        $this->servidor = $servidor;
    }

    public function cuantas(): int
    {
        return count($this->cuentas);
    }

    public function pedir(?string $cliente): array
    {
        $ahora = reloj();
        if ($ahora >= $this->fin) {
            $this->servidor->reservar(-count($this->cuentas) * self::CUENTA);
            $this->cuentas = [];
            $this->fin = $ahora + $this->ventana;
        }
        $clave = clave_de_cliente($cliente ?? '');
        if (isset($this->cuentas[$clave]) || $this->sitio()) {
            $this->cuentas[$clave] = ($this->cuentas[$clave] ?? 0) + 1;
        }
        $usadas = $this->cuentas[$clave] ?? 1;
        $cabeceras = [['X-RateLimit-Limit', (string) $this->cupo], ['X-RateLimit-Remaining', (string) max($this->cupo - $usadas, 0)]];
        if ($usadas <= $this->cupo) {
            return [true, $cabeceras];
        }
        return [false, [...$cabeceras, ['Retry-After', (string) max(1, (int) ceil($this->fin - $ahora))]]];
    }

    private function sitio(): bool
    {
        if (count($this->cuentas) < $this->maximo && $this->servidor->reservar(self::CUENTA)) {
            return true;
        }
        if (!$this->cuentas) {
            return false;
        }
        unset($this->cuentas[array_key_first($this->cuentas)]);
        return true;
    }
}

function clave_de_cliente(string $direccion): string
{
    $binaria = @inet_pton($direccion);
    return match (true) {
        $binaria === false => $direccion,
        strlen($binaria) === 4 => $binaria,
        str_starts_with($binaria, "\0\0\0\0\0\0\0\0\0\0\xff\xff") => substr($binaria, 12),
        default => substr($binaria, 0, 8),
    };
}

final class Guardia
{
    public ?Cabeceras $cabeceras;
    public ?Cors $cors = null;
    public ?Csrf $csrf = null;
    public ?Limitador $limitador = null;

    public function __construct()
    {
        $this->cabeceras = new Cabeceras();
    }

    public function antes(Peticion $peticion): array
    {
        $corte = null;
        $extra = [];
        if ($this->limitador !== null) {
            [$admitida, $extra] = $this->limitador->pedir($peticion->cliente);
            $corte = $admitida ? null : Respuesta::texto('demasiadas peticiones', 429);
        }
        if ($this->cors !== null) {
            [$estado, $cors] = $this->cors->decidir($peticion);
            $extra = [...$extra, ...$cors];
            $corte ??= $estado === null ? null : new Respuesta($estado);
        }
        return [$corte, $extra];
    }

    public function blindar(Respuesta $respuesta, array $extra = [], bool $segura = false): Respuesta
    {
        return sumar($respuesta, [...$extra, ...($this->cabeceras?->para($segura) ?? [])]);
    }
}

function sumar(Respuesta $respuesta, array $extra): Respuesta
{
    $cabeceras = $respuesta->cabeceras;
    $puestas = [];
    foreach ($cabeceras as $i => [$nombre]) {
        $puestas[strtolower($nombre)] ??= $i;
    }
    foreach ($extra as [$nombre, $valor]) {
        $i = $puestas[strtolower($nombre)] ?? null;
        if ($i === null) {
            $cabeceras[] = [$nombre, $valor];
        } elseif (strcasecmp($nombre, 'Vary') === 0) {
            $cabeceras[$i][1] .= ", $valor";
        }
    }
    return new Respuesta($respuesta->estado, $cabeceras, $respuesta->cuerpo);
}
