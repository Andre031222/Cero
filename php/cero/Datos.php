<?php

namespace Cero;

use InvalidArgumentException;
use PDO;
use PDOException;
use PDOStatement;
use Pdo\Mysql;
use RuntimeException;
use SensitiveParameter;
use Throwable;

final class Db
{
    public readonly string $motor;
    private ?PDO $pdo;
    private int $profundidad = 0;

    public function __construct(
        private readonly string $dsn,
        private readonly ?string $usuario = null,
        #[SensitiveParameter] private readonly ?string $contrasena = null,
        private readonly array $opciones = [],
    ) {
        $this->motor = strstr($dsn, ':', true) ?: '';
        $this->pdo = $this->abrir();
    }

    public function consultar(string $sql, array $valores = []): array
    {
        return $this->correr($sql, $valores)->fetchAll();
    }

    public function una(string $sql, array $valores = []): ?array
    {
        return $this->correr($sql, $valores)->fetch() ?: null;
    }

    public function valor(string $sql, array $valores = []): mixed
    {
        return ($this->correr($sql, $valores)->fetch(PDO::FETCH_NUM) ?: [null])[0];
    }

    public function ejecutar(string $sql, array $valores = []): int
    {
        return $this->correr($sql, $valores)->rowCount();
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
        return ctype_digit($id) ? (int) $id : $id;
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
        if ($pagina < 1 || $tamano < 1) {
            throw new InvalidArgumentException('la página y el tamaño tienen que ser positivos');
        }
        $total = (int) $this->valor("SELECT COUNT(*) FROM ($sql) cero_pagina", $valores);
        return [
            'filas' => $this->consultar("$sql LIMIT $tamano OFFSET " . ($pagina - 1) * $tamano, $valores),
            'pagina' => $pagina,
            'tamano' => $tamano,
            'total' => $total,
            'paginas' => intdiv($total + $tamano - 1, $tamano),
        ];
    }

    public function transaccion(callable $trabajo): mixed
    {
        $punto = 'cero_' . $this->profundidad;
        $this->profundidad ? $this->conexion()->exec("SAVEPOINT $punto") : $this->sobrevivir(fn() => $this->conexion()->beginTransaction(), true);
        $this->profundidad++;
        try {
            $resultado = $trabajo($this);
            if ($this->profundidad > 1) {
                $this->pdo->exec("RELEASE SAVEPOINT $punto");
            } elseif ($this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
            return $resultado;
        } catch (Throwable $fallo) {
            $this->deshacer($this->profundidad > 1 ? $punto : null);
            throw $fallo;
        } finally {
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
            if ($this->profundidad || !$this->perdida($fallo)) {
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
            $sentencia->bindValue(is_int($clave) ? $clave + 1 : $clave, $valor, match (true) {
                $valor === null => PDO::PARAM_NULL,
                is_bool($valor) => PDO::PARAM_BOOL,
                is_int($valor) => PDO::PARAM_INT,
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
            'mysql' => in_array($fallo->errorInfo[1] ?? null, [2006, 2013], true),
            'pgsql' => $estado === 'HY000' || str_starts_with($estado, '08') || str_starts_with($estado, '57P0'),
            default => false,
        };
    }

    private function conexion(): PDO
    {
        return $this->pdo ??= $this->abrir();
    }

    private function abrir(): PDO
    {
        return new PDO($this->dsn, $this->usuario, $this->contrasena, $this->opciones + [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_CASE => PDO::CASE_LOWER,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
        ] + ($this->motor === 'mysql' ? [Mysql::ATTR_FOUND_ROWS => true] : []));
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
            $huella = hash('sha256', $sql);
            if (isset($anotadas[$nombre])) {
                if ($anotadas[$nombre] !== $huella) {
                    throw new RuntimeException("la migración $nombre ya se aplicó y su contenido cambió desde entonces: escribe una migración nueva en vez de editar esta; si el cambio no altera el esquema, reparar() reescribe la huella");
                }
                continue;
            }
            $this->db->transaccion(function (Db $db) use ($nombre, $sql, $huella) {
                foreach (sentencias($sql) as $i => $sentencia) {
                    try {
                        $db->ejecutar($sentencia);
                    } catch (PDOException $fallo) {
                        throw new RuntimeException("la migración $nombre falló en la sentencia " . ($i + 1) . ": {$fallo->getMessage()}", 0, $fallo);
                    }
                }
                $db->ejecutar("INSERT INTO $this->tabla (nombre, huella, aplicada) VALUES (?, ?, ?)", ["$nombre", $huella, time()]);
            });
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
            if (isset($anotadas[$nombre]) && $anotadas[$nombre] !== hash('sha256', $sql)) {
                $this->db->ejecutar("UPDATE $this->tabla SET huella = ? WHERE nombre = ?", [hash('sha256', $sql), "$nombre"]);
                $reparadas[] = $nombre;
            }
        }
        return $reparadas;
    }

    private function anotadas(): array
    {
        $this->db->ejecutar("CREATE TABLE IF NOT EXISTS $this->tabla (nombre VARCHAR(255) PRIMARY KEY, huella CHAR(64) NOT NULL, aplicada BIGINT NOT NULL)");
        $filas = $this->db->consultar("SELECT nombre, huella FROM $this->tabla ORDER BY aplicada, nombre");
        return array_combine(array_map(strval(...), array_column($filas, 'nombre')), array_column($filas, 'huella'));
    }

    private function leer(): array
    {
        $migraciones = $this->origen;
        if (is_string($migraciones)) {
            is_dir($migraciones) or throw new RuntimeException("no existe el directorio de migraciones: $migraciones");
            $archivos = glob("$migraciones/*.sql");
            $migraciones = array_combine(array_map(basename(...), $archivos), array_map(file_get_contents(...), $archivos));
        }
        ksort($migraciones, SORT_STRING);
        return $migraciones;
    }
}

function nombre(string $nombre): string
{
    if (!preg_match('/^[A-Za-z_]\w*(\.[A-Za-z_]\w*)?\z/', $nombre)) {
        throw new InvalidArgumentException("identificador no admitido: '$nombre'");
    }
    return $nombre;
}

function sentencias(string $guion): array
{
    preg_match_all('~\'(?:[^\']++|\'\')*+\'?|"(?:[^"]++|"")*+"?|--[^\n]*+|(?<bloque>/\*(?:(?&bloque)|.)*?\*/)|\$(?<etiqueta>(?:[A-Za-z_]\w*)?)\$.*?\$\k<etiqueta>\$|;|[^\'"$;/-]++|.~s', $guion, $piezas);
    $partes = [''];
    foreach ($piezas[0] as $pieza) {
        if ($pieza === ';') {
            $partes[] = '';
        } else {
            $partes[array_key_last($partes)] .= str_starts_with($pieza, '--') || str_starts_with($pieza, '/*') ? ' ' : $pieza;
        }
    }
    return array_values(array_filter(array_map(trim(...), $partes), fn($p) => $p !== ''));
}
