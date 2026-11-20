<?php

namespace Cero;

use InvalidArgumentException;

final class Conexion
{
    private const TRAMO = 16384;

    public bool $cerrando = false;
    public bool $cortada = false;
    public bool $finLectura = false;
    public float $limiteLectura;
    public float $limiteEscritura = INF;
    public ?string $cliente = null;
    private int $inicio = 0;
    public ?Http2 $relevo = null;
    private array $cola = [];
    private int $enviado = 0;
    private int $pendientes = 0;
    private int $hito = 0;
    private int $cuenta = 0;
    private int $reserva = 0;
    private string $entrada = '';
    private string $fase = 'espera';
    private ?Peticion $peticion = null;
    private int|string $forma = 0;
    private ?Trozos $trozos = null;

    public function __construct(private readonly Servidor $servidor, float $ahora)
    {
        $this->limiteLectura = $ahora + $servidor->plazoCabecera;
    }

    public function pendiente(): bool
    {
        return $this->pendientes > 0;
    }

    public function porcion(int $maximo): string
    {
        return substr($this->cola[0], $this->enviado, $maximo);
    }

    public function leyendo(): bool
    {
        if ($this->finLectura) {
            return false;
        }
        if ($this->cerrando) {
            return $this->cortada;
        }
        return !($this->fase === 'espera' && $this->pendiente());
    }

    public function terminada(): bool
    {
        return $this->finLectura && !$this->pendiente();
    }

    public function recibir(string $datos, float $ahora): void
    {
        if (!$this->cerrando) {
            $this->entrada .= $datos;
            $this->avanzar($ahora);
        }
        $this->cuadrar();
    }

    public function fin(float $ahora): void
    {
        $this->finLectura = true;
        $this->avanzar($ahora);
        $this->cuadrar();
    }

    public function escrito(int $octetos, float $ahora): void
    {
        $this->pendientes -= $octetos;
        $this->hito -= $octetos;
        $this->enviado += $octetos;
        while ($this->cola && $this->enviado >= strlen($this->cola[0])) {
            $this->enviado -= strlen(array_shift($this->cola));
        }
        if ($this->hito <= 0) {
            $this->hito = self::TRAMO;
            $this->limiteEscritura = $ahora + $this->servidor->espera;
        }
        if (!$this->pendiente()) {
            $this->limiteEscritura = INF;
            if ($this->cerrando) {
                $this->limiteLectura = $ahora + 1;
            } elseif ($this->fase === 'espera') {
                $this->limiteLectura = $ahora + $this->servidor->inactividad;
                $this->avanzar($ahora);
            }
        }
        $this->cuadrar();
    }

    public function vencida(float $ahora): bool
    {
        if ($this->pendiente() && $ahora >= $this->limiteEscritura) {
            return true;
        }
        if (!$this->leyendo() || $ahora < $this->limiteLectura) {
            return false;
        }
        if ($this->cerrando || ($this->fase === 'espera' && $this->entrada === '')) {
            return true;
        }
        $this->rechazar(new Rechazo(408, 'la petición tardó demasiado'), $ahora);
        $this->cuadrar();
        return false;
    }

    public function ocupado(): int
    {
        return $this->pendientes + max(strlen($this->entrada), $this->reserva)
            + ($this->trozos === null ? 0 : strlen($this->trozos->cuerpo));
    }

    public function soltar(): void
    {
        $this->servidor->enVuelo -= $this->cuenta;
        $this->cuenta = 0;
    }

    private function cuadrar(): void
    {
        $ahora = $this->ocupado();
        $this->servidor->enVuelo += $ahora - $this->cuenta;
        $this->cuenta = $ahora;
    }

    private function cabe(): void
    {
        if ($this->servidor->enVuelo - $this->cuenta + $this->ocupado() > $this->servidor->presupuesto()) {
            throw new Rechazo(503, 'el servidor no tiene memoria para más cuerpos ahora');
        }
    }

    private function avanzar(float $ahora): void
    {
        try {
            while (!$this->cerrando) {
                if ($this->fase === 'espera') {
                    if ($this->pendiente() || $this->entrada === '') {
                        return;
                    }
                    if (str_starts_with(Http2::PREAMBULO, substr($this->entrada, 0, strlen(Http2::PREAMBULO)))) {
                        if (strlen($this->entrada) >= strlen(Http2::PREAMBULO)) {
                            $this->relevar(new Http2($this->servidor, $ahora, $this->entrada));
                        }
                        return;
                    }
                    $this->fase = 'cabecera';
                    $this->inicio = hrtime(true);
                    $this->limiteLectura = $ahora + $this->servidor->plazoCabecera;
                }
                if (($this->fase === 'cabecera' && !$this->cabecera($ahora)) || !$this->cuerpo()) {
                    if ($this->finLectura) {
                        throw new Rechazo(400, 'la conexión se cerró a mitad de la petición');
                    }
                    return;
                }
                $this->despachar($ahora);
            }
        } catch (Rechazo $rechazo) {
            $this->rechazar($rechazo, $ahora);
        }
    }

