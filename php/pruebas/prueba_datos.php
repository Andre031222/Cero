<?php

use Cero\Db;
use Cero\Migraciones;
use Cero\Repositorio;
use function Cero\sentencias;

function motor_de_datos(string $nombre): ?Db
{
    [$dsn, $usuario, $contrasena] = [
        'SQLite' => ['sqlite::memory:', null, null],
        'PostgreSQL' => ['pgsql:host=127.0.0.1;port=55432;dbname=ceropruebas', 'postgres', 'cero'],
        'MySQL' => ['mysql:host=127.0.0.1;port=53306;dbname=ceropruebas', 'root', 'cero'],
    ][$nombre];
    try {
        return new Db($dsn, $usuario, $contrasena, [PDO::ATTR_TIMEOUT => 2]);
    } catch (PDOException $fallo) {
        echo "  omitido: $nombre no está accesible en $dsn (" . strtok($fallo->getMessage(), "\n") . ")\n";
        return null;
    }
}

function serial_de(Db $db): string
{
    return ['sqlite' => 'INTEGER PRIMARY KEY AUTOINCREMENT', 'pgsql' => 'BIGSERIAL PRIMARY KEY', 'mysql' => 'BIGINT AUTO_INCREMENT PRIMARY KEY'][$db->motor];
}

function articulo(string $titulo, string $precio = '1.00', bool $publicado = true): array
{
    return ['titulo' => $titulo, 'precio_venta' => $precio, 'publicado' => $publicado, 'creado' => '2026-08-01'];
}

function bateria_de_datos(string $nombre): void
{
    $db = motor_de_datos($nombre);
    if ($db === null) {
        return;
    }
    foreach (['articulos', 'inventario', 'rota_a', 'cero_mig_prueba'] as $tabla) {
        $db->ejecutar("DROP TABLE IF EXISTS $tabla");
    }
    $db->ejecutar('CREATE TABLE articulos (id ' . serial_de($db) . ', titulo VARCHAR(120) NOT NULL, precio_venta DECIMAL(10, 2) NOT NULL, publicado BOOLEAN NOT NULL, creado DATE NOT NULL)');
    escritura_y_claves($db);
    lectura_y_tipos($db);
    paginas($db);
    transacciones($db);
    repositorio($db);
    migraciones($db);
}

function escritura_y_claves(Db $db): void
{
    $id = $db->insertar('articulos', articulo('Primero', '19.90'));
    cierto(is_int($id) && $id > 0, "insertar devuelve la clave generada ($id)");
    $segundo = $db->insertar('articulos', articulo('Segundo', '5.00', false));
    cierto($segundo > $id, 'la segunda clave es mayor');
    igual(1, $db->actualizar('articulos', ['titulo' => 'Primero corregido'], 'id = ?', [$id]), 'actualizar cuenta una fila');
    igual(1, $db->actualizar('articulos', ['titulo' => 'Primero corregido'], 'id = ?', [$id]), 'y la cuenta aunque no cambie nada');
    igual('Primero corregido', $db->una('SELECT titulo FROM articulos WHERE id = ?', [$id])['titulo'], 'el cambio se lee');
    $malicioso = "x'); DROP TABLE articulos; --";
    $otro = $db->insertar('articulos', articulo($malicioso));
    igual($malicioso, $db->valor('SELECT titulo FROM articulos WHERE id = ?', [$otro]), 'un valor con SQL dentro se guarda tal cual');
    igual(1, $db->borrar('articulos', 'id = ?', [$otro]), 'borrar cuenta una fila');
    lanza(InvalidArgumentException::class, fn() => $db->insertar('articulos', ['titulo; DROP TABLE articulos' => 'x']), 'un nombre de columna raro no entra en el SQL');
    lanza(InvalidArgumentException::class, fn() => $db->actualizar('articulos', [], 'id = 1'), 'actualizar sin columnas');
    igual(7, $db->insertar('articulos', ['id' => 7] + articulo('Con clave')), 'con la clave puesta, insertar la devuelve');
    igual(null, $db->insertar('articulos', articulo('Sin clave'), null), 'con clave null no devuelve nada');
    $db->borrar('articulos', 'id = 7 OR titulo = ?', ['Sin clave']);
}

