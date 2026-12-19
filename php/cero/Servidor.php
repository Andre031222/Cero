<?php

namespace Cero;

use Closure;
use Fiber;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use RuntimeException;
use Throwable;

const PORCION = 262144;
const LECTURA = 65536;
const SELECT = 1000;

final class Servidor
{
    public private(set) float $espera = 30;
    public private(set) float $plazoCabecera = 10;
    public private(set) float $plazoCuerpo = 60;
    public private(set) float $inactividad = 10;
    public private(set) float $apagado = 10;
    public private(set) int $limiteCuerpo = CUERPO;
    public private(set) int $maximoConexiones = 256;
    public private(set) int $respuestasEnVuelo = 32 << 20;
    public private(set) ?int $memoria = null;
    public int $enVuelo = 0;
    private int $recogido = 0;
    private string $direccion = '127.0.0.1';
    private float $pausa = 0;
    private ?float $parada = null;
    private ?Registro $registro = null;
    private ?Metricas $metricas = null;
    private ?Acceso $acceso = null;
    private array $capas = [];
    private array $tareas = [];
    private array $avisos = [];
    private array $fibras = [];
    private array $firmados = [];
    private ?Idempotencia $idempotencia = null;
    private int $hondo = 0;
    private array $manejadores = [];
    private ?Closure $porDefecto = null;
    private ?Closure $cadena = null;
    private ?Almacen $sesiones = null;
    private ?Tls $tls = null;
    private readonly Guardia $guardia;
    private readonly Gzip $gzip;

    public function __construct(private readonly Router $router = new Router())
    {
        $this->guardia = new Guardia();
        $this->gzip = new Gzip($this);
    }

    public function get(string $patron, callable $accion): self
    {
        return $this->ruta('GET', $patron, $accion);
    }

    public function post(string $patron, callable $accion): self
    {
        return $this->ruta('POST', $patron, $accion);
    }

    public function put(string $patron, callable $accion): self
    {
        return $this->ruta('PUT', $patron, $accion);
    }

    public function delete(string $patron, callable $accion): self
    {
        return $this->ruta('DELETE', $patron, $accion);
    }

    public function patch(string $patron, callable $accion): self
    {
        return $this->ruta('PATCH', $patron, $accion);
    }

    private function ruta(string $verbo, string $patron, callable $accion): self
    {
        $this->router->agregar($verbo, $patron, $accion);
        return $this;
    }

    public function aviso(string $camino, string $secreto, callable $accion, string $cabecera = 'Firma', int $tolerancia = TOLERANCIA, int $tope = TOPE_AVISO): self
    {
        $aviso = new Aviso($secreto, vincular($accion, (new Patron($camino))->nombres()), $cabecera, $tolerancia, $tope);
        $this->post($camino, $aviso->recibir(...));
        $this->firmados[$camino] = $aviso->tope;
        return $this;
    }

    public function idempotente(Claves $claves = new MemoriaDeClaves()): self
    {
        $this->idempotencia = new Idempotencia($claves, $this);
        return $this;
    }

    public function limite(string $camino): int
    {
        return min($this->firmados[$camino] ?? $this->limiteCuerpo, $this->limiteCuerpo);
    }

    public function llevar(Fiber $fibra, mixed $despertar, Closure $luego, bool $tarde = false): void
    {
        if ($fibra->isTerminated()) {
            $luego($fibra->getReturn(), $tarde);
        } else {
            $this->fibras[] = [$fibra, (float) $despertar, $luego];
        }
    }

    private function despertar(float $ahora): void
    {
        foreach ($this->fibras as $i => [$fibra, $cuando, $luego]) {
            if ($ahora >= $cuando) {
                unset($this->fibras[$i]);
                try {
                    $this->llevar($fibra, $fibra->resume(), $luego, true);
                } catch (Throwable $fallo) {
                    $this->anotar('falló una petición al reanudarse', $fallo);
                }
            }
        }
    }

    public function estaticos(string $prefijo, string $carpeta, bool|string ...$opciones): self
    {
        $estaticos = new Estaticos($carpeta, $this->gzip, ...$opciones);
        $servir = fn(Peticion $p) => $estaticos->servir($p);
        $base = rtrim($prefijo, '/');
        return $this->get($base === '' ? '/' : $base, $servir)->get("$base/*", $servir);
    }

