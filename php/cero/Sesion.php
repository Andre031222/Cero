<?php

namespace Cero;

use InvalidArgumentException;
use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;
use stdClass;
use Throwable;

const COOKIE = 'cero_sid';
const CSRF = 'cero_csrf';
const INACTIVIDAD = 1800;
const VIDA = 43200;

final class SesionInvalidada extends RuntimeException
{
}

interface Almacen
{
    public function recuperar(string $id): ?Sesion;

    public function guardar(string $id, ?string $desde, array $cambios): ?string;

    public function borrar(string $id): void;
}

final class Sesion
{
    private bool $viva = true;
    private array $cambios = [];
    private ?string $fila;
    private ?string $emitida;

    public function __construct(private readonly Almacen $almacen, public private(set) string $id, private array $atributos, bool $guardada)
    {
        $this->fila = $this->emitida = $guardada ? $id : null;
    }

    public static function nueva(Almacen $almacen): self
    {
        return new self($almacen, identificador(), [], false);
    }

    public function leer(string $clave, ?string $defecto = null): ?string
    {
        $this->comprobar();
        return $this->atributos[$clave] ?? $defecto;
    }

    public function todos(): stdClass
    {
        $this->comprobar();
        return (object) $this->atributos;
    }

    public function poner(string $clave, string $valor): void
    {
        $this->comprobar();
        if (!preg_match('//u', $clave) || !preg_match('//u', $valor)) {
            throw new InvalidArgumentException("la clave y el valor de la sesión tienen que ser UTF-8 válido: '$clave'");
        }
        $this->atributos[$clave] = $this->cambios[$clave] = $valor;
    }

    public function quitar(string $clave): void
    {
        $this->comprobar();
        unset($this->atributos[$clave]);
        $this->cambios[$clave] = null;
    }

    public function invalidar(): void
    {
        if ($this->viva) {
            $this->morir();
            if ($this->fila !== null) {
                $this->almacen->borrar($this->fila);
            }
        }
    }

    public function viva(): bool
    {
        return $this->viva;
    }

    public function rotar(): string
    {
        $this->comprobar();
        if (isset($this->atributos[CSRF])) {
            $this->quitar(CSRF);
        }
        return $this->id = identificador();
    }

    public function guardar(): void
    {
        if (!$this->viva || ($this->fila === null && !$this->atributos) || ($this->fila === $this->id && !$this->cambios)) {
            return;
        }
        $id = $this->almacen->guardar($this->id, $this->fila, $this->fila === null ? $this->atributos : $this->cambios);
        if ($id === null) {
            $this->morir();
            $this->emitida = null;
            return;
        }
        $this->id = $this->fila = $id;
        $this->cambios = [];
    }

    public function galleta(bool $segura): ?string
    {
        if (!$this->viva) {
            $conocida = $this->emitida !== null;
            $this->emitida = null;
            return $conocida ? galleta('', $segura) : null;
        }
        if ($this->fila !== $this->id || $this->emitida === $this->id) {
            return null;
        }
        $this->emitida = $this->id;
        return galleta($this->id, $segura);
    }

    private function morir(): void
    {
        $this->viva = false;
        $this->atributos = $this->cambios = [];
    }

    private function comprobar(): void
    {
        if (!$this->viva) {
            throw new SesionInvalidada('la sesión está invalidada');
        }
    }
}

function identificador(): string
{
    return bin2hex(random_bytes(32));
}

function galleta(string $id, bool $segura): string
{
    return COOKIE . "=$id; Path=/" . ($id === '' ? '; Max-Age=0' : '') . '; HttpOnly; SameSite=Lax' . ($segura ? '; Secure' : '');
}

function id_de_cookie(array $valores): ?string
{
    foreach ($valores as $valor) {
        foreach (explode(';', $valor) as $par) {
            [$nombre, $id] = array_map('trim', explode('=', $par, 2)) + [1 => ''];
            if (strlen($id) === 66 && $id[0] === '"' && $id[65] === '"') {
                $id = substr($id, 1, 64);
            }
            if ($nombre === COOKIE && preg_match('/^[0-9a-f]{64}\z/', $id)) {
                return $id;
            }
        }
    }
    return null;
}

function fundir(array $atributos, array $cambios): array
{
    foreach ($cambios as $clave => $valor) {
        if ($valor === null) {
            unset($atributos[$clave]);
        } else {
            $atributos[$clave] = $valor;
        }
    }
    return $atributos;
}

function plazos_validos(float $inactividad, float $vida, int $maximo): void
{
    foreach (['inactividad' => $inactividad, 'vida' => $vida, 'maximo' => $maximo] as $nombre => $valor) {
        if (!($valor > 0) || !is_finite($valor)) {
            throw new InvalidArgumentException("$nombre de las sesiones tiene que ser un número mayor que 0");
        }
    }
}