function lectura_y_tipos(Db $db): void
{
    igual(2, count($db->consultar('SELECT * FROM articulos')), 'consultar trae las dos filas');
    igual(1, count($db->consultar('SELECT * FROM articulos WHERE publicado = ?', [true])), 'un booleano como parámetro');
    igual(1, count($db->consultar('SELECT * FROM articulos WHERE publicado = :p AND titulo <> :t', ['p' => false, 't' => 'nada'])), 'parámetros con nombre');
    igual(2, (int) $db->valor('SELECT COUNT(*) FROM articulos'), 'valor da la primera columna');
    igual(null, $db->una('SELECT * FROM articulos WHERE id = ?', [9999]), 'una sin fila es null');
    igual(null, $db->valor('SELECT id FROM articulos WHERE id = ?', [9999]), 'valor sin fila es null');
    igual(false, (bool) $db->valor('SELECT publicado FROM articulos WHERE titulo = ?', ['Segundo']), 'un falso que se lee no es la fila ausente');
    $fila = $db->una('SELECT * FROM articulos WHERE titulo = ?', ['Segundo']);
    cierto(is_int($fila['id']), 'la clave vuelve como entero');
    igual(5.0, (float) $fila['precio_venta'], 'el decimal');
    igual(false, (bool) $fila['publicado'], 'el booleano falso');
    igual('2026-08-01', substr((string) $fila['creado'], 0, 10), 'la fecha');
    $alias = $db->una('SELECT titulo AS TITULO_MAYUS, COUNT(*) AS Total FROM articulos WHERE titulo = ? GROUP BY titulo', ['Segundo']);
    igual(['titulo_mayus', 'total'], array_keys($alias), 'las columnas vuelven en minúsculas en todos los motores');
}

function paginas(Db $db): void
{
    $db->transaccion(function (Db $db) {
        for ($i = 3; $i <= 12; $i++) {
            $db->insertar('articulos', articulo("Artículo $i", "$i.50", $i % 2 === 0));
        }
    });
    $primera = $db->pagina('SELECT * FROM articulos ORDER BY id', [], 1, 5);
    igual([5, 12, 3], [count($primera['filas']), $primera['total'], $primera['paginas']], 'la página 1');
    igual(2, count($db->pagina('SELECT * FROM articulos ORDER BY id', [], 3, 5)['filas']), 'la página 3 trae las dos que quedan');
    $filtrada = $db->pagina('SELECT * FROM articulos WHERE publicado = ?', [true], 1, 4);
    igual([4, 6], [count($filtrada['filas']), $filtrada['total']], 'con filtro');
    lanza(InvalidArgumentException::class, fn() => $db->pagina('SELECT * FROM articulos', [], 0, 5), 'la página 0');
}

function transacciones(Db $db): void
{
    $contar = fn() => (int) $db->valor('SELECT COUNT(*) FROM articulos');
    $antes = $contar();
    igual('hecho', $db->transaccion(function (Db $db) {
        $db->insertar('articulos', articulo('Dentro'));
        return 'hecho';
    }), 'devuelve lo que devuelve el trabajo');
    igual($antes + 1, $contar(), 'la confirmada persiste');
    lanza(DomainException::class, fn() => $db->transaccion(function (Db $db) {
        $db->insertar('articulos', articulo('Se deshace'));
        throw new DomainException('provocado');
    }), 'la excepción sale');
    igual($antes + 1, $contar(), 'y la transacción se deshizo');
    $db->transaccion(function (Db $db) {
        $db->insertar('articulos', articulo('Fuera'));
        try {
            $db->transaccion(function (Db $db) {
                $db->insertar('articulos', articulo('Anidada'));
                throw new DomainException('provocado');
            });
        } catch (DomainException) {
        }
        $db->transaccion(fn(Db $db) => $db->insertar('articulos', articulo('Anidada buena')));
    });
    igual(['Anidada buena', 'Fuera'], array_column($db->consultar("SELECT titulo FROM articulos WHERE titulo IN ('Fuera', 'Anidada', 'Anidada buena') ORDER BY titulo"), 'titulo'), 'la anidada deshace solo lo suyo');
    $db->transaccion(fn() => null);
    igual($antes + 3, $contar(), 'y después se trabaja fuera de transacción');
}

