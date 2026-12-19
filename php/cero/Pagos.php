<?php

namespace Cero;

use Closure;
use InvalidArgumentException;
use JsonException;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

const TOLERANCIA = 300;
const TOPE_AVISO = 1 << 20;
const VIGENCIA = 86400;
const TOPE_GUARDADA = 1 << 20;
const NO_FIRMADO = 'firma no válida';

final class Aviso
{
    private array $vistos = [];
    private float $barrido = 0;

    public function __construct(
        private readonly string $secreto,
        private readonly Closure $accion,
        private readonly string $cabecera,
        private readonly int $tolerancia,
        public readonly int $tope,
    ) {
        if (strlen($secreto) < 16) {
            throw new InvalidArgumentException('el secreto de un aviso necesita al menos 16 octetos');
        }
        positivos(['tolerancia' => $tolerancia, 'tope' => $tope], ' del aviso');
        if (!preg_match('/^[A-Za-z0-9-]+\z/', $cabecera)) {
            throw new InvalidArgumentException("nombre de cabecera de firma no admitido: '$cabecera'");
        }
    }

    public function recibir(Peticion $peticion): Respuesta
    {
        if (strlen($peticion->cuerpo) > $this->tope) {
            return texto('el aviso pasa del tope', 413);
        }
        $leida = firma_leida($peticion->todas($this->cabecera));
        if ($leida === null) {
            return texto("falta la cabecera {$this->cabecera} o no se puede leer", 400);
        }
        [$t, $firmas] = $leida;
        $ahora = time();
        $calculada = hash_hmac('sha256', "$t.{$peticion->cuerpo}", $this->secreto, true);
        $vale = false;
        foreach ($firmas as $firma) {
            $vale = hash_equals($calculada, $firma) || $vale;
        }
        if (!$vale || abs($ahora - $t) > $this->tolerancia) {
            return texto(NO_FIRMADO, 401, [['WWW-Authenticate', 'Firma']]);
        }
        $this->barrer($ahora);
        $marca = bin2hex($calculada);
        if (isset($this->vistos[$marca])) {
            return $this->vistos[$marca] === true ? texto('aviso en curso', 409, [['Retry-After', '1']]) : texto('aviso ya recibido');
        }
        try {
            leer_json($peticion->cuerpo, 0);
        } catch (Rechazo) {
            return texto('el aviso no es JSON', 400);
        }
        $this->vistos[$marca] = true;
        try {
            $respuesta = respuesta(($this->accion)($peticion));
        } catch (Throwable $fallo) {
            unset($this->vistos[$marca]);
            throw $fallo;
        }
        if ($respuesta->estado < 200 || $respuesta->estado >= 300) {
            unset($this->vistos[$marca]);
            return $respuesta->estado < 500 ? $respuesta : texto('la acción del aviso falló', 500);
        }
        $this->vistos[$marca] = $t + $this->tolerancia;
        return $respuesta;
    }

    private function barrer(int $ahora): void
    {
        if ($ahora - $this->barrido < 1) {
            return;
        }
        $this->barrido = $ahora;
        foreach ($this->vistos as $marca => $hasta) {
            if ($hasta !== true && $hasta < $ahora) {
                unset($this->vistos[$marca]);
            }
        }
    }
}

function firma_leida(array $valores): ?array
{
    if (count($valores) !== 1) {
        return null;
    }
    $t = null;
    $firmas = [];
    $legibles = 0;
    foreach (explode(',', $valores[0]) as $par) {
        [$nombre, $valor] = explode('=', trim($par), 2) + [1 => null];
        if ($valor === null) {
            return null;
        }
        if ($nombre === 't') {
            if ($t !== null || !preg_match('/^[0-9]{1,15}\z/', $valor)) {
                return null;
            }
            $t = (int) $valor;
        } elseif ($nombre === 'v1') {
            $legibles++;
            if (preg_match('/^[0-9a-fA-F]{64}\z/', $valor)) {
                $firmas[] = hex2bin($valor);
            }
        }
    }
    return $t === null || $legibles === 0 ? null : [$t, $firmas];
}

