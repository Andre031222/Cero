<?php

require __DIR__ . '/../cero.php';

final class Fallo extends Exception
{
}

function igual(mixed $esperado, mixed $visto, string $que = ''): void
{
    if ($esperado !== $visto) {
        throw new Fallo(trim("$que: esperado " . var_export($esperado, true) . ', visto ' . var_export($visto, true), ': '));
    }
}

function cierto(bool $condicion, string $que): void
{
    if (!$condicion) {
        throw new Fallo($que);
    }
}

function lanza(string $clase, callable $codigo, string $que = ''): void
{
    try {
        $codigo();
    } catch (Throwable $fallo) {
        if ($fallo instanceof $clase) {
            return;
        }
        throw new Fallo("$que: esperaba $clase, saltó " . $fallo::class . ": {$fallo->getMessage()}");
    }
    throw new Fallo("$que: esperaba $clase y no saltó nada");
}

function puerto_libre(): int
{
    $oyente = stream_socket_server('tcp://127.0.0.1:0');
    $puerto = (int) substr(strrchr(stream_socket_get_name($oyente, false), ':'), 1);
    fclose($oyente);
    return $puerto;
}

function arrancar(array $orden, array $cola = [], array $envoltura = []): array
{
    $puerto = puerto_libre();
    $nulo = ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'];
    $proceso = proc_open([...$envoltura, PHP_BINARY, ...$orden, (string) $puerto, ...$cola], [0 => ['pipe', 'r'], 1 => $nulo, 2 => $nulo], $tubos);
    $limite = microtime(true) + 10;
    while (($s = @stream_socket_client("tcp://127.0.0.1:$puerto", $e, $m, 0.2)) === false) {
        if (microtime(true) > $limite || !proc_get_status($proceso)['running']) {
            proc_terminate($proceso, 9);
            throw new Fallo("el servidor no llegó a escuchar en $puerto");
        }
        usleep(50000);
    }
    fclose($s);
    return [$proceso, $puerto];
}

function conforme(): array
{
    return arrancar([dirname(__DIR__) . '/conforme.php']);
}

function a_mano(string $codigo): array
{
    $cero = var_export(dirname(__DIR__) . '/cero.php', true);
    return arrancar(['-r', "require $cero; $codigo", '--']);
}

function parar(array $servidor): void
{
    proc_terminate($servidor[0], 9);
    proc_close($servidor[0]);
}

function conectar(int $puerto)
{
    $s = stream_socket_client("tcp://127.0.0.1:$puerto", $e, $m, 5);
    stream_set_timeout($s, 5);
    return $s;
}

function hablar(int $puerto, string $peticion): string
{
    $s = conectar($puerto);
    fwrite($s, $peticion);
    $respuesta = stream_get_contents($s);
    fclose($s);
    return $respuesta;
}

$antes = get_defined_functions()['user'];
foreach (array_slice($argv, 1) ?: glob(__DIR__ . '/prueba_*.php') as $archivo) {
    require $archivo;
}
$pruebas = array_values(array_filter(
    array_diff(get_defined_functions()['user'], $antes),
    fn($f) => str_starts_with($f, 'prueba_'),
));
$fallos = 0;
$inicio = hrtime(true);
foreach ($pruebas as $prueba) {
    try {
        $prueba();
        echo "  OK  $prueba\n";
    } catch (Throwable $fallo) {
        $fallos++;
        echo "  FALLA $prueba\n        " . ($fallo instanceof Fallo ? '' : $fallo::class . ': ') . $fallo->getMessage() . "\n";
    }
}
$total = count($pruebas);
printf("\n%d pruebas · %d pasan · %d fallan · %.1f s\n", $total, $total - $fallos, $fallos, (hrtime(true) - $inicio) / 1e9);
exit($fallos ? 1 : 0);