function repositorio(Db $db): void
{
    $repo = new Repositorio($db, 'articulos');
    $id = $repo->guardar(articulo('Del repositorio', '42.00'));
    cierto($id > 0, 'guardar una nueva devuelve su clave');
    igual('Del repositorio', $repo->buscar($id)['titulo'], 'buscar');
    igual($id, $repo->guardar(['id' => $id, 'titulo' => 'Cambiado'] + articulo('')), 'guardar una que existe la actualiza');
    igual($id, $repo->guardar(['id' => $id, 'titulo' => 'Cambiado'] + articulo('')), 'también si no cambia nada');
    igual(1, (int) $db->valor('SELECT COUNT(*) FROM articulos WHERE titulo = ?', ['Cambiado']), 'sin duplicarla');
    igual(5000, $repo->guardar(['id' => 5000] + articulo('Con clave nueva')), 'con una clave que no existe, la inserta');
    cierto($repo->borrar($id), 'borrar');
    cierto(!$repo->borrar($id), 'borrar otra vez no borra nada');
    igual(null, $repo->buscar($id), 'y ya no está');
    lanza(InvalidArgumentException::class, fn() => new Repositorio($db, 'articulos where 1=1'), 'una tabla con un nombre raro');
}

function migraciones(Db $db): void
{
    $directorio = sys_get_temp_dir() . '/cero-migraciones-' . bin2hex(random_bytes(6));
    mkdir($directorio);
    register_shutdown_function(function () use ($directorio) {
        array_map(unlink(...), glob("$directorio/*"));
        rmdir($directorio);
    });
    file_put_contents("$directorio/002_datos.sql", "INSERT INTO inventario (nombre) VALUES ('uno;dos');\nINSERT INTO inventario (nombre) VALUES ('tres');");
    file_put_contents("$directorio/001_inventario.sql", 'CREATE TABLE inventario (nombre VARCHAR(40) NOT NULL); -- la tabla');
    $migraciones = new Migraciones($db, $directorio, 'cero_mig_prueba');
    igual(2, $migraciones->correr(), 'aplica las dos');
    igual(['001_inventario.sql', '002_datos.sql'], $migraciones->aplicadas(), 'en orden de nombre, y las anota');
    igual(['tres', 'uno;dos'], array_column($db->consultar('SELECT nombre FROM inventario ORDER BY nombre'), 'nombre'), 'el punto y coma del literal no parte la sentencia');
    igual(0, $migraciones->correr(), 'la segunda vez no hace nada');
    file_put_contents("$directorio/002_datos.sql", "INSERT INTO inventario (nombre) VALUES ('tres');\n", FILE_APPEND);
    try {
        $migraciones->correr();
        throw new Fallo('editar una aplicada tenía que fallar');
    } catch (RuntimeException $fallo) {
        cierto(str_contains($fallo->getMessage(), 'cambió desde entonces') && str_contains($fallo->getMessage(), 'migración nueva'), "editar una aplicada falla y dice qué hacer: {$fallo->getMessage()}");
    }
    igual(['002_datos.sql'], $migraciones->reparar(), 'reparar dice qué huellas reescribió');
    igual([0, []], [$migraciones->correr(), $migraciones->reparar()], 'y después todo pasa sin tocar nada');
    file_put_contents("$directorio/003_rota.sql", 'CREATE TABLE rota_a (x INT); INSERT INTO no_existe VALUES (1);');
    try {
        $migraciones->correr();
        throw new Fallo('una migración rota tenía que fallar');
    } catch (RuntimeException $fallo) {
        cierto(str_contains($fallo->getMessage(), 'la migración 003_rota.sql falló en la sentencia 2'), "dice cuál y en qué sentencia: {$fallo->getMessage()}");
    }
    igual(2, count($migraciones->aplicadas()), 'la rota no queda anotada');
    $quedo = in_array('rota_a', array_map(strtolower(...), array_column(tablas($db), 'nombre')), true);
    igual($db->motor === 'mysql', $quedo, 'su DDL se deshace salvo en MySQL, que confirma en cada DDL');
    lanza(RuntimeException::class, fn() => (new Migraciones($db, "$directorio/no"))->correr(), 'un directorio que no existe');
    $db->ejecutar('DROP TABLE IF EXISTS rota_a');
    $db->ejecutar('DROP TABLE cero_mig_prueba');
    igual(2, (new Migraciones($db, ['b' => 'DROP TABLE inventario', 'a' => "INSERT INTO inventario (nombre) VALUES ('cuatro')"], 'cero_mig_prueba'))->correr(), 'también desde un arreglo, en orden de clave');
    $db->ejecutar('DROP TABLE cero_mig_prueba');
}