interface Claves
{
    public function tomar(string $clave, string $huella, float $ahora): string|array;

    public function guardar(string $clave, string $reserva, array $respuesta, float $hasta): void;

    public function soltar(string $clave, string $reserva): void;
}

final class Idempotencia
{
    public function __construct(private readonly Claves $claves, private readonly Servidor $servidor)
    {
    }

    public function correr(Peticion $peticion, Closure $accion): Respuesta
    {
        $valores = in_array($peticion->verbo, ['POST', 'PATCH'], true) ? $peticion->todas('idempotency-key') : [];
        if (!$valores) {
            return respuesta($accion());
        }
        $clave = count($valores) === 1 ? clave_idempotente($valores[0]) : null;
        if ($clave === null) {
            return texto('Idempotency-Key va una sola vez, con 1 a 255 caracteres de A-Z a-z 0-9 - _ . :', 400);
        }
        $id = hash('sha256', implode("\n", [$peticion->cabecera('authorization') ?? '', id_de_cookie($peticion->todas('cookie')) ?? '', $clave]));
        $huella = hash('sha256', implode("\n", [$peticion->verbo, $peticion->camino, $peticion->consulta, hash('sha256', $peticion->cuerpo)]));
        try {
            $reserva = $this->claves->tomar($id, $huella, microtime(true));
        } catch (Rechazo $rechazo) {
            return texto($rechazo->motivo, $rechazo->estado, [['Retry-After', '60']]);
        } catch (Throwable $fallo) {
            $this->servidor->anotar("{$peticion->verbo} {$peticion->camino}: el almacén de idempotencia falló", $fallo);
            return texto('el almacén de idempotencia no responde', 503, [['Retry-After', '60']]);
        }
        if (is_array($reserva)) {
            return repetida($reserva, $huella);
        }
        $soltar = fn() => $this->claves->soltar($id, $reserva);
        $guardar = fn(array $guardada) => fn() => $this->claves->guardar($id, $reserva, $guardada, microtime(true) + VIGENCIA);
        try {
            $valor = $accion();
        } catch (Throwable $fallo) {
            $valor = $this->servidor->recuperar($fallo, $peticion);
        }
        try {
            $respuesta = respuesta($valor);
            $respuesta->campos();
        } catch (Throwable $fallo) {
            $this->despues($peticion, $guardar([0, [], '']));
            throw $fallo;
        }
        if ($respuesta->estado >= 500) {
            $this->despues($peticion, $soltar);
        } elseif (!is_string($respuesta->cuerpo) || strlen($respuesta->cuerpo) > TOPE_GUARDADA) {
            $this->despues($peticion, $guardar([0, [], '']));
            $this->servidor->advertir("{$peticion->verbo} {$peticion->camino}: la respuesta pasa de 1 MiB y no se guarda; su Idempotency-Key queda usada");
        } else {
            $cabeceras = array_values(array_filter($respuesta->cabeceras, fn($c) => strcasecmp($c[0], 'Set-Cookie') !== 0));
            $this->despues($peticion, $guardar([$respuesta->estado, $cabeceras, $respuesta->cuerpo]));
        }
        return $respuesta;
    }

    private function despues(Peticion $peticion, Closure $paso): void
    {
        try {
            $paso();
        } catch (Throwable $fallo) {
            $this->servidor->anotar("{$peticion->verbo} {$peticion->camino}: el almacén de idempotencia falló después de la acción", $fallo);
        }
    }
}

function clave_idempotente(string $valor): ?string
{
    if (strlen($valor) >= 2 && $valor[0] === '"' && $valor[-1] === '"') {
        $valor = substr($valor, 1, -1);
    }
    return preg_match('/^[A-Za-z0-9\-_.:]{1,255}\z/', $valor) ? $valor : null;
}