    public function comprimir(?int $desde = null, ?int $hasta = null, ?int $cache = null): self
    {
        $this->gzip->desde = $desde ?? $this->gzip->desde;
        $this->gzip->hasta = $hasta ?? $this->gzip->hasta;
        $this->gzip->cache = $cache ?? $this->gzip->cache;
        return $this;
    }

    public function websocket(string $patron, callable $alAbrir, mixed ...$ajustes): self
    {
        return $this->get($patron, ruta_websocket($this, $alAbrir, ...$ajustes));
    }

    public function eventos(string $patron, callable $alAbrir, mixed ...$ajustes): self
    {
        return $this->get($patron, ruta_eventos($this, $alAbrir, ...$ajustes));
    }

    public function cada(float $segundos, callable $tarea): Tarea
    {
        positivos(['segundos' => $segundos], ' de la tarea');
        return $this->tareas[] = new Tarea($segundos, $tarea(...), reloj() + $segundos);
    }

    public function aparte(Closure $trabajo): mixed
    {
        $this->hondo++;
        try {
            return $trabajo();
        } finally {
            if (--$this->hondo === 0) {
                while ($this->avisos) {
                    $this->aparte(array_shift($this->avisos));
                }
            }
        }
    }

    public function avisar(Closure $aviso): void
    {
        if ($this->hondo > 0) {
            $this->avisos[] = $aviso;
        } else {
            $this->aparte($aviso);
        }
    }

    public function plazos(?float $espera = null, ?float $inactividad = null, ?float $cabecera = null, ?float $cuerpo = null, ?float $apagado = null): self
    {
        $this->espera = $espera ?? $this->espera;
        $this->inactividad = $inactividad ?? $this->inactividad;
        $this->plazoCabecera = $cabecera ?? $this->plazoCabecera;
        $this->plazoCuerpo = $cuerpo ?? $this->plazoCuerpo;
        $this->apagado = $apagado ?? $this->apagado;
        return $this;
    }

    public function parando(): bool
    {
        return $this->parada !== null;
    }

    public function topes(?int $cuerpo = null, ?int $conexiones = null, ?int $memoria = null, ?int $respuestas = null): self
    {
        $this->limiteCuerpo = $cuerpo ?? $this->limiteCuerpo;
        $this->maximoConexiones = $conexiones ?? $this->maximoConexiones;
        $this->memoria = $memoria ?? $this->memoria;
        $this->respuestasEnVuelo = $respuestas ?? $this->respuestasEnVuelo;
        return $this;
    }

    public function reservar(int $octetos): bool
    {
        if ($octetos > 0 && $this->enVuelo + $octetos > $this->presupuesto()) {
            return false;
        }
        $this->enVuelo += $octetos;
        return true;
    }

    public function presupuesto(): int
    {
        if ($this->memoria !== null) {
            return $this->memoria;
        }
        $limite = octetos((string) ini_get('memory_limit'));
        return $limite > 0 ? intdiv($limite, 2) : 512 * 1024 * 1024;
    }

    public function holgura(): bool
    {
        $techo = intdiv(octetos((string) ini_get('memory_limit')) * 3, 4);
        if ($techo <= 0 || memory_get_usage(true) <= $techo) {
            return true;
        }
        if (hrtime(true) < $this->recogido + 100_000_000) {
            return false;
        }
        gc_mem_caches();
        $this->recogido = hrtime(true);
        return memory_get_usage(true) <= $techo;
    }

    public function usar(callable $capa): self
    {
        $this->capas[] = $capa(...);
        $this->cadena = null;
        return $this;
    }

    public function porDefecto(callable $accion): self
    {
        $this->porDefecto = vincular($accion, []);
        return $this;
    }

    public function manejar(callable $manejador): self
    {
        $tipo = ((new ReflectionFunction($manejador(...)))->getParameters()[0] ?? null)?->getType();
        if (!$tipo instanceof ReflectionNamedType || !is_a($tipo->getName(), Throwable::class, true)) {
            throw new InvalidArgumentException('el manejador dice qué excepción atiende con el tipo de su primer parámetro, como fn(NoEncontrado $e)');
        }
        $this->manejadores[] = [$tipo->getName(), $manejador(...)];
        return $this;
    }