function tablas(Db $db): array
{
    return $db->consultar(match ($db->motor) {
        'sqlite' => "SELECT name AS nombre FROM sqlite_master WHERE type = 'table'",
        'mysql' => 'SELECT table_name AS nombre FROM information_schema.tables WHERE table_schema = DATABASE()',
        default => 'SELECT table_name AS nombre FROM information_schema.tables WHERE table_schema = current_schema()',
    });
}

function cortar(Db $db, Db $verdugo): void
{
    $db->motor === 'pgsql'
        ? $verdugo->valor('SELECT pg_terminate_backend(?)', [$db->valor('SELECT pg_backend_pid()')])
        : $verdugo->ejecutar('KILL ' . (int) $db->valor('SELECT CONNECTION_ID()'));
    usleep(100000);
}

function reconexion(string $nombre): void
{
    $db = motor_de_datos($nombre);
    if ($db === null) {
        return;
    }
    $verdugo = motor_de_datos($nombre);
    $db->ejecutar('DROP TABLE IF EXISTS cortes');
    $db->ejecutar('CREATE TABLE cortes (n INT)');
    cortar($db, $verdugo);
    igual(1, $db->valor('SELECT 1'), 'una lectura tras perder la conexión se repite en una nueva');
    cortar($db, $verdugo);
    lanza(PDOException::class, fn() => $db->ejecutar('INSERT INTO cortes VALUES (1)'), 'una escritura no se repite: pudo haberse hecho');
    igual(0, (int) $db->valor('SELECT COUNT(*) FROM cortes'), 'y la siguiente llamada ya tiene conexión');
    lanza(PDOException::class, fn() => $db->transaccion(function (Db $db) use ($verdugo) {
        $db->ejecutar('INSERT INTO cortes VALUES (2)');
        cortar($db, $verdugo);
        $db->ejecutar('INSERT INTO cortes VALUES (3)');
    }), 'dentro de una transacción el corte sale como excepción');
    igual(0, (int) $db->valor('SELECT COUNT(*) FROM cortes'), 'y no queda nada de ella');
    cortar($db, $verdugo);
    $db->transaccion(fn(Db $db) => $db->ejecutar('INSERT INTO cortes VALUES (4)'));
    igual(4, $db->valor('SELECT n FROM cortes'), 'una transacción que empieza sin conexión la reabre');
    $db->ejecutar('DROP TABLE cortes');
}

function prueba_datos_sentencias(): void
{
    igual(["insert into t values ('a;b')"], sentencias("insert into t values ('a;b');"), 'un literal con punto y coma');
    igual(["insert into t values ('a''b;c')"], sentencias("insert into t values ('a''b;c');"), "las comillas escapadas ('')");
    igual(['create table "raro;nombre" (id int)'], sentencias('create table "raro;nombre" (id int);'), 'un identificador entre comillas dobles');
    igual(['select 1', 'select 2'], sentencias("select 1; -- ojo; aquí\nselect 2;"), 'un comentario de línea');
    igual(['select 1'], sentencias('/* ojo; aquí */ select 1;'), 'un comentario de bloque');
    igual(['select 1'], sentencias('/* fuera /* dentro; */ sigue; */ select 1;'), 'los de bloque anidan, como en PostgreSQL');
    igual(1, count(sentencias('create function f() returns int as $$ begin a; b; end; $$ language plpgsql;')), 'un cuerpo $$ … $$ llega entero');
    igual(1, count(sentencias('create function f() as $cuerpo$ x; $$ y; $cuerpo$;')), 'y con etiqueta');
    igual(['select $1', 'select 2'], sentencias('select $1; select 2'), 'un $1 no abre nada, y la última no necesita punto y coma');
    igual([], sentencias(" ;\n-- nada\n; "), 'sin sentencias');
}

function prueba_datos_sqlite(): void
{
    bateria_de_datos('SQLite');
}

function prueba_datos_postgresql(): void
{
    bateria_de_datos('PostgreSQL');
}

function prueba_datos_mysql(): void
{
    bateria_de_datos('MySQL');
}

function prueba_datos_reconexion_postgresql(): void
{
    reconexion('PostgreSQL');
}

function prueba_datos_reconexion_mysql(): void
{
    reconexion('MySQL');
}