    private function cabecera(float $ahora): bool
    {
        $leida = Http::cabeza($this->entrada);
        if ($leida === null) {
            return false;
        }
        [$this->peticion, $usados] = $leida;
        $this->inicio = hrtime(true);
        $this->entrada = substr($this->entrada, $usados);
        $this->forma = Http::encuadre($this->peticion, $this->servidor->limiteCuerpo);
        $this->trozos = $this->forma === 'chunked' ? new Trozos($this->servidor->limiteCuerpo) : null;
        $this->reserva = is_int($this->forma) ? $this->forma : 0;
        $this->fase = 'cuerpo';
        $this->limiteLectura = $ahora + $this->servidor->plazoCuerpo;
        if ($this->forma !== 0) {
            $this->cabe();
        }
        $expect = $this->peticion->cabecera('expect');
        if ($expect !== null) {
            if (strtolower($expect) !== '100-continue') {
                throw new Rechazo(417, 'Expect no admitido');
            }
            if ($this->peticion->version === 'HTTP/1.1' && $this->forma !== 0 && $this->entrada === '') {
                $this->poner("HTTP/1.1 100 Continue\r\n\r\n", $ahora);
            }
        }
        return true;
    }

    private function cuerpo(): bool
    {
        if ($this->trozos !== null) {
            $desde = 0;
            $listo = $this->trozos->comer($this->entrada, $desde);
            $this->entrada = substr($this->entrada, $desde);
            $this->cabe();
            if (!$listo) {
                return false;
            }
            $this->peticion->cuerpo = $this->trozos->cuerpo;
            return true;
        }
        $largo = strlen($this->entrada);
        if ($largo < $this->forma) {
            return false;
        }
        if ($largo === $this->forma) {
            $this->peticion->cuerpo = $this->entrada;
            $this->entrada = '';
        } else {
            $this->peticion->cuerpo = substr($this->entrada, 0, $this->forma);
            $this->entrada = substr($this->entrada, $this->forma);
        }
        return true;
    }

    private function despachar(float $ahora): void
    {
        $peticion = $this->peticion;
        $this->peticion = $this->trozos = null;
        $this->reserva = 0;
        $this->fase = 'espera';
        $ajustes = $this->pendiente() ? null : Http2::ascenso($peticion);
        if ($ajustes !== null) {
            $this->relevar(new Http2($this->servidor, $ahora, $this->entrada, $peticion, $ajustes));
            return;
        }
        $seguir = $peticion->persistente();
        $modo = !$seguir ? 'close' : ($peticion->version === 'HTTP/1.0' ? 'keep-alive' : null);
        $respuesta = $this->servidor->responder($peticion);
        $sinCuerpo = $peticion->verbo === 'HEAD' || !$respuesta->llevaCuerpo();
        try {
            $cabeza = $respuesta->cabeza($modo);
        } catch (InvalidArgumentException $fallo) {
            $ruta = "{$peticion->verbo} {$peticion->camino}";
            $this->servidor->anotar("$ruta: respuesta imposible de enviar", $fallo);
            $respuesta = Respuesta::texto("error interno en $ruta", 500);
            $cabeza = $respuesta->cabeza('close');
            $sinCuerpo = false;
            $seguir = false;
        }
        $this->servidor->observar($peticion, $respuesta->estado, $sinCuerpo ? 0 : strlen($respuesta->cuerpo), $this->inicio, $this->cliente);
        $this->poner($cabeza, $ahora);
        if (!$sinCuerpo) {
            $this->poner($respuesta->cuerpo, $ahora);
        }
        if (!$seguir) {
            $this->cerrando = true;
            $this->entrada = '';
        }
    }

    private function relevar(Http2 $relevo): void
    {
        $this->relevo = $relevo;
        $this->cerrando = true;
        $this->entrada = '';
        $this->soltar();
    }

    private function rechazar(Rechazo $rechazo, float $ahora): void
    {
        $this->servidor->observar($this->peticion, $rechazo->estado, strlen($rechazo->motivo), $this->inicio, $this->cliente);
        $this->poner(Respuesta::texto($rechazo->motivo, $rechazo->estado)->serializar(false, 'close'), $ahora);
        $this->cerrando = true;
        $this->entrada = '';
        $this->reserva = 0;
        $this->peticion = $this->trozos = null;
    }

    private function poner(string $datos, float $ahora): void
    {
        if ($datos === '') {
            return;
        }
        if (!$this->pendiente()) {
            $this->limiteEscritura = $ahora + $this->servidor->espera;
            $this->hito = self::TRAMO;
        }
        $this->cola[] = $datos;
        $this->pendientes += strlen($datos);
    }
}
