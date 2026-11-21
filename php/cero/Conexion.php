<?php

namespace Cero;

final class Conexion extends Enlace
{
    public ?Http2 $relevo = null;
    private int $inicio = 0;
    private bool $estrenada = false;
    private array $cola = [];
    private int $enviado = 0;
    private int $pendientes = 0;
    private int $reserva = 0;
    private int $leido = 0;
    private string $entrada = '';
    private string $fase = 'espera';
    private ?Peticion $peticion = null;
    private int|string $forma = 0;
    private ?Trozos $trozos = null;

    public function __construct(Servidor $servidor, float $ahora)
    {
        parent::__construct($servidor);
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
        $this->enviado += $octetos;
        while ($this->cola && $this->enviado >= strlen($this->cola[0])) {
            $this->enviado -= strlen(array_shift($this->cola));
            $this->cargar();
        }
        $this->avance($octetos, $ahora);
        if (!$this->pendiente() && !$this->cerrando && $this->fase === 'espera') {
            $this->limiteLectura = $ahora + $this->servidor->inactividad;
            $this->avanzar($ahora);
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
        return $this->pendientes + $this->enviado + max(strlen($this->entrada), $this->reserva)
            + ($this->trozos === null ? 0 : strlen($this->trozos->cuerpo));
    }

    private function caben(): void
    {
        if (!$this->cabe()) {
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
                    if (!$this->estrenada && !$this->segura && Http2::conPreambulo($this->entrada)) {
                        if (strlen($this->entrada) >= strlen(Http2::PREAMBULO)) {
                            $this->relevar(new Http2($this->servidor, $ahora, $this->entrada, $this->cliente));
                        }
                        return;
                    }
                    if ($this->estrenada) {
                        $this->limiteLectura = $ahora + $this->servidor->plazoCabecera;
                    }
                    $this->estrenada = true;
                    $this->fase = 'cabecera';
                    $this->inicio = hrtime(true);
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
            $this->caben();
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
            $this->caben();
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
        $this->reserva = 0;
        $this->fase = 'espera';
        $ajustes = $this->pendiente() || $this->segura ? null : Http2::ascenso($peticion);
        if ($ajustes !== null) {
            $this->relevar(new Http2($this->servidor, $ahora, $this->entrada, $this->cliente, $peticion, $ajustes));
            return;
        }
        $seguir = $peticion->persistente();
        $modo = !$seguir ? 'close' : ($peticion->version === 'HTTP/1.0' ? 'keep-alive' : null);
        [$respuesta, $cuerpo, $sana] = $this->contestar($peticion, $this->inicio);
        $seguir = $seguir && $sana;
        $this->poner($respuesta->cabeza($sana ? $modo : 'close'), $ahora);
        $this->poner($cuerpo, $ahora);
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
        $this->poner($this->rechazada($rechazo, $this->inicio, $this->peticion)->serializar('close'), $ahora);
        $this->cerrando = true;
        $this->entrada = '';
        $this->reserva = 0;
        $this->peticion = $this->trozos = null;
    }

    private function poner(string|Tramo $datos, float $ahora): void
    {
        if ($datos === '') {
            return;
        }
        $this->encolar($ahora);
        $this->cola[] = $datos;
        if (is_string($datos)) {
            $this->pendientes += strlen($datos);
        } elseif (count($this->cola) === 1) {
            $this->cargar();
        }
    }

    private function cargar(): void
    {
        $tramo = $this->cola[0] ?? null;
        if ($tramo instanceof Tramo) {
            $trozo = $tramo->leer($this->leido, Tramo::TROZO);
            $this->leido += strlen($trozo);
            $this->pendientes += strlen($trozo);
            if ($this->leido === $tramo->largo) {
                array_shift($this->cola);
                $this->leido = 0;
            }
            array_unshift($this->cola, $trozo);
        }
    }
}