final class Memoria implements Almacen
{
    private const FILA = 1024;
    private const ATRIBUTO = 96;

    private array $filas = [];
    private int $octetos = 0;
    private float $barrido = 0;
    private ?Servidor $servidor = null;

    public function __construct(
        private readonly float $inactividad = INACTIVIDAD,
        private readonly float $vida = VIDA,
        private readonly int $maximo = 100000,
    ) {
        plazos_validos($inactividad, $vida, $maximo);
    }

    public function atar(Servidor $servidor): void
    {
        $this->servidor?->reservar(-$this->octetos);
        $this->servidor = $servidor;
        $servidor->reservar($this->octetos);
    }

    public function ocupado(): int
    {
        return $this->octetos;
    }

    public function recuperar(string $id): ?Sesion
    {
        $ahora = microtime(true);
        $fila = $this->filas[$id] ?? null;
        if ($fila === null || $this->vencida($fila, $ahora)) {
            $this->soltar($id);
            return null;
        }
        unset($this->filas[$id]);
        $fila[2] = $ahora;
        $this->filas[$id] = $fila;
        return new Sesion($this, $id, $fila[0], true);
    }

    public function guardar(string $id, ?string $desde, array $cambios): ?string
    {
        $ahora = microtime(true);
        $this->barrer($ahora);
        $fila = $desde === null ? [[], $ahora, $ahora, 0] : ($this->filas[$desde] ?? null);
        if ($fila === null || $this->vencida($fila, $ahora)) {
            $this->soltar($desde);
            return null;
        }
        while ($id !== $desde && isset($this->filas[$id])) {
            $id = identificador();
        }
        $atributos = fundir($fila[0], $cambios);
        $octetos = self::FILA + strlen($id);
        foreach ($atributos as $clave => $valor) {
            $octetos += self::ATRIBUTO + strlen((string) $clave) + strlen($valor);
        }
        $this->ajustar($octetos - $fila[3], $desde);
        if ($desde !== null) {
            unset($this->filas[$desde]);
        }
        $this->filas[$id] = [$atributos, $fila[1], $ahora, $octetos];
        while (count($this->filas) > $this->maximo) {
            $this->soltar(array_key_first($this->filas));
        }
        return $id;
    }

    public function borrar(string $id): void
    {
        $this->soltar($id);
    }

    private function ajustar(int $diferencia, ?string $propia): void
    {
        if ($this->servidor !== null && $diferencia > 0) {
            $tope = intdiv($this->servidor->presupuesto(), 2);
            while ($this->octetos + $diferencia > $tope && ($primera = array_key_first($this->filas)) !== null && $primera !== $propia) {
                $this->soltar($primera);
            }
            if ($this->octetos + $diferencia > $tope || !$this->servidor->reservar($diferencia)) {
                throw new Rechazo(503, 'el servidor no tiene memoria para más sesiones ahora');
            }
        } else {
            $this->servidor?->reservar($diferencia);
        }
        $this->octetos += $diferencia;
    }

    private function soltar(?string $id): void
    {
        if ($id !== null && isset($this->filas[$id])) {
            $octetos = $this->filas[$id][3];
            unset($this->filas[$id]);
            $this->octetos -= $octetos;
            $this->servidor?->reservar(-$octetos);
        }
    }

    private function vencida(array $fila, float $ahora): bool
    {
        return $ahora - $fila[2] > $this->inactividad || $ahora - $fila[1] > $this->vida;
    }

    private function barrer(float $ahora): void
    {
        if ($ahora - $this->barrido < 1) {
            return;
        }
        $this->barrido = $ahora;
        while (($primera = array_key_first($this->filas)) !== null && $ahora - $this->filas[$primera][2] > $this->inactividad) {
            $this->soltar($primera);
        }
    }
}

final class Tabla implements Almacen
{
    private const LOTE = 1000;

    private readonly PDO $base;
    private float $proximo = 0;
    private int $filas = 0;

