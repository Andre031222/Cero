<?php

namespace Cero;

final class Conexion extends Enlace
{
    use Cola;

    public ?Enlace $relevo = null;
    private int $inicio = 0;
    private bool $estrenada = false;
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

    public function leyendo(): bool
    {
        if ($this->finLectura) {
            return false;
        }
        if ($this->cerrando) {
            return $this->cortada;
        }
        return $this->fase !== 'accion' && !($this->fase === 'espera' && $this->pendiente());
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
        $this->retirar($octetos);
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

    public function apagar(float $ahora): bool
    {
        return !$this->cerrando && $this->fase === 'espera' && $this->entrada === '' && !$this->pendiente();
    }

    public function ocupado(): int
    {
        return $this->encolado() + strlen($this->entrada)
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
            while (!$this->cerrando && $this->fase !== 'accion') {
                if ($this->fase === 'espera') {
                    if ($this->pendiente() || $this->entrada === '') {
                        return;
                    }
                    if (!$this->estrenada && !$this->segura && con_preambulo($this->entrada)) {
                        if (strlen($this->entrada) >= strlen(PREAMBULO)) {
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
        $leida = cabeza($this->entrada);
        if ($leida === null) {
            return false;
        }
        [$this->peticion, $usados] = $leida;
        $this->inicio = hrtime(true);
        $this->entrada = substr($this->entrada, $usados);
        $this->forma = encuadre($this->peticion, $this->servidor->limite($this->peticion->camino));
        $this->trozos = $this->forma === 'chunked' ? new Trozos($this->servidor->limite($this->peticion->camino)) : null;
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
            $this->caben();
            if (!$listo) {
                return false;
            }
            $this->peticion->cuerpo = $this->trozos->cuerpo;
            return true;
        }
        if ($this->forma !== 0) {
            $this->caben();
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
        $ajustes = $this->pendiente() || $this->segura ? null : ascenso($peticion);
        if ($ajustes !== null) {
            $this->relevar(new Http2($this->servidor, $ahora, $this->entrada, $this->cliente, $peticion, $ajustes));
            return;
        }
        $seguir = $peticion->persistente() && (!$this->servidor->parando() || $this->entrada !== '');
        $modo = !$seguir ? 'close' : ($peticion->version === 'HTTP/1.0' ? 'keep-alive' : null);
        $this->fase = 'accion';
        $this->enFibra($peticion, $this->inicio, function (array $hecho, bool $tarde) use ($peticion, $seguir, $modo, $ahora) {
            if (!$this->cerrada) {
                $ahora = $tarde ? reloj() : $ahora;
                $this->entregar($peticion, $hecho, $seguir, $modo, $ahora);
                if ($tarde) {
                    $this->avanzar($ahora);
                    $this->cuadrar();
                }
            }
        });
    }

    private function entregar(Peticion $peticion, array $hecho, bool $seguir, ?string $modo, float $ahora): void
    {
        $this->fase = 'espera';
        [$respuesta, $cuerpo, $sana] = $hecho;
        if ($peticion->canal?->tomar($respuesta, $this->porcion(PHP_INT_MAX), $this->entrada, $ahora)) {
            $this->relevar($peticion->canal);
            return;
        }
        $seguir = $seguir && $sana;
        $this->poner($respuesta->cabeza($sana ? $modo : 'close'), $ahora);
        $this->poner($cuerpo, $ahora);
        if (!$seguir) {
            $this->cerrando = true;
            $this->entrada = '';
        }
    }

    private function relevar(Enlace $relevo): void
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
        $this->peticion = $this->trozos = null;
    }
}
