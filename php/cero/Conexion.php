<?php

namespace Cero;

use InvalidArgumentException;

final class Conexion
{
    public string $salida = '';
    public int $enviado = 0;
    public bool $cerrando = false;
    public bool $cortada = false;
    public bool $finLectura = false;
    public float $limiteLectura;
    public float $limiteEscritura = INF;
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
        return $this->enviado < strlen($this->salida);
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
        if ($this->cerrando) {
            return;
        }
        $this->entrada .= $datos;
        $this->avanzar($ahora);
    }

    public function fin(float $ahora): void
    {
        $this->finLectura = true;
        $this->avanzar($ahora);
    }

    public function escrito(int $octetos, float $ahora): void
    {
        $this->enviado += $octetos;
        $this->limiteEscritura = $ahora + $this->servidor->espera;
        if ($this->pendiente()) {
            return;
        }
        $this->salida = '';
        $this->enviado = 0;
        $this->limiteEscritura = INF;
        if ($this->cerrando) {
            $this->limiteLectura = $ahora + 1;
        } elseif ($this->fase === 'espera') {
            $this->limiteLectura = $ahora + $this->servidor->inactividad;
            $this->avanzar($ahora);
        }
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
        return false;
    }

    private function avanzar(float $ahora): void
    {
        try {
            while (!$this->cerrando) {
                if ($this->fase === 'espera') {
                    if ($this->pendiente() || $this->entrada === '') {
                        return;
                    }
                    $this->fase = 'cabecera';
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
        $this->entrada = substr($this->entrada, $usados);
        $this->forma = Http::encuadre($this->peticion, $this->servidor->limiteCuerpo);
        $this->trozos = $this->forma === 'chunked' ? new Trozos($this->servidor->limiteCuerpo) : null;
        $this->fase = 'cuerpo';
        $this->limiteLectura = $ahora + $this->servidor->plazoCuerpo;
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
            if (!$listo) {
                return false;
            }
            $this->peticion->cuerpo = $this->trozos->cuerpo;
            return true;
        }
        if (strlen($this->entrada) < $this->forma) {
            return false;
        }
        $this->peticion->cuerpo = substr($this->entrada, 0, $this->forma);
        $this->entrada = substr($this->entrada, $this->forma);
        return true;
    }

    private function despachar(float $ahora): void
    {
        $peticion = $this->peticion;
        $this->peticion = $this->trozos = null;
        $this->fase = 'espera';
        $seguir = $peticion->persistente();
        $modo = !$seguir ? 'close' : ($peticion->version === 'HTTP/1.0' ? 'keep-alive' : null);
        $respuesta = $this->servidor->responder($peticion);
        try {
            $datos = $respuesta->serializar($peticion->verbo === 'HEAD', $modo);
        } catch (InvalidArgumentException $fallo) {
            $this->servidor->anotar("{$peticion->verbo} {$peticion->camino}: respuesta imposible de enviar", $fallo);
            $datos = Respuesta::texto('error interno', 500)->serializar(false, 'close');
            $seguir = false;
        }
        $this->poner($datos, $ahora);
        if (!$seguir) {
            $this->cerrando = true;
            $this->entrada = '';
        }
    }

    private function rechazar(Rechazo $rechazo, float $ahora): void
    {
        $this->poner(Respuesta::texto($rechazo->motivo, $rechazo->estado)->serializar(false, 'close'), $ahora);
        $this->cerrando = true;
        $this->entrada = '';
        $this->peticion = $this->trozos = null;
    }

    private function poner(string $datos, float $ahora): void
    {
        if (!$this->pendiente()) {
            $this->limiteEscritura = $ahora + $this->servidor->espera;
        }
        $this->salida .= $datos;
    }
}
