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