    public function sesiones(Almacen $almacen): self
    {
        if ($almacen instanceof Memoria) {
            $almacen->atar($this);
        }
        $this->sesiones = $almacen;
        return $this;
    }

    public function cabeceras(?Cabeceras $cabeceras): self
    {
        $this->guardia->cabeceras = $cabeceras;
        return $this;
    }

    public function cors(?Cors $cors): self
    {
        $this->guardia->cors = $cors;
        return $this;
    }

    public function csrf(?Csrf $csrf): self
    {
        $this->guardia->csrf = $csrf;
        return $this;
    }

    public function limitador(?Limitador $limitador): self
    {
        $limitador?->atar($this);
        $this->guardia->limitador?->soltar();
        $this->guardia->limitador = $limitador;
        return $this;
    }

    public function registro(callable|Registro $registro): self
    {
        $this->registro = $registro instanceof Registro ? $registro : new Registro($registro(...));
        return $this;
    }

    public function metricas(Metricas $metricas): self
    {
        $this->metricas = $metricas;
        return $this;
    }

    public function acceso(Acceso $acceso): self
    {
        $this->acceso = $acceso;
        return $this;
    }

    public function observar(?Peticion $peticion, int $estado, int $octetos, int $inicio, ?string $cliente): void
    {
        $this->metricas?->anotar($peticion?->patron, $peticion?->camino ?? '', $estado, (hrtime(true) - $inicio) / 1e6);
        $this->acceso?->anotar($peticion, $estado, $octetos, $cliente);
    }

    public function tls(string $certificado, string $clave): self
    {
        $this->tls = new Tls($certificado, $clave);
        return $this;
    }

    public function direccion(string $direccion): self
    {
        $this->direccion = $direccion;
        return $this;
    }

    public function responder(Peticion $peticion): Respuesta
    {
        [$corte, $extra] = $this->guardia->antes($peticion);
        return $this->gzip->comprimir($peticion, $this->guardia->blindar($corte ?? $this->contestar($peticion), $extra, $peticion->segura));
    }

    private function contestar(Peticion $peticion): Respuesta
    {
        if ($peticion->destino === '*') {
            return new Respuesta(200, [['Allow', implode(', ', METODOS)]]);
        }
        $this->cadena ??= $this->armar();
        if ($this->sesiones === null) {
            $this->sesiones(new Memoria());
        }
        $peticion->almacen = $this->sesiones;
        try {
            $respuesta = respuesta(($this->cadena)($peticion));
        } catch (Throwable $fallo) {
            $respuesta = $this->recuperar($fallo, $peticion);
        }
        return $this->conSesion($peticion, $respuesta);
    }

    private function conSesion(Peticion $peticion, Respuesta $respuesta): Respuesta
    {
        $sesion = $peticion->soltarSesion();
        if ($sesion === null) {
            return $respuesta;
        }
        try {
            $sesion->guardar();
        } catch (Rechazo $rechazo) {
            return texto($rechazo->motivo, $rechazo->estado);
        } catch (Throwable $fallo) {
            $this->anotar("{$peticion->verbo} {$peticion->camino}: no se pudo guardar la sesión", $fallo);
            return texto('error interno al guardar la sesión', 500);
        }
        $galleta = $sesion->galleta($peticion->segura);
        return $galleta === null ? $respuesta : $respuesta->con('Set-Cookie', $galleta);
    }

    private function armar(): Closure
    {
        $siguiente = $this->despachar(...);
        foreach (array_reverse($this->capas) as $capa) {
            $interior = $siguiente;
            $siguiente = fn(Peticion $p) => respuesta($capa($p, $interior));
        }
        return $siguiente;
    }

    private function despachar(Peticion $peticion): Respuesta
    {
        $resultado = $this->router->resolver($peticion->verbo, $peticion->camino);
        if ($resultado instanceof NoPermitido) {
            return texto('método no permitido', 405, [['Allow', implode(', ', $resultado->verbos)]]);
        }
        if ($resultado === null && $this->porDefecto === null) {
            return texto('no encontrado', 404);
        }
        $accion = $resultado?->accion ?? $this->porDefecto;
        $peticion->variables = $resultado?->variables ?? [];
        $peticion->patron = $resultado?->patron;
        if (!isset($this->firmados[$peticion->patron ?? '']) && $this->guardia->csrf?->admite($peticion) === false) {
            return texto('token CSRF ausente o inválido', 403);
        }
        try {
            $correr = fn() => respuesta($accion($peticion));
            return $this->idempotencia === null ? $correr() : $this->idempotencia->correr($peticion, $correr);
        } catch (Throwable $fallo) {
            return $this->recuperar($fallo, $peticion);
        }
    }