    public function __construct(
        string $archivo,
        private readonly string $tabla = 'sesiones',
        private readonly float $inactividad = INACTIVIDAD,
        private readonly float $vida = VIDA,
        private readonly int $maximo = 1000000,
    ) {
        if (!preg_match('/^(?!sqlite_)[A-Za-z_][A-Za-z0-9_]{0,62}\z/i', $tabla)) {
            throw new InvalidArgumentException("nombre de tabla no admitido: '$tabla'");
        }
        plazos_validos($inactividad, $vida, $maximo);
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException('este PHP no trae pdo_sqlite, que la Tabla de sesiones necesita');
        }
        $this->base = new PDO("sqlite:$archivo", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]);
        $this->base->exec('PRAGMA journal_mode = WAL');
        $this->base->exec("CREATE TABLE IF NOT EXISTS \"$tabla\" (id TEXT PRIMARY KEY, atributos TEXT NOT NULL, creada REAL NOT NULL, tocada REAL NOT NULL)");
        $this->base->exec("CREATE INDEX IF NOT EXISTS \"{$tabla}_tocada\" ON \"$tabla\" (tocada)");
        $this->base->exec("CREATE INDEX IF NOT EXISTS \"{$tabla}_creada\" ON \"$tabla\" (creada)");
    }

    public function recuperar(string $id): ?Sesion
    {
        $ahora = microtime(true);
        $fila = $this->ejecutar("SELECT atributos, creada, tocada FROM \"$this->tabla\" WHERE id = ?", [$id])->fetch(PDO::FETCH_NUM);
        if ($fila === false) {
            return null;
        }
        [$atributos, $creada, $tocada] = $fila;
        if ($this->vencida($creada, $tocada, $ahora)) {
            $this->borrar($id);
            return null;
        }
        if ($ahora - $tocada > $this->inactividad / 4) {
            $this->ejecutar("UPDATE \"$this->tabla\" SET tocada = ? WHERE id = ?", [$ahora, $id]);
        }
        return new Sesion($this, $id, json_decode($atributos, true, 2, JSON_THROW_ON_ERROR), true);
    }

    public function guardar(string $id, ?string $desde, array $cambios): ?string
    {
        $ahora = microtime(true);
        $this->base->exec('BEGIN IMMEDIATE');
        try {
            if ($desde === null) {
                $this->hacerSitio($ahora);
                $id = $this->escribir("INSERT INTO \"$this->tabla\" VALUES (?, ?, ?, ?)", $id, fn(string $id) => [$id, en_json(fundir([], $cambios)), $ahora, $ahora]);
                $this->base->exec('COMMIT');
                $this->filas++;
                return $id;
            }
            $fila = $this->ejecutar("SELECT atributos, creada, tocada FROM \"$this->tabla\" WHERE id = ?", [$desde])->fetch(PDO::FETCH_NUM);
            if ($fila === false || $this->vencida($fila[1], $fila[2], $ahora)) {
                $this->borrar($desde);
                $id = null;
            } else {
                $atributos = en_json(fundir(json_decode($fila[0], true, 2, JSON_THROW_ON_ERROR), $cambios));
                $id = $this->escribir("UPDATE \"$this->tabla\" SET id = ?, atributos = ?, tocada = ? WHERE id = ?", $id, fn(string $id) => [$id, $atributos, $ahora, $desde]);
            }
            $this->base->exec('COMMIT');
            return $id;
        } catch (Throwable $fallo) {
            $this->base->exec('ROLLBACK');
            throw $fallo;
        }
    }

    public function borrar(string $id): void
    {
        $this->filas -= $this->ejecutar("DELETE FROM \"$this->tabla\" WHERE id = ?", [$id])->rowCount();
    }

    private function escribir(string $orden, string $id, callable $valores): string
    {
        while (true) {
            try {
                $this->ejecutar($orden, $valores($id));
                return $id;
            } catch (PDOException $fallo) {
                if ($fallo->getCode() !== '23000') {
                    throw $fallo;
                }
                $id = identificador();
            }
        }
    }

    private function vencida(float $creada, float $tocada, float $ahora): bool
    {
        return $ahora - $tocada > $this->inactividad || $ahora - $creada > $this->vida;
    }

    private function hacerSitio(float $ahora): void
    {
        $lote = self::LOTE;
        if ($ahora >= $this->proximo) {
            $vencidas = $this->ejecutar("DELETE FROM \"$this->tabla\" WHERE rowid IN (SELECT rowid FROM \"$this->tabla\" WHERE tocada < ? OR creada < ? LIMIT $lote)", [$ahora - $this->inactividad, $ahora - $this->vida])->rowCount();
            $this->filas = (int) $this->base->query("SELECT count(*) FROM \"$this->tabla\"")->fetchColumn();
            $this->proximo = $ahora + ($vencidas === $lote ? 1 : 60);
        }
        $sobran = min($lote, $this->filas + 1 - $this->maximo);
        if ($sobran > 0) {
            $this->filas -= $this->ejecutar("DELETE FROM \"$this->tabla\" WHERE rowid IN (SELECT rowid FROM \"$this->tabla\" ORDER BY tocada LIMIT $sobran)", [])->rowCount();
        }
    }

    private function ejecutar(string $orden, array $valores): PDOStatement
    {
        $sentencia = $this->base->prepare($orden);
        $sentencia->execute($valores);
        return $sentencia;
    }
}

function en_json(array $atributos): string
{
    return json_encode($atributos, JSON_FORCE_OBJECT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}