function repetida(array $visto, string $huella): Respuesta
{
    [$suya, $guardada] = $visto;
    if (!hash_equals($suya, $huella)) {
        return texto('esta Idempotency-Key ya se usó con otra petición', 422);
    }
    if ($guardada === null) {
        return texto('la petición con esta Idempotency-Key sigue en curso', 409, [['Retry-After', '1']]);
    }
    [$estado, $cabeceras, $cuerpo] = $guardada;
    if ($estado === 0) {
        return texto('la primera respuesta con esta Idempotency-Key no se pudo guardar; la acción no se repite', 409);
    }
    return new Respuesta($estado, [...$cabeceras, ['Idempotent-Replayed', 'true']], $cuerpo);
}

final class MemoriaDeClaves implements Claves
{
    private array $filas = [];
    private int $octetos = 0;
    private int $turno = 0;
    private float $barrido = 0;

    public function __construct(private readonly int $maximo = 100000, private readonly int $tope = 256 << 20)
    {
        positivos(['maximo' => $maximo, 'tope' => $tope], ' de las claves de idempotencia');
    }

    public function tomar(string $clave, string $huella, float $ahora): string|array
    {
        $this->barrer($ahora);
        $fila = $this->filas[$clave] ?? null;
        if ($fila !== null && $fila[2] >= $ahora) {
            return [$fila[0], $fila[1]];
        }
        $this->quitar($clave);
        if (count($this->filas) >= $this->maximo || $this->octetos + FILA + TOPE_GUARDADA > $this->tope) {
            throw new Rechazo(503, 'el almacén de idempotencia está lleno');
        }
        $reserva = (string) ++$this->turno;
        $this->poner($clave, [$huella, null, INF, FILA + TOPE_GUARDADA, $reserva]);
        return $reserva;
    }

    public function guardar(string $clave, string $reserva, array $respuesta, float $hasta): void
    {
        if (!$this->propia($clave, $reserva)) {
            return;
        }
        $octetos = FILA + strlen($respuesta[2]) + strlen(serialize($respuesta[1]));
        $huella = $this->filas[$clave][0];
        $this->quitar($clave);
        $grande = $this->octetos + $octetos > $this->tope;
        $this->poner($clave, [$huella, $grande ? [0, [], ''] : $respuesta, $hasta, $grande ? FILA : $octetos, $reserva]);
    }

    public function soltar(string $clave, string $reserva): void
    {
        if ($this->propia($clave, $reserva)) {
            $this->quitar($clave);
        }
    }

    private function propia(string $clave, string $reserva): bool
    {
        $fila = $this->filas[$clave] ?? null;
        return $fila !== null && $fila[1] === null && $fila[4] === $reserva;
    }

    private function quitar(string $clave): void
    {
        if (isset($this->filas[$clave])) {
            $this->octetos -= $this->filas[$clave][3];
            unset($this->filas[$clave]);
        }
    }

    private function poner(string $clave, array $fila): void
    {
        $this->filas[$clave] = $fila;
        $this->octetos += $fila[3];
    }

    private function barrer(float $ahora): void
    {
        if ($ahora - $this->barrido < 1) {
            return;
        }
        $this->barrido = $ahora;
        foreach ($this->filas as $clave => $fila) {
            if ($fila[2] < $ahora) {
                $this->quitar($clave);
            }
        }
    }
}

final class TablaDeClaves implements Claves
{
    private readonly PDO $base;
    private readonly string $archivo;
    private readonly string $dueno;
    private readonly int $proceso;
    private $candado;