    private function recuperar(Throwable $fallo, Peticion $peticion): Respuesta
    {
        if ($fallo instanceof Rechazo) {
            return texto($fallo->motivo, $fallo->estado);
        }
        foreach ($this->manejadores as [$clase, $manejador]) {
            if ($fallo instanceof $clase) {
                try {
                    return respuesta($manejador($fallo, $peticion));
                } catch (Throwable $otro) {
                    return $this->interno($peticion, ': el manejador de ' . $fallo::class . ' falló', $otro);
                }
            }
        }
        return $this->interno($peticion, ' falló', $fallo);
    }

    private function interno(Peticion $peticion, string $que, Throwable $fallo): Respuesta
    {
        $ruta = "{$peticion->verbo} {$peticion->camino}";
        $peticion->soltarSesion();
        $this->anotar("$ruta$que", $fallo);
        return texto("error interno en $ruta", 500);
    }

    public function rehusada(int $estado, string $motivo = ''): Respuesta
    {
        return $this->guardia->blindar($motivo === '' ? new Respuesta($estado) : texto($motivo, $estado));
    }

    public function advertir(string $mensaje): void
    {
        ($this->registro ??= new Registro())->escribir('AVISO', 'cero', $mensaje);
    }

    public function anotar(string $mensaje, Throwable $fallo): void
    {
        ($this->registro ??= new Registro())->escribir('ERROR', 'cero', $mensaje, [], $fallo);
    }

    public function validar(): void
    {
        positivos([
            'espera' => $this->espera, 'inactividad' => $this->inactividad, 'plazoCabecera' => $this->plazoCabecera,
            'plazoCuerpo' => $this->plazoCuerpo, 'apagado' => $this->apagado, 'limiteCuerpo' => $this->limiteCuerpo,
            'maximoConexiones' => $this->maximoConexiones, 'presupuesto' => $this->presupuesto(),
            'respuestasEnVuelo' => $this->respuestasEnVuelo,
        ]);
        if ($this->enVuelo > $this->presupuesto()) {
            throw new InvalidArgumentException("lo reservado al configurar ({$this->enVuelo} octetos) no cabe en el presupuesto de memoria ({$this->presupuesto()})");
        }
        if ($this->maximoConexiones > SELECT) {
            throw new InvalidArgumentException('maximoConexiones no puede pasar de ' . SELECT . ': stream_select usa select(), que no ve más allá de 1024 descriptores');
        }
        $this->tls?->comprobar();
    }

