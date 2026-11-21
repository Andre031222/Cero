<?php

namespace Cero;

use Closure;
use InvalidArgumentException;
use LogicException;
use PDO;
use PDOException;
use PDOStatement;
use Pdo\Mysql;
use RuntimeException;
use SensitiveParameter;
use Throwable;

final class Binario
{
    public function __construct(public readonly string $octetos)
    {
    }
}

final class Db
{
    public readonly string $motor;
    private readonly Closure $abrir;
    private ?PDO $pdo;
    private int $profundidad = 0;
    private array $condenadas = [];

    public function __construct(string $dsn, ?string $usuario = null, #[SensitiveParameter] ?string $contrasena = null, array $opciones = [])
    {
        $this->motor = strstr($dsn, ':', true) ?: '';
        $opciones += [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_CASE => PDO::CASE_LOWER,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
        ] + ($this->motor === 'mysql' ? [Mysql::ATTR_FOUND_ROWS => true, Mysql::ATTR_MULTI_STATEMENTS => false] : []);
        $this->abrir = fn() => new PDO($dsn, $usuario, $contrasena, $opciones);
        $this->pdo = ($this->abrir)();
    }

    public function __debugInfo(): array
    {
        return ['motor' => $this->motor, 'profundidad' => $this->profundidad];
    }

    public function consultar(string $sql, array $valores = []): array
    {
        return array_map(leida(...), $this->correr($sql, $valores)->fetchAll());
    }

    public function una(string $sql, array $valores = []): ?array
    {
        $fila = $this->correr($sql, $valores)->fetch();
        return $fila ? leida($fila) : null;
    }

    public function valor(string $sql, array $valores = []): mixed
    {
        return leida($this->correr($sql, $valores)->fetch(PDO::FETCH_NUM) ?: [null])[0];
    }

    public function ejecutar(string $sql, array $valores = []): int
    {
        return $this->correr($sql, $valores)->rowCount();
    }

    public function directa(string $sql): int
    {
        return $this->sobrevivir(fn() => $this->conexion()->exec($sql), false);
    }

    public function insertar(string $tabla, array $fila, ?string $clave = 'id'): mixed
    {
        if (!$fila) {
            throw new InvalidArgumentException("no hay columnas que insertar en $tabla");
        }
        $sql = 'INSERT INTO ' . nombre($tabla) . ' (' . implode(', ', array_map(nombre(...), array_keys($fila))) . ') VALUES (' . implode(', ', array_fill(0, count($fila), '?')) . ')';
        $valores = array_values($fila);
        if ($clave === null || array_key_exists($clave, $fila)) {
            $this->correr($sql, $valores);
            return $clave === null ? null : $fila[$clave];
        }
        if ($this->motor === 'pgsql') {
            return $this->correr("$sql RETURNING " . nombre($clave), $valores)->fetchColumn();
        }
        $this->correr($sql, $valores);
        $id = $this->pdo->lastInsertId();
        return (string) (int) $id === $id ? (int) $id : $id;
    }

    public function actualizar(string $tabla, array $fila, string $donde, array $valores = []): int
    {
        if (!$fila) {
            throw new InvalidArgumentException("no hay columnas que actualizar en $tabla");
        }
        $columnas = implode(', ', array_map(fn($c) => nombre($c) . ' = ?', array_keys($fila)));
        return $this->ejecutar('UPDATE ' . nombre($tabla) . " SET $columnas WHERE $donde", [...array_values($fila), ...$valores]);
    }

    public function borrar(string $tabla, string $donde, array $valores = []): int
    {
        return $this->ejecutar('DELETE FROM ' . nombre($tabla) . " WHERE $donde", $valores);
    }

    public function pagina(string $sql, array $valores, int $pagina, int $tamano): array
    {
        if ($pagina < 1 || $tamano < 1 || $pagina - 1 > intdiv(PHP_INT_MAX, $tamano)) {
            throw new InvalidArgumentException('la página y el tamaño tienen que ser positivos, y el desplazamiento caber en un entero');
        }
        $total = (int) $this->valor("SELECT COUNT(*) FROM ($sql) cero_pagina", $valores);
        return [
            'filas' => $this->consultar("$sql LIMIT $tamano OFFSET " . ($pagina - 1) * $tamano, $valores),
            'pagina' => $pagina,
            'tamano' => $tamano,
            'total' => $total,
            'paginas' => (int) ceil($total / $tamano),
        ];
    }

    public function transaccion(callable $trabajo): mixed
    {
        $punto = 'cero_' . $this->profundidad;
        $this->profundidad ? $this->conexion()->exec("SAVEPOINT $punto") : $this->sobrevivir(fn() => $this->conexion()->beginTransaction(), true);
        $nivel = ++$this->profundidad;
        try {
            $resultado = $trabajo($this);
            if (isset($this->condenadas[$nivel])) {
                throw new RuntimeException('la transacción se deshace: una sentencia falló dentro y su error se atrapó');
            }
            if ($nivel > 1 && !$this->pdo->inTransaction()) {
                throw new LogicException('el motor confirmó la transacción al ejecutar DDL dentro de una anidada, y lo hecho hasta ahí ya no se puede deshacer: en MySQL el DDL va fuera de transaccion() o en una de primer nivel');
            }
            if ($nivel > 1) {
                $this->pdo->exec("RELEASE SAVEPOINT $punto");
            } elseif ($this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
            return $resultado;
        } catch (Throwable $fallo) {
            $this->deshacer($nivel > 1 ? $punto : null);
            throw $fallo;
        } finally {
            unset($this->condenadas[$nivel]);
            $this->profundidad--;
        }
    }

    private function correr(string $sql, array $valores): PDOStatement
    {
        return $this->sobrevivir(fn() => $this->preparada($sql, $valores), (bool) preg_match('/^\s*select\b/i', $sql));
    }

    private function sobrevivir(callable $paso, bool $repetible): mixed
    {
        try {
            return $paso();
        } catch (PDOException $fallo) {
            if ($this->profundidad) {
                $this->condenadas[$this->profundidad] = true;
                throw $fallo;
            }
            if (!$this->perdida($fallo)) {
                throw $fallo;
            }
            $this->pdo = null;
            if (!$repetible) {
                throw $fallo;
            }
            return $paso();
        }
    }

    private function preparada(string $sql, array $valores): PDOStatement
    {
        $sentencia = $this->conexion()->prepare($sql);
        foreach ($valores as $clave => $valor) {
            $sentencia->bindValue(is_int($clave) ? $clave + 1 : $clave, $valor instanceof Binario ? $valor->octetos : $valor, match (true) {
                $valor === null => PDO::PARAM_NULL,
                is_bool($valor) => PDO::PARAM_BOOL,
                is_int($valor) => PDO::PARAM_INT,
                $valor instanceof Binario, is_string($valor) && (str_contains($valor, "\0") || !preg_match('//u', $valor)) => PDO::PARAM_LOB,
                default => PDO::PARAM_STR,
            });
        }
        $sentencia->execute();
        return $sentencia;
    }

    private function deshacer(?string $punto): void
    {
        try {
            if ($punto !== null) {
                $this->pdo?->exec("ROLLBACK TO SAVEPOINT $punto");
            } elseif ($this->pdo?->inTransaction()) {
                $this->pdo->rollBack();
            }
        } catch (PDOException) {
            if ($punto === null) {
                $this->pdo = null;
            }
        }
    }

    private function perdida(PDOException $fallo): bool
    {
        $estado = (string) ($fallo->errorInfo[0] ?? '');
        return match ($this->motor) {
            'mysql' => in_array($fallo->errorInfo[1] ?? null, [2006, 2013, 4031], true),
            'pgsql' => $estado === 'HY000' || str_starts_with($estado, '08') || str_starts_with($estado, '57P0'),
            default => false,
        };
    }

    private function conexion(): PDO
    {
        return $this->pdo ??= ($this->abrir)();
    }
}

class Repositorio
{
    public function __construct(public readonly Db $db, public readonly string $tabla, public readonly string $clave = 'id')
    {
        nombre($tabla);
        nombre($clave);
    }

    public function buscar(mixed $id): ?array
    {
        return $this->db->una("SELECT * FROM $this->tabla WHERE $this->clave = ?", [$id]);
    }

    public function guardar(array $fila): mixed
    {
        $id = $fila[$this->clave] ?? null;
        if ($id !== null && $this->db->actualizar($this->tabla, $fila, "$this->clave = ?", [$id])) {
            return $id;
        }
        return $this->db->insertar($this->tabla, $fila, $this->clave);
    }

    public function borrar(mixed $id): bool
    {
        return $this->db->borrar($this->tabla, "$this->clave = ?", [$id]) > 0;
    }
}

final class Migraciones
{
    public function __construct(private readonly Db $db, private readonly string|array $origen, private readonly string $tabla = 'cero_migraciones')
    {
        nombre($tabla);
    }

    public function correr(): int
    {
        $anotadas = $this->anotadas();
        $aplicadas = 0;
        foreach ($this->leer() as $nombre => $sql) {
            $nombre = (string) $nombre;
            $huella = hash('sha256', $sql);
            if (isset($anotadas[$nombre])) {
                if ($anotadas[$nombre] !== $huella) {
                    throw new RuntimeException("la migración $nombre ya se aplicó y su contenido cambió desde entonces: escribe una migración nueva en vez de editar esta; si el cambio no altera el esquema, reparar() reescribe la huella");
                }
                continue;
            }
            $aplicar = function (Db $db) use ($nombre, $sql, $huella) {
                foreach (sentencias($sql, $db->motor) as $i => $sentencia) {
                    try {
                        $db->directa($sentencia);
                    } catch (PDOException $fallo) {
                        throw new RuntimeException("la migración $nombre falló en la sentencia " . ($i + 1) . ": {$fallo->getMessage()}", 0, $fallo);
                    }
                }
                $db->ejecutar("INSERT INTO $this->tabla (nombre, huella, aplicada) VALUES (?, ?, ?)", [$nombre, $huella, time()]);
            };
            str_contains($nombre, 'sin_transaccion') ? $aplicar($this->db) : $this->db->transaccion($aplicar);
            $aplicadas++;
        }
        return $aplicadas;
    }

    public function aplicadas(): array
    {
        return array_keys($this->anotadas());
    }

    public function reparar(): array
    {
        $anotadas = $this->anotadas();
        $reparadas = [];
        foreach ($this->leer() as $nombre => $sql) {
            $huella = hash('sha256', $sql);
            if (isset($anotadas[$nombre]) && $anotadas[$nombre] !== $huella) {
                $this->db->ejecutar("UPDATE $this->tabla SET huella = ? WHERE nombre = ?", [$huella, (string) $nombre]);
                $reparadas[] = (string) $nombre;
            }
        }
        return $reparadas;
    }

    private function anotadas(): array
    {
        $this->db->directa("CREATE TABLE IF NOT EXISTS $this->tabla (nombre VARCHAR(255) PRIMARY KEY, huella CHAR(64) NOT NULL, aplicada BIGINT NOT NULL)");
        $filas = $this->db->consultar("SELECT nombre, huella FROM $this->tabla ORDER BY aplicada, nombre");
        return array_combine(array_map(strval(...), array_column($filas, 'nombre')), array_column($filas, 'huella'));
    }

    private function leer(): array
    {
        if (is_string($this->origen)) {
            is_dir($this->origen) or throw new RuntimeException("no existe el directorio de migraciones: $this->origen");
            $archivos = glob("$this->origen/*.sql");
            $migraciones = array_combine(array_map(basename(...), $archivos), array_map(file_get_contents(...), $archivos));
        }
        $migraciones ??= $this->origen;
        ksort($migraciones, SORT_STRING);
        return $migraciones;
    }
}

function leida(array $fila): array
{
    return array_map(fn($valor) => is_resource($valor) ? stream_get_contents($valor) : $valor, $fila);
}

function nombre(string $nombre): string
{
    if (!preg_match('/^[A-Za-z_]\w*(\.[A-Za-z_]\w*)?\z/', $nombre)) {
        throw new InvalidArgumentException("identificador no admitido: '$nombre'");
    }
    return $nombre;
}

function sentencias(string $guion, string $motor): array
{
    $mysql = $motor === 'mysql';
    $pg = $motor === 'pgsql';
    $paradas = "'\"`;-/" . ($mysql ? '#' : '') . ($pg ? '$' : '');
    $n = strlen($guion);
    $partes = [];
    $actual = '';
    $i = 0;
    while ($i < $n) {
        $tramo = strcspn($guion, $paradas, $i);
        $actual .= substr($guion, $i, $tramo);
        if (($i += $tramo) >= $n) {
            break;
        }
        $c = $guion[$i];
        $siguiente = $guion[$i + 1] ?? '';
        $fin = $i + 1;
        if ($c === ';') {
            $partes[] = $actual;
            $actual = '';
        } elseif ($c === "'" || $c === '"' || $c === '`') {
            $barra = $mysql && $c !== '`' || $pg && $c === "'" && in_array($actual[-1] ?? '', ['E', 'e'], true) && !preg_match('/[\w$]/', $actual[-2] ?? ' ');
            $fin = fin_de_cita($guion, $i, $c, $barra);
            $actual .= substr($guion, $i, $fin - $i);
        } elseif ($c === '#' || $c === '-' && $siguiente === '-' && (!$mysql || ($guion[$i + 2] ?? ' ') <= ' ')) {
            $fin = strpos($guion, "\n", $i) ?: $n;
            $actual .= ' ';
        } elseif ($c === '/' && $siguiente === '*') {
            $fin = fin_de_bloque($guion, $i, $pg);
            $actual .= $mysql && in_array($guion[$i + 2] ?? '', ['!', '+'], true) ? substr($guion, $i, $fin - $i) : ' ';
        } elseif ($c === '$' && !preg_match('/[\w$]/', $actual[-1] ?? ' ') && preg_match('/\G\$(?:[A-Za-z_]\w*+)?\$/', $guion, $etiqueta, 0, $i)) {
            $cierre = strpos($guion, $etiqueta[0], $i + strlen($etiqueta[0]));
            $fin = $cierre === false ? $n : $cierre + strlen($etiqueta[0]);
            $actual .= substr($guion, $i, $fin - $i);
        } else {
            $actual .= $c;
        }
        $i = $fin;
    }
    $partes[] = $actual;
    return array_values(array_filter(array_map(trim(...), $partes), fn($p) => $p !== ''));
}

function fin_de_cita(string $guion, int $i, string $comilla, bool $barra): int
{
    $n = strlen($guion);
    $paradas = $barra ? "$comilla\\" : $comilla;
    $j = $i + 1;
    while ($j < $n) {
        $j += strcspn($guion, $paradas, $j);
        if ($j >= $n) {
            break;
        }
        if ($guion[$j] !== '\\' && ($guion[$j + 1] ?? '') !== $comilla) {
            return $j + 1;
        }
        $j += 2;
    }
    return $n;
}

function fin_de_bloque(string $guion, int $i, bool $anida): int
{
    $abiertos = 1;
    $j = $i + 2;
    while ($abiertos && preg_match($anida ? '~/\*|\*/~' : '~\*/~', $guion, $marca, PREG_OFFSET_CAPTURE, $j)) {
        $j = $marca[0][1] + 2;
        $abiertos += $marca[0][0] === '/*' ? 1 : -1;
    }
    return $abiertos ? strlen($guion) : $j;
}