    public function __construct(string $archivo, private readonly string $tabla = 'idempotencia')
    {
        if (!preg_match('/^(?!sqlite_)[A-Za-z_][A-Za-z0-9_]{0,62}\z/i', $tabla)) {
            throw new InvalidArgumentException("nombre de tabla no admitido: '$tabla'");
        }
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException('este PHP no trae pdo_sqlite, que la tabla de idempotencia necesita');
        }
        $this->base = new PDO("sqlite:$archivo", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]);
        $this->base->exec('PRAGMA journal_mode = WAL');
        $this->base->exec("CREATE TABLE IF NOT EXISTS \"$tabla\" (clave TEXT PRIMARY KEY, huella TEXT NOT NULL, reserva TEXT NOT NULL, respuesta BLOB, vence REAL)");
        $this->base->exec("CREATE INDEX IF NOT EXISTS \"{$tabla}_vence\" ON \"$tabla\" (vence)");
        $this->archivo = realpath($archivo);
        $this->dueno = bin2hex(random_bytes(16));
        $this->proceso = getmypid();
        $this->candado = fopen($this->vida($this->dueno), 'ce');
        if (!$this->candado || !flock($this->candado, LOCK_EX)) {
            throw new RuntimeException("no se pudo bloquear {$this->vida($this->dueno)}, que dice si este proceso sigue vivo");
        }
    }

    public function __destruct()
    {
        if (isset($this->proceso) && getmypid() === $this->proceso && is_file($this->vida($this->dueno))) {
            unlink($this->vida($this->dueno));
        }
    }

    public function tomar(string $clave, string $huella, float $ahora): string|array
    {
        $reserva = "$this->dueno." . bin2hex(random_bytes(16));
        $this->base->exec('BEGIN IMMEDIATE');
        try {
            $this->ejecutar("DELETE FROM \"$this->tabla\" WHERE rowid IN (SELECT rowid FROM \"$this->tabla\" WHERE vence < ? LIMIT " . LOTE . ')', [$ahora]);
            $fila = $this->ejecutar("SELECT huella, respuesta, reserva, vence FROM \"$this->tabla\" WHERE clave = ?", [$clave])->fetch(PDO::FETCH_NUM);
            if ($fila !== false && ($fila[1] === null ? $this->huerfana($fila[2]) : $fila[3] < $ahora)) {
                $this->ejecutar("DELETE FROM \"$this->tabla\" WHERE clave = ?", [$clave]);
                $fila = false;
            }
            if ($fila === false) {
                $this->ejecutar("INSERT INTO \"$this->tabla\" VALUES (?, ?, ?, NULL, NULL)", [$clave, $huella, $reserva]);
            }
            $this->base->exec('COMMIT');
        } catch (Throwable $fallo) {
            $this->base->exec('ROLLBACK');
            throw $fallo;
        }
        if ($fila === false) {
            return $reserva;
        }
        return [$fila[0], $fila[1] === null ? null : unserialize($fila[1], ['allowed_classes' => false])];
    }

    public function guardar(string $clave, string $reserva, array $respuesta, float $hasta): void
    {
        $this->ejecutar("UPDATE \"$this->tabla\" SET respuesta = ?, vence = ? WHERE clave = ? AND reserva = ? AND respuesta IS NULL", [serialize($respuesta), $hasta, $clave, $reserva]);
    }

    public function soltar(string $clave, string $reserva): void
    {
        $this->ejecutar("DELETE FROM \"$this->tabla\" WHERE clave = ? AND reserva = ? AND respuesta IS NULL", [$clave, $reserva]);
    }

    private function huerfana(string $reserva): bool
    {
        $dueno = strstr($reserva, '.', true);
        if ($dueno === $this->dueno) {
            return false;
        }
        clearstatcache();
        if (!file_exists($this->vida($dueno))) {
            return true;
        }
        $vida = fopen($this->vida($dueno), 'r');
        return $vida !== false && flock($vida, LOCK_SH | LOCK_NB);
    }

    private function vida(string $dueno): string
    {
        return "$this->archivo-vivo-$dueno";
    }

    private function ejecutar(string $orden, array $valores): PDOStatement
    {
        $sentencia = $this->base->prepare($orden);
        $sentencia->execute($valores);
        return $sentencia;
    }
}