    public function escuchar(?int $puerto = null): void
    {
        $puerto ??= puerto_del_entorno();
        $this->validar();
        if ($this->tls?->expuesta()) {
            ($this->registro ??= new Registro())->escribir('AVISO', 'cero', 'la clave TLS la pueden leer otros usuarios del sistema: conviene dejarla en 600');
        }
        $senales = function_exists('pcntl_async_signals') && function_exists('pcntl_signal');
        if (!$senales && PHP_OS_FAMILY !== 'Windows') {
            ($this->registro ??= new Registro())->escribir('AVISO', 'cero', 'sin la extensión pcntl, SIGTERM corta las peticiones a medias');
        }
        $contexto = stream_context_create(['socket' => ['backlog' => 511], 'ssl' => $this->tls?->opciones() ?? []]);
        $oyente = @stream_socket_server("tcp://{$this->direccion}:$puerto", $codigo, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $contexto);
        if ($oyente === false) {
            $motivo = in_array($codigo, [48, 98, 10048], true) || stripos($error, 'in use') !== false ? 'el puerto está ocupado' : $error;
            throw new RuntimeException("no se puede escuchar en {$this->direccion}:$puerto: $motivo");
        }
        if (!visible($oyente)) {
            fclose($oyente);
            throw new RuntimeException("no se puede escuchar en {$this->direccion}:$puerto: el descriptor del oyente pasa de 1024 y stream_select no lo ve");
        }
        stream_set_blocking($oyente, false);
        if ($senales) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, function () {
                $this->parada ??= reloj() + $this->apagado;
            });
        }
        $abiertas = [];
        while ($this->parada === null) {
            $this->vuelta($oyente, $abiertas);
        }
        $this->parar($oyente, $abiertas);
        pcntl_signal(SIGTERM, SIG_DFL);
    }

    private function parar($oyente, array $abiertas): void
    {
        $this->aceptar($oyente, $abiertas, reloj());
        fclose($oyente);
        $this->pausa = INF;
        while ($abiertas && reloj() < $this->parada) {
            $this->aparte(function () use (&$abiertas) {
                foreach ($abiertas as $id => [$socket, $conexion]) {
                    if (!con_datos($socket) && $conexion->apagar(reloj())) {
                        $this->cerrar($abiertas, $id);
                    }
                }
            });
            if ($abiertas) {
                $this->vuelta($oyente, $abiertas);
            }
        }
        $this->aparte(function () use (&$abiertas) {
            foreach (array_keys($abiertas) as $id) {
                $this->cerrar($abiertas, $id);
            }
        });
        $this->acceso?->vaciar();
    }

    private function vuelta($oyente, array &$abiertas): void
    {
        $this->aparte(function () use ($oyente, &$abiertas) {
            $this->turno($oyente, $abiertas);
        });
    }

    private function latir(float $ahora): void
    {
        $this->tareas = array_values(array_filter($this->tareas, fn(Tarea $t) => !$t->cancelada));
        foreach ($this->tareas as $tarea) {
            if (!$tarea->cancelada && $ahora >= $tarea->cuando) {
                $tarea->cuando += $tarea->cada * (floor(($ahora - $tarea->cuando) / $tarea->cada) + 1);
                try {
                    ($tarea->accion)();
                } catch (Throwable $fallo) {
                    $this->anotar('falló una tarea periódica', $fallo);
                }
            }
        }
    }

    private function turno($oyente, array &$abiertas): void
    {
        $this->latir(reloj());
        $this->despertar(reloj());
        [$leer, $escribir, $espera] = $this->vigilar($oyente, $abiertas, reloj());
        if (!$leer && !$escribir) {
            usleep((int) ($espera * 1e6));
            return;
        }
        $excepto = null;
        if (@stream_select($leer, $escribir, $excepto, (int) $espera, (int) (fmod($espera, 1) * 1e6)) === false) {
            $this->depurar($abiertas, reloj());
            return;
        }
        $ahora = reloj();
        if (isset($leer[0])) {
            $this->aceptar($oyente, $abiertas, $ahora);
        }
        foreach ($abiertas as $id => [$socket, $conexion]) {
            try {
                $sigue = $this->atender($socket, $conexion, isset($escribir[$id]), isset($leer[$id]), $ahora);
            } catch (Throwable $fallo) {
                $this->anotar('fallo al atender una conexión', $fallo);
                $sigue = false;
            }
            $abiertas[$id][1] = $conexion;
            if (!$sigue) {
                $this->cerrar($abiertas, $id);
            }
        }
        $this->acceso?->vaciar();
    }

    private function vigilar($oyente, array $abiertas, float $ahora): array
    {
        $leer = $ahora >= $this->pausa ? [0 => $oyente] : [];
        $escribir = [];
        $proximo = min([$leer ? $ahora + 1 : min($ahora + 1, $this->pausa), $this->parada ?? INF, ...array_map(fn(Tarea $t) => $t->cuando, $this->tareas), ...array_column($this->fibras, 1)]);
        foreach ($abiertas as $id => [$socket, $conexion]) {
            if ($conexion->leyendo()) {
                $leer[$id] = $socket;
                $proximo = min($proximo, $conexion->limiteLectura);
            }
            if ($conexion->pendiente()) {
                $escribir[$id] = $socket;
                $proximo = min($proximo, $conexion->limiteEscritura);
            }
        }
        return [$leer, $escribir, max(0, $proximo - $ahora)];
    }

    private function depurar(array &$abiertas, float $ahora): void
    {
        foreach ($abiertas as $id => [$socket, $conexion]) {
            if (!visible($socket) || $conexion->vencida($ahora)) {
                $this->cerrar($abiertas, $id);
            }
        }
    }

    private function cerrar(array &$abiertas, int $id): void
    {
        [$socket, $conexion] = $abiertas[$id];
        $conexion->soltar();
        $conexion->cerrada = true;
        fclose($socket);
        unset($abiertas[$id]);
    }

    private function atender($socket, Enlace &$conexion, bool $escribible, bool $legible, float $ahora): bool
    {
        if ($conexion instanceof Saludo) {
            $conexion = $legible ? $conexion->avanzar($socket, $ahora) : $conexion;
            $legible = $legible && !$conexion instanceof Saludo;
        }
        if ($escribible) {
            $n = @fwrite($socket, $conexion->porcion(PORCION));
            if ($n === false) {
                return false;
            }
            $conexion->escrito($n, $ahora);
        }
        if ($legible && $conexion->leyendo()) {
            $datos = @fread($socket, LECTURA);
            $datos === false || ($datos === '' && feof($socket)) ? $conexion->fin($ahora) : $conexion->recibir($datos, $ahora);
        }
        if ($conexion instanceof Conexion && $conexion->relevo !== null) {
            $conexion = $conexion->relevo;
        }
        if ($conexion->terminada() || $conexion->vencida($ahora)) {
            return false;
        }
        if ($conexion->cerrando && !$conexion->cortada && !$conexion->pendiente()) {
            @stream_socket_shutdown($socket, STREAM_SHUT_WR);
            $conexion->cortada = true;
        }
        return true;
    }

    private function aceptar($oyente, array &$abiertas, float $ahora): void
    {
        $aceptadas = 0;
        while (($socket = @stream_socket_accept($oyente, 0)) !== false) {
            $aceptadas++;
            stream_set_blocking($socket, false);
            if (count($abiertas) >= $this->maximoConexiones || !visible($socket)) {
                if ($this->tls === null) {
                    @fwrite($socket, $this->rehusada(503, 'demasiadas conexiones')->serializar('close'));
                }
                fclose($socket);
                continue;
            }
            stream_set_write_buffer($socket, 0);
            stream_set_read_buffer($socket, 0);
            $conexion = $this->tls === null ? new Conexion($this, $ahora) : new Saludo($this, $ahora);
            if ($this->acceso?->cliente || $this->guardia->limitador !== null) {
                $conexion->cliente = preg_replace('/^\[?(.*?)\]?:\d+$/', '$1', (string) @stream_socket_get_name($socket, true));
            }
            $abiertas[(int) $socket] = [$socket, $conexion];
        }
        if ($aceptadas === 0) {
            $this->pausa = $ahora + 0.1;
        }
    }
}

