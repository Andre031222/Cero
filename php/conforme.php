<?php

require __DIR__ . '/cero.php';

use Cero\Acceso;
use Cero\Csrf;
use Cero\Metricas;
use Cero\Peticion;
use Cero\Rechazo;
use Cero\Registro;
use Cero\Respuesta;
use Cero\Salud;
use function Cero\{json, servidor, token_csrf};

const IGNORADAS = ['/salud', '/metricas', '/control'];
const SECRETO_DE_AVISOS = 'cero-conformidad-pagos-no-es-un-secreto';

$entorno = fn(string $nombre) => getenv($nombre) ?: null;
$registro = new Registro($entorno('CERO_CONF_LOG'), $entorno('CERO_CONF_NIVEL') ?? 'INFO');
$interruptores = ['uno' => 'bien', 'dos' => 'bien'];
$salud = new Salud(publico: $entorno('CERO_CONF_SALUD_PUBLICA') === '1');
foreach (array_keys($interruptores) as $nombre) {
    $salud->comprobacion($nombre, function () use (&$interruptores, $nombre) {
        if ($interruptores[$nombre] === 'lanza') {
            throw new RuntimeException("la comprobación $nombre no responde");
        }
        return $interruptores[$nombre] === 'bien';
    });
}
$metricas = new Metricas(ignoradas: IGNORADAS);
$cuentas = ['avisos' => 0, 'cobros' => 0];
$eco = fn(Peticion $p) => new Respuesta(200, [['Content-Type', 'application/octet-stream']], $p->cuerpo);
$servidor = servidor()
    ->registro($registro)
    ->metricas($metricas)
    ->acceso(new Acceso($entorno('CERO_CONF_ACCESO'), ignoradas: IGNORADAS))
    ->get('/', fn() => "cero, conforme\n")
    ->get('/eco', $eco)
    ->post('/eco', $eco)
    ->post('/cabecera', fn(Peticion $p) => new Respuesta(200, [['X-Valor', $p->cuerpo]], 'ok'))
    ->get('/texto', fn() => 'texto')
    ->get('/rut/a/{x}', fn(Peticion $p) => 'x=' . $p->variable('x'))
    ->get('/grande', fn() => str_repeat('x', 1 << 20))
    ->get('/descarga', fn() => str_repeat('x', 32 << 20))
    ->get('/falla/excepcion', fn() => throw new RuntimeException('SECRETO-7f3'))
    ->get('/falla/vista', fn() => new Respuesta(200, [['X-Vista', "\n"]]))
    ->get('/salud/vida', $salud->vivo(...))
    ->get('/salud/lista', $salud->listo(...))
    ->post('/control/salud/{n}', function (string $n, string $estado = 'bien') use (&$interruptores) {
        if (!isset($interruptores[$n])) {
            throw new Rechazo(404, 'no existe esa comprobación');
        }
        $interruptores[$n] = $estado;
        return null;
    })
    ->csrf(new Csrf(['/eco', '/cabecera', '/control', '/pagos/cobro']))
    ->idempotente()
    ->aviso('/pagos/aviso', SECRETO_DE_AVISOS, function (Peticion $p) use (&$cuentas) {
        $evento = $p->json();
        if (($evento->tipo ?? null) === 'falla') {
            throw new RuntimeException('el aviso falla a propósito');
        }
        usleep((int) ($evento->espera ?? 0) * 1000);
        $cuentas['avisos']++;
        return json(['id' => $evento->id ?? null]);
    })
    ->post('/pagos/cobro', function (Peticion $p) use (&$cuentas) {
        $cobro = $p->json();
        $numero = ++$cuentas['cobros'];
        usleep((int) ($cobro->espera ?? 0) * 1000);
        if (!empty($cobro->falla)) {
            throw new RuntimeException('el cobro falla a propósito');
        }
        return ['cobro' => $numero, 'monto' => $cobro->monto ?? null, 'nota' => empty($cobro->irrepresentable) ? null : NAN]
            + (isset($cobro->relleno) ? ['relleno' => str_repeat('a', (int) $cobro->relleno)] : []);
    })
    ->usar(function (Peticion $p, callable $siguiente) {
        if ($p->camino === '/pagos/protegido') {
            token_csrf($p->abrirSesion());
        }
        return $siguiente($p);
    })
    ->post('/pagos/protegido', fn() => ['protegido' => true])
    ->get('/pagos/cuenta', function () use (&$cuentas) {
        return json($cuentas);
    })
    ->get('/metricas', $metricas->exponer(...))
    ->get('/registrar', function (string $nivel = 'INFO', string $valor = '') use ($registro) {
        $registro->escribir($nivel, 'conforme', 'valor={} y {}', [$valor]);
        return null;
    });
if ($entorno('CERO_CONF_CERTIFICADO') !== null) {
    $servidor->tls($entorno('CERO_CONF_CERTIFICADO'), (string) $entorno('CERO_CONF_CLAVE'));
}
if (isset($argv[2])) {
    $plazo = (int) $argv[2] / 1000;
    $servidor->plazos(espera: $plazo, inactividad: 2 * $plazo);
}
try {
    $servidor->escuchar(isset($argv[1]) ? (int) $argv[1] : null);
} catch (InvalidArgumentException $fallo) {
    fwrite(STDERR, "cero no arranca: {$fallo->getMessage()}\n");
    exit(2);
}
