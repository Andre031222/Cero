<?php

namespace Cero;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class Servidor
{
    private const PORCION = 262144;

    public float $espera = 30;
    public float $plazoCabecera = 10;
    public float $plazoCuerpo = 60;
    public float $inactividad = 10;
    public int $limiteCuerpo = Http::CUERPO;
    public int $maximoConexiones = 256;
    public int $respuestasEnVuelo = 32 << 20;
    public ?int $memoria = null;
    public int $enVuelo = 0;
    private int $recogido = 0;
    public ?int $puerto = null;
    private string $direccion = '127.0.0.1';
    private bool $parado = false;
    private float $pausa = 0;
    private ?Registro $registro = null;
    private ?Metricas $metricas = null;
    private ?Acceso $acceso = null;
    private array $capas = [];
    private array $manejadores = [];
    private ?\Closure $porDefecto = null;
    private ?\Closure $cadena = null;
    private ?Almacen $sesiones = null;
    public readonly Guardia $guardia;

    public function __construct(private readonly Router $router = new Router())
    {
        $this->guardia = new Guardia();
    }

    public static function vacio(): self
    {
        return new self();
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

    public function ruta(string $verbo, string $patron, callable $accion): self
    {
        $this->router->agregar($verbo, $patron, $accion);
        return $this;
    }

    public function plazos(?float $espera = null, ?float $inactividad = null, ?float $cabecera = null, ?float $cuerpo = null): self
    {
        $this->espera = $espera ?? $this->espera;
        $this->inactividad = $inactividad ?? $this->inactividad;
        $this->plazoCabecera = $cabecera ?? $this->plazoCabecera;
        $this->plazoCuerpo = $cuerpo ?? $this->plazoCuerpo;
        return $this;
    }

    public function topes(?int $cuerpo = null, ?int $conexiones = null, ?int $memoria = null): self
    {
        $this->limiteCuerpo = $cuerpo ?? $this->limiteCuerpo;
        $this->maximoConexiones = $conexiones ?? $this->maximoConexiones;
        $this->memoria = $memoria ?? $this->memoria;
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

    public function manejar(string $clase, callable $manejador): self
    {
        $this->manejadores[] = [$clase, $manejador(...)];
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

    public function direccion(string $direccion): self
    {
        $this->direccion = $direccion;
        return $this;
    }

    public function responder(Peticion $peticion): Respuesta
    {
        [$corte, $extra] = $this->guardia->antes($peticion);
        return $this->guardia->blindar($corte ?? $this->contestar($peticion), $extra, $peticion->segura);
    }

    private function contestar(Peticion $peticion): Respuesta
    {
        if ($peticion->destino === '*') {
            return new Respuesta(200, [['Allow', implode(', ', Http::METODOS)]]);
        }
        $this->cadena ??= $this->armar();
        if ($this->sesiones === null) {
            $this->sesiones(new Memoria());
        }
        $peticion->almacen = $this->sesiones;
        try {
            $respuesta = Respuesta::de(($this->cadena)($peticion));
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
            return Respuesta::texto($rechazo->motivo, $rechazo->estado);
        } catch (Throwable $fallo) {
            $this->anotar("{$peticion->verbo} {$peticion->camino}: no se pudo guardar la sesión", $fallo);
            return Respuesta::texto('error interno al guardar la sesión', 500);
        }
        $galleta = $sesion->galleta($peticion->segura);
        return $galleta === null ? $respuesta : $respuesta->con('Set-Cookie', $galleta);
    }

    private function armar(): \Closure
    {
        $siguiente = $this->despachar(...);
        foreach (array_reverse($this->capas) as $capa) {
            $interior = $siguiente;
            $siguiente = fn(Peticion $p) => Respuesta::de($capa($p, $interior));
        }
        return $siguiente;
    }

    private function despachar(Peticion $peticion): Respuesta
    {
        $resultado = $this->router->resolver($peticion->verbo, $peticion->camino);
        if ($resultado instanceof NoPermitido) {
            return Respuesta::texto('método no permitido', 405, [['Allow', implode(', ', $resultado->verbos)]]);
        }
        if ($resultado === null && $this->porDefecto === null) {
            return Respuesta::texto('no encontrado', 404);
        }
        $accion = $resultado?->accion ?? $this->porDefecto;
        $peticion->variables = $resultado?->variables ?? [];
        $peticion->patron = $resultado?->patron;
        if ($this->guardia->csrf?->admite($peticion) === false) {
            return Respuesta::texto('token CSRF ausente o inválido', 403);
        }
        try {
            return Respuesta::de($accion($peticion));
        } catch (Throwable $fallo) {
            return $this->recuperar($fallo, $peticion);
        }
    }

    private function recuperar(Throwable $fallo, Peticion $peticion): Respuesta
    {
        if ($fallo instanceof Rechazo) {
            return Respuesta::texto($fallo->motivo, $fallo->estado);
        }
        $ruta = "{$peticion->verbo} {$peticion->camino}";
        foreach ($this->manejadores as [$clase, $manejador]) {
            if ($fallo instanceof $clase) {
                try {
                    return Respuesta::de($manejador($fallo, $peticion));
                } catch (Throwable $otro) {
                    $peticion->soltarSesion();
                    $this->anotar("$ruta: el manejador de " . $fallo::class . ' falló', $otro);
                    return Respuesta::texto("error interno en $ruta", 500);
                }
            }
        }
        $peticion->soltarSesion();
        $this->anotar("$ruta falló", $fallo);
        return Respuesta::texto("error interno en $ruta", 500);
    }

    public function anotar(string $mensaje, Throwable $fallo): void
    {
        ($this->registro ??= new Registro())->escribir('ERROR', 'cero', $mensaje, [], $fallo);
    }

    public function validar(): void
    {
        $ajustes = [
            'espera' => $this->espera, 'inactividad' => $this->inactividad, 'plazoCabecera' => $this->plazoCabecera,
            'plazoCuerpo' => $this->plazoCuerpo, 'limiteCuerpo' => $this->limiteCuerpo,
            'maximoConexiones' => $this->maximoConexiones, 'presupuesto' => $this->presupuesto(),
            'respuestasEnVuelo' => $this->respuestasEnVuelo,
        ];
        foreach ($ajustes as $nombre => $valor) {
            if (!($valor > 0) || !is_finite($valor)) {
                throw new InvalidArgumentException("$nombre tiene que ser mayor que 0, y es $valor");
            }
        }
        if ($this->enVuelo > $this->presupuesto()) {
            throw new InvalidArgumentException("lo reservado al configurar ({$this->enVuelo} octetos) no cabe en el presupuesto de memoria ({$this->presupuesto()})");
        }
        if ($this->maximoConexiones > 1000) {
            throw new InvalidArgumentException("maximoConexiones no puede pasar de 1000: stream_select usa select(), que no ve más allá de 1024 descriptores");
        }
    }

    public function parar(): void
    {
        $this->parado = true;
    }

    public function escuchar(int $puerto): void
    {
        $this->validar();
        $contexto = stream_context_create(['socket' => ['backlog' => 511]]);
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
        $this->puerto = (int) substr(strrchr(stream_socket_get_name($oyente, false), ':'), 1);
        $abiertas = [];
        while (!$this->parado) {
            $this->vuelta($oyente, $abiertas);
        }
        foreach ($abiertas as [$socket]) {
            fclose($socket);
        }
        fclose($oyente);
    }

    private function vuelta($oyente, array &$abiertas): void
    {
        $ahora = reloj();
        $leer = $ahora >= $this->pausa ? [0 => $oyente] : [];
        $escribir = [];
        $proximo = $leer ? $ahora + 1 : min($ahora + 1, $this->pausa);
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
        $espera = max(0, $proximo - $ahora);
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
        fclose($socket);
        unset($abiertas[$id]);
    }

    private function atender($socket, Enlace &$conexion, bool $escribible, bool $legible, float $ahora): bool
    {
        if ($escribible) {
            $n = @fwrite($socket, $conexion->porcion(self::PORCION));
            if ($n === false) {
                return false;
            }
            $conexion->escrito($n, $ahora);
        }
        if ($legible && $conexion->leyendo()) {
            $datos = @fread($socket, 65536);
            $datos === false || $datos === '' ? $conexion->fin($ahora) : $conexion->recibir($datos, $ahora);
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
            if (count($abiertas) >= $this->maximoConexiones || !visible($socket)) {
                stream_set_blocking($socket, false);
                @fwrite($socket, $this->guardia->blindar(Respuesta::texto('demasiadas conexiones', 503))->serializar(false, 'close'));
                fclose($socket);
                continue;
            }
            stream_set_blocking($socket, false);
            stream_set_write_buffer($socket, 0);
            stream_set_read_buffer($socket, 0);
            $conexion = new Conexion($this, $ahora);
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