function servidor(): Servidor
{
    return new Servidor();
}

function puerto_del_entorno(): int
{
    $valor = getenv('PUERTO');
    if ($valor === false) {
        return 8080;
    }
    if (!preg_match('/^[0-9]+$/D', $valor) || (int) $valor < 1 || (int) $valor > 65535) {
        throw new InvalidArgumentException("PUERTO tiene que ser un número de 1 a 65535, solo con dígitos, y es '$valor'");
    }
    return (int) $valor;
}

function reloj(): float
{
    return hrtime(true) / 1e9;
}

function visible($socket): bool
{
    $leer = [$socket];
    $escribir = $excepto = null;
    return @stream_select($leer, $escribir, $excepto, 0) !== false;
}

function con_datos($socket): bool
{
    $leer = [$socket];
    $escribir = $excepto = null;
    return @stream_select($leer, $escribir, $excepto, 0) !== 0;
}

function positivos(array $valores, string $de = ''): void
{
    foreach ($valores as $nombre => $valor) {
        if (!($valor > 0) || !is_finite($valor)) {
            throw new InvalidArgumentException("$nombre$de tiene que ser mayor que 0, y es " . var_export($valor, true));
        }
    }
}

function octetos(string $valor): int
{
    $valor = trim($valor);
    $numero = (int) $valor;
    return match (strtolower(substr($valor, -1))) {
        'g' => $numero * 1024 ** 3,
        'm' => $numero * 1024 ** 2,
        'k' => $numero * 1024,
        default => $numero,
    };
}
