<?php

namespace Cero;

use RuntimeException;

final class FalloH2 extends RuntimeException
{
    public function __construct(public readonly int $codigo, string $porque)
    {
        parent::__construct($porque);
    }
}

final class Flujo
{
    public bool $remoto = false;
    public bool $cabeceras = false;
    public ?string $malformado = null;
    public ?int $por = PROTOCOLO;
    public ?int $declarado = null;
    public array $campos = [];
    public int $peso = 0;
    public string $cuerpo = '';
    public string|Tramo|null $respuesta = null;
    public ?Eventos $eventos = null;
    public int $desde = 0;
    public int $debe = 0;
    public float $limite = INF;
    public readonly int $inicio;

    public function __construct(public int $entrada, public int $ventana)
    {
        $this->inicio = hrtime(true);
    }
}

final class Bloque
{
    public function __construct(
        public readonly int $id,
        public readonly Flujo $flujo,
        public string $fragmento,
        public readonly bool $fin,
        public readonly bool $trailers,
        public readonly float $hasta,
    ) {
    }
}

const PREAMBULO = "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n";
const DATA = 0x0;
const HEADERS = 0x1;
const PRIORITY = 0x2;
const RST_STREAM = 0x3;
const SETTINGS = 0x4;
const PUSH_PROMISE = 0x5;
const PING = 0x6;
const GOAWAY = 0x7;
const WINDOW_UPDATE = 0x8;
const CONTINUATION = 0x9;
const FIN_FLUJO = 0x1;
const ACK = 0x1;
const FIN_CABECERAS = 0x4;
const RELLENO = 0x8;
const PRIORIDAD = 0x20;
const NINGUNO = 0x0;
const PROTOCOLO = 0x1;
const INTERNO = 0x2;
const CONTROL_DE_FLUJO = 0x3;
const FLUJO_CERRADO = 0x5;
const TAMANO = 0x6;
const RECHAZADO = 0x7;
const CANCELADO = 0x8;
const COMPRESION = 0x9;
const CALMA = 0xb;
const TRAMA = 16384;
const LISTA = 16384;
const FLUJOS = 128;
const VENTANA = 65535;
const BLOQUE = 65536;
const ANULADOS = 200;
const CONTROLES = 1000;
const CORTES = 1000;
const VACIAS = 100;
const COSTE_CAMPO = 448;
const MAXIMA = 0x7fffffff;
const RECUERDO = 256;
const LLENO = 131072;
const TOPE = 524288;
const DE_CONEXION = ['connection', 'keep-alive', 'proxy-connection', 'transfer-encoding', 'upgrade'];
const PSEUDO = [':method', ':scheme', ':path', ':authority'];
const NOMBRE = '/^[!#$%&\'*+\-.^_`|~0-9a-z]+$/D';

final class Http2 extends Enlace
{
    private float $ahora;
    private string $salida = '';
    private string $entrada = '';
    private int $leido = 0;
    private bool $preambulo = true;
    private bool $imposibles = false;
    private bool $avisada = false;
    private Hpack $hpack;
    private array $flujos = [];
    private array $cerrados = [];
    private int $ultimo = 0;
    private ?Bloque $bloque = null;
    private int $ventana = VENTANA;
    private int $recepcion = VENTANA;
    private int $inicial = VENTANA;
    private int $maxTrama = TRAMA;
    private int $retenido = 0;
    private int $guardado = 0;
    private int $anulados = 0;
    private int $control = 0;
    private int $cortes = 0;
    private int $vacias = 0;
    private float $ociosa;

    public function __construct(Servidor $servidor, float $ahora, string $entrada = '', ?string $cliente = null, ?Peticion $primera = null, string $ajustes = '')
    {
        parent::__construct($servidor, $cliente);
        $this->ahora = $this->ociosa = $ahora;
        $this->limiteLectura = $ahora + $servidor->inactividad;
        $this->hpack = new Hpack(4096, LISTA);
        if ($primera !== null) {
            $this->poner("HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: h2c\r\n\r\n");
        }
        $this->poner(trama(SETTINGS, 0, 0, pack('nNnNnNnNnN', 2, 0, 3, FLUJOS, 4, VENTANA, 5, TRAMA, 6, LISTA)));
        if ($primera !== null) {
            try {
                $this->aplicar($ajustes);
            } catch (FalloH2) {
                $this->imposibles = true;
            }
        }
        if ($primera !== null && !$this->imposibles) {
            $flujo = new Flujo(VENTANA, $this->inicial);
            $flujo->remoto = $flujo->cabeceras = true;
            $this->flujos[1] = $flujo;
            $this->ultimo = 1;
            $this->atender(1, ascendida($primera));
        }
        $this->recibir($entrada, $ahora);
    }

    public function pendiente(): bool
    {
        return $this->salida !== '';
    }

    public function porcion(int $maximo): string
    {
        return substr($this->salida, 0, $maximo);
    }

    public function leyendo(): bool
    {
        if ($this->finLectura) {
            return false;
        }
        return $this->cerrando ? $this->cortada : strlen($this->salida) < TOPE;
    }

    public function activos(): int
    {
        return count($this->flujos);
    }

    public function recibir(string $datos, float $ahora): void
    {
        $this->ahora = $ahora;
        if (!$this->cerrando) {
            $this->entrada .= $datos;
            try {
                $this->avanzar();
                $this->repartir();
            } catch (FalloH2 $fallo) {
                $this->romper($fallo->codigo);
            }
        }
        $this->cuadrar();
    }

    public function fin(float $ahora): void
    {
        $this->ahora = $ahora;
        $this->finLectura = true;
        if (!$this->cerrando) {
            $this->despedir();
        }
        $this->cuadrar();
    }

    public function escrito(int $octetos, float $ahora): void
    {
        $this->ahora = $ahora;
        $this->salida = substr($this->salida, $octetos);
        $this->avance($octetos, $ahora);
        if (!$this->cerrando) {
            $this->repartir();
        }
        $this->cuadrar();
    }

    public function vencida(float $ahora): bool
    {
        $this->ahora = $ahora;
        if ($this->pendiente() && $ahora >= $this->limiteEscritura) {
            return true;
        }
        if ($this->cerrando) {
            return $this->cortada && $ahora >= $this->limiteLectura;
        }
        try {
            if ($this->bloque !== null && $ahora >= $this->bloque->hasta) {
                throw new FalloH2(CALMA, 'un bloque de cabeceras que no termina a tiempo');
            }
            $enMarcha = false;
            foreach ($this->flujos as $id => $flujo) {
                if ($ahora >= $flujo->limite) {
                    $flujo->respuesta === null ? $this->rehusar($id, 408) : $this->cancelar($id, CANCELADO);
                } elseif ($flujo->respuesta !== null || $flujo->remoto) {
                    $enMarcha = true;
                }
            }
            if ($enMarcha) {
                $this->ociosa = $ahora;
            } elseif ($ahora >= $this->ociosa + $this->servidor->inactividad) {
                $this->romper(NINGUNO);
            }
            $this->repartir();
        } catch (FalloH2 $fallo) {
            $this->romper($fallo->codigo);
        }
        $this->cuadrar();
        return false;
    }

    public function apagar(float $ahora): bool
    {
        $this->ahora = $ahora;
        if ($this->cerrando || $this->entrada !== '' || $this->bloque !== null) {
            return false;
        }
        if (!$this->avisada) {
            $this->avisada = true;
            $this->poner(trama(GOAWAY, 0, 0, pack('NN', $this->ultimo, NINGUNO)));
            foreach ($this->flujos as $flujo) {
                $flujo->eventos?->apagar($ahora);
            }
        }
        if (!$this->flujos) {
            $this->despedir();
        }
        $this->cuadrar();
        return false;
    }

    public function soltar(): void
    {
        $this->despedir();
        parent::soltar();
    }

    public function ocupado(): int
    {
        return strlen($this->salida) + strlen($this->entrada) - $this->leido + $this->retenido + $this->guardado
            + strlen($this->bloque?->fragmento ?? '') + $this->hpack->ocupado;
    }

    protected function cuadrar(): void
    {
        parent::cuadrar();
        if (!$this->cerrando) {
            $limite = min($this->ociosa + $this->servidor->inactividad, $this->bloque?->hasta ?? INF);
            foreach ($this->flujos as $flujo) {
                $limite = min($limite, $flujo->limite);
            }
            $this->limiteLectura = $limite;
        }
    }

    private function poner(string $octetos): void
    {
        $this->encolar($this->ahora);
        $this->salida .= $octetos;
    }

    private function romper(int $codigo): void
    {
        $this->poner(trama(GOAWAY, 0, 0, pack('NN', $this->ultimo, $codigo)));
        $this->despedir();
    }

    private function despedir(): void
    {
        foreach (array_keys($this->flujos) as $id) {
            $this->olvidar($id, true);
        }
        $this->cerrando = true;
        $this->entrada = '';
        $this->leido = 0;
        $this->bloque = null;
        $this->limiteLectura = $this->ahora + 1;
    }

    private function avanzar(): void
    {
        if ($this->preambulo) {
            if (!con_preambulo($this->entrada)) {
                throw new FalloH2(PROTOCOLO, 'el preámbulo no es el de HTTP/2');
            }
            if (strlen($this->entrada) < strlen(PREAMBULO)) {
                return;
            }
            $this->entrada = substr($this->entrada, strlen(PREAMBULO));
            $this->preambulo = false;
            if ($this->imposibles) {
                throw new FalloH2(PROTOCOLO, 'HTTP2-Settings con un ajuste imposible');
            }
        }
        $this->leido = 0;
        $largo = strlen($this->entrada);
        while (!$this->cerrando && $largo - $this->leido >= 9) {
            $cabeza = unpack('Nlargo/Ctipo/Cbanderas/Nflujo', "\0" . substr($this->entrada, $this->leido, 9));
            if ($cabeza['largo'] > TRAMA) {
                throw new FalloH2(TAMANO, 'trama mayor que el máximo anunciado');
            }
            if ($largo - $this->leido < 9 + $cabeza['largo']) {
                break;
            }
            $carga = substr($this->entrada, $this->leido + 9, $cabeza['largo']);
            $this->leido += 9 + $cabeza['largo'];
            $this->procesar($cabeza['tipo'], $cabeza['banderas'], $cabeza['flujo'] & MAXIMA, $carga);
        }
        $this->entrada = $this->cerrando ? '' : substr($this->entrada, $this->leido);
        $this->leido = 0;
    }

    private function procesar(int $tipo, int $banderas, int $flujo, string $carga): void
    {
        if ($this->bloque !== null && ($tipo !== CONTINUATION || $flujo !== $this->bloque->id)) {
            throw new FalloH2(PROTOCOLO, 'trama por medio de un bloque de cabeceras');
        }
        if ($tipo === DATA || $tipo === HEADERS || $tipo === CONTINUATION) {
            $this->ociosa = $this->ahora;
        }
        match ($tipo) {
            DATA => $this->datos($banderas, $flujo, $carga),
            HEADERS => $this->cabeceras($banderas, $flujo, $carga),
            PRIORITY => $this->prioridad($flujo, $carga),
            RST_STREAM => $this->anulado($flujo, $carga),
            SETTINGS => $this->ajustes($banderas, $flujo, $carga),
            PUSH_PROMISE => throw new FalloH2(PROTOCOLO, 'PUSH_PROMISE de un cliente'),
            PING => $this->ping($banderas, $flujo, $carga),
            GOAWAY => $this->adios($flujo),
            WINDOW_UPDATE => $this->credito($flujo, $carga),
            CONTINUATION => $this->continuacion($banderas, $flujo, $carga),
            default => $this->sinTrabajo(),
        };
    }

    private function sinTrabajo(): void
    {
        if (++$this->control > CONTROLES) {
            throw new FalloH2(CALMA, 'demasiadas tramas de control sin abrir un flujo');
        }
    }

    private function vacia(): void
    {
        if (++$this->vacias > VACIAS) {
            throw new FalloH2(CALMA, 'demasiadas tramas vacías');
        }
    }

    private function ajustes(int $banderas, int $flujo, string $carga): void
    {
        if ($flujo !== 0) {
            throw new FalloH2(PROTOCOLO, 'SETTINGS sobre un flujo');
        }
        if ($banderas & ACK) {
            if ($carga !== '') {
                throw new FalloH2(TAMANO, 'SETTINGS con ACK y carga');
            }
            return;
        }
        if (strlen($carga) % 6 !== 0) {
            throw new FalloH2(TAMANO, 'SETTINGS que no es múltiplo de seis');
        }
        $this->sinTrabajo();
        $this->aplicar($carga);
        $this->poner(trama(SETTINGS, ACK, 0));
    }

    private function aplicar(string $carga): void
    {
        $valores = valores($carga);
        if (isset($valores[4])) {
            $delta = $valores[4] - $this->inicial;
            foreach ($this->flujos as $flujo) {
                if ($flujo->ventana + $delta > MAXIMA) {
                    throw new FalloH2(CONTROL_DE_FLUJO, 'la ventana inicial desborda la de un flujo');
                }
            }
            foreach ($this->flujos as $flujo) {
                $flujo->ventana += $delta;
            }
            $this->inicial = $valores[4];
        }
        $this->maxTrama = $valores[5] ?? $this->maxTrama;
    }

    private function ping(int $banderas, int $flujo, string $carga): void
    {
        if ($flujo !== 0) {
            throw new FalloH2(PROTOCOLO, 'PING sobre un flujo');
        }
        if (strlen($carga) !== 8) {
            throw new FalloH2(TAMANO, 'PING que no mide ocho');
        }
        if ($banderas & ACK) {
            return;
        }
        $this->sinTrabajo();
        $this->poner(trama(PING, ACK, 0, $carga));
    }

    private function adios(int $flujo): void
    {
        if ($flujo !== 0) {
            throw new FalloH2(PROTOCOLO, 'GOAWAY sobre un flujo');
        }
    }

    private function credito(int $id, string $carga): void
    {
        if (strlen($carga) !== 4) {
            throw new FalloH2(TAMANO, 'WINDOW_UPDATE que no mide cuatro');
        }
        $incremento = unpack('N', $carga)[1] & MAXIMA;
        if ($id === 0 && $incremento === 0) {
            throw new FalloH2(PROTOCOLO, 'incremento cero sobre la conexión');
        }
        if ($id > $this->ultimo) {
            throw new FalloH2(PROTOCOLO, 'WINDOW_UPDATE sobre un flujo que no ha existido');
        }
        if (!$this->flujos) {
            $this->sinTrabajo();
        }
        if ($id === 0) {
            if ($this->ventana + $incremento > MAXIMA) {
                throw new FalloH2(CONTROL_DE_FLUJO, 'la ventana de la conexión pasa de 2^31-1');
            }
            $this->ventana += $incremento;
            return;
        }
        if ($incremento === 0) {
            $this->cortar($id, PROTOCOLO);
            return;
        }
        $flujo = $this->flujos[$id] ?? null;
        if ($flujo === null) {
            return;
        }
        if ($flujo->ventana + $incremento > MAXIMA) {
            $this->cortar($id, CONTROL_DE_FLUJO);
            return;
        }
        $flujo->ventana += $incremento;
    }

    private function prioridad(int $id, string $carga): void
    {
        if ($id === 0) {
            throw new FalloH2(PROTOCOLO, 'PRIORITY sobre la conexión');
        }
        if (strlen($carga) !== 5) {
            throw new FalloH2(TAMANO, 'PRIORITY que no mide cinco');
        }
        $this->sinTrabajo();
        if ((unpack('N', $carga)[1] & MAXIMA) === $id) {
            $this->cortar($id, PROTOCOLO);
        }
    }

    private function anulado(int $id, string $carga): void
    {
        if ($id === 0) {
            throw new FalloH2(PROTOCOLO, 'RST_STREAM sobre la conexión');
        }
        if (strlen($carga) !== 4) {
            throw new FalloH2(TAMANO, 'RST_STREAM que no mide cuatro');
        }
        if ($id > $this->ultimo) {
            throw new FalloH2(PROTOCOLO, 'RST_STREAM de un flujo que no ha existido');
        }
        if (isset($this->flujos[$id])) {
            $this->olvidar($id, false);
        }
        if (++$this->anulados > ANULADOS) {
            throw new FalloH2(CALMA, 'demasiados flujos anulados');
        }
    }

    private function cabeceras(int $banderas, int $id, string $carga): void
    {
        if ($id === 0) {
            throw new FalloH2(PROTOCOLO, 'HEADERS sobre el flujo 0');
        }
        if ($id % 2 === 0) {
            throw new FalloH2(PROTOCOLO, 'HEADERS sobre un flujo par: los pares son del servidor');
        }
        $fragmento = recortar(HEADERS, $banderas, $carga);
        $fin = ($banderas & FIN_FLUJO) !== 0;
        $flujo = $this->flujos[$id] ?? null;
        $trailers = $flujo !== null && !$flujo->remoto && $flujo->cabeceras;
        if ($trailers && !$fin) {
            throw new FalloH2(PROTOCOLO, 'segundo bloque de cabeceras sin fin de flujo');
        }
        if ($flujo?->remoto) {
            $flujo->malformado = 'cabeceras después del fin de flujo';
            $flujo->por = FLUJO_CERRADO;
        }
        $flujo ??= $this->abrir($id, $banderas, $carga);
        if ($fragmento === '' && !($banderas & FIN_CABECERAS)) {
            $this->vacia();
        }
        $bloque = new Bloque($id, $flujo, $fragmento, $fin, $trailers, $this->ahora + $this->servidor->plazoCabecera);
        if ($banderas & FIN_CABECERAS) {
            $this->terminar($bloque);
        } else {
            $this->bloque = $bloque;
        }
    }

    private function abrir(int $id, int $banderas, string $carga): Flujo
    {
        if (isset($this->cerrados[$id])) {
            if (!$this->cerrados[$id]) {
                throw new FalloH2(FLUJO_CERRADO, 'cabeceras sobre un flujo cerrado');
            }
            $flujo = new Flujo(0, 0);
            $flujo->malformado = 'cabeceras sobre un flujo que cortamos';
            $flujo->por = null;
            return $flujo;
        }
        if ($id <= $this->ultimo) {
            throw new FalloH2(PROTOCOLO, 'identificador de flujo que no avanza');
        }
        $flujo = new Flujo(VENTANA, $this->inicial);
        if ($this->avisada || count($this->flujos) >= FLUJOS) {
            $flujo->malformado = $this->avisada ? 'el servidor se apaga' : 'tope de flujos';
            $flujo->por = RECHAZADO;
        } else {
            $this->control = 0;
        }
        if (($banderas & PRIORIDAD) && (unpack('N', substr($carga, ($banderas & RELLENO) ? 1 : 0, 4))[1] & MAXIMA) === $id) {
            $flujo->malformado = 'el flujo depende de sí mismo';
        }
        $this->ultimo = $id;
        return $this->flujos[$id] = $flujo;
    }

    private function continuacion(int $banderas, int $id, string $carga): void
    {
        if ($this->bloque === null) {
            throw new FalloH2(PROTOCOLO, 'CONTINUATION sin HEADERS delante');
        }
        $this->bloque->fragmento .= $carga;
        if (strlen($this->bloque->fragmento) > BLOQUE) {
            throw new FalloH2(CALMA, 'bloque de cabeceras sin fin');
        }
        if (!($banderas & FIN_CABECERAS)) {
            if ($carga === '') {
                $this->vacia();
            }
            return;
        }
        $bloque = $this->bloque;
        $this->bloque = null;
        $this->terminar($bloque);
    }

    private function terminar(Bloque $bloque): void
    {
        $campos = $this->hpack->decodificar($bloque->fragmento);
        [$id, $flujo] = [$bloque->id, $bloque->flujo];
        if ($flujo->malformado !== null) {
            if ($flujo->por !== null) {
                $this->cortar($id, $flujo->por);
            }
            return;
        }
        if ($bloque->trailers) {
            $this->trailers($id, $flujo, $campos);
            return;
        }
        $declarado = validar($campos);
        if ($declarado === false) {
            $this->cortar($id, PROTOCOLO);
            return;
        }
        $flujo->cabeceras = true;
        $peso = array_sum(array_map(fn($c) => strlen($c[0]) + strlen($c[1]) + COSTE_CAMPO, $campos));
        if (!$this->cabe($peso)) {
            $this->cortar($id, RECHAZADO);
            return;
        }
        $flujo->campos = $campos;
        $flujo->peso = $peso;
        $this->guardado += $peso;
        $flujo->declarado = $declarado;
        if ($bloque->fin) {
            $this->completo($id, $flujo);
        } elseif ($declarado !== null && $declarado > $this->servidor->limiteCuerpo) {
            $this->rehusar($id, 413);
        } else {
            $flujo->limite = $this->ahora + $this->servidor->plazoCuerpo;
        }
    }

    private function trailers(int $id, Flujo $flujo, array $campos): void
    {
        foreach ($campos as [$nombre]) {
            if (!preg_match(NOMBRE, $nombre) || in_array($nombre, DE_CONEXION, true)) {
                $this->cortar($id, PROTOCOLO);
                return;
            }
        }
        $this->completo($id, $flujo);
    }

    private function datos(int $banderas, int $id, string $carga): void
    {
        if ($id === 0) {
            throw new FalloH2(PROTOCOLO, 'DATA sobre el flujo 0');
        }
        $largo = strlen($carga);
        if ($largo > $this->recepcion) {
            throw new FalloH2(CONTROL_DE_FLUJO, 'el cliente se pasó de la ventana de la conexión');
        }
        $this->recepcion = $this->reponer(0, $this->recepcion - $largo);
        $fin = ($banderas & FIN_FLUJO) !== 0;
        $datos = recortar(DATA, $banderas, $carga);
        if ($largo === 0 && !$fin) {
            $this->vacia();
        }
        $flujo = $this->flujos[$id] ?? null;
        if ($flujo === null) {
            if ($id > $this->ultimo) {
                throw new FalloH2(PROTOCOLO, 'DATA sobre un flujo que no ha existido');
            }
            if (!($this->cerrados[$id] ?? false)) {
                $this->cortar($id, FLUJO_CERRADO);
            }
            return;
        }
        if ($flujo->remoto) {
            $this->cortar($id, FLUJO_CERRADO);
            return;
        }
        $this->acumular($id, $flujo, $largo, $datos, $fin);
    }

    private function acumular(int $id, Flujo $flujo, int $largo, string $datos, bool $fin): void
    {
        if ($largo > $flujo->entrada) {
            throw new FalloH2(CONTROL_DE_FLUJO, 'el cliente se pasó de la ventana del flujo');
        }
        $flujo->entrada -= $largo;
        $total = strlen($flujo->cuerpo) + strlen($datos);
        if ($flujo->declarado !== null && $total > $flujo->declarado) {
            $this->cortar($id, PROTOCOLO);
            return;
        }
        if ($total > $this->servidor->limiteCuerpo) {
            $this->rehusar($id, 413);
            return;
        }
        if (!$this->cabe(strlen($datos))) {
            $this->rehusar($id, 503);
            return;
        }
        $flujo->cuerpo .= $datos;
        $this->guardado += strlen($datos);
        if ($fin) {
            $this->completo($id, $flujo);
        } else {
            $flujo->entrada = $this->reponer($id, $flujo->entrada);
        }
    }

    private function reponer(int $id, int $ventana): int
    {
        if ($ventana >= VENTANA / 2) {
            return $ventana;
        }
        $this->poner(trama(WINDOW_UPDATE, 0, $id, pack('N', VENTANA - $ventana)));
        return VENTANA;
    }

    private function completo(int $id, Flujo $flujo): void
    {
        $flujo->remoto = true;
        $flujo->limite = INF;
        if ($flujo->declarado !== null && strlen($flujo->cuerpo) !== $flujo->declarado) {
            $this->cortar($id, PROTOCOLO);
            return;
        }
        $peticion = $this->peticion($flujo);
        $this->guardado -= strlen($flujo->cuerpo) + $flujo->peso;
        $flujo->cuerpo = '';
        $flujo->campos = [];
        $flujo->peso = 0;
        $this->atender($id, $peticion);
    }

    private function peticion(Flujo $flujo): Peticion|Rechazo
    {
        $pseudo = $cabeceras = $galletas = [];
        foreach ($flujo->campos as [$nombre, $valor]) {
            if (str_starts_with($nombre, ':')) {
                $pseudo[$nombre] = $valor;
            } elseif ($nombre === 'cookie') {
                $galletas[] = $valor;
            } else {
                $cabeceras[] = [$nombre, $valor];
            }
        }
        if ($galletas) {
            $cabeceras[] = ['cookie', implode('; ', $galletas)];
        }
        if (isset($pseudo[':authority']) && !in_array('host', array_column($cabeceras, 0), true)) {
            $cabeceras[] = ['host', $pseudo[':authority']];
        }
        $verbo = $pseudo[':method'];
        try {
            token($verbo);
            [$camino, $consulta] = destino($verbo, $pseudo[':path']);
        } catch (Rechazo $rechazo) {
            return $rechazo;
        }
        $peticion = new Peticion($verbo, $pseudo[':path'], $camino, $consulta, 'HTTP/2', $cabeceras);
        $peticion->cuerpo = $flujo->cuerpo;
        return $peticion;
    }

    private function atender(int $id, Peticion|Rechazo $peticion): void
    {
        $inicio = $this->flujos[$id]->inicio;
        if ($peticion instanceof Rechazo) {
            $respuesta = $this->rechazada($peticion, $inicio);
            $cuerpo = $respuesta->cuerpo;
            $this->entregar($id, $respuesta, $cuerpo);
            return;
        }
        $this->enFibra($peticion, $inicio, function (array $hecho, bool $tarde) use ($id, $peticion) {
            if ($this->cerrada || $this->cerrando || !isset($this->flujos[$id])) {
                return;
            }
            [$respuesta, $cuerpo] = $hecho;
            if (!$tarde) {
                $this->contestado($id, $peticion, $respuesta, $cuerpo);
                return;
            }
            $this->ahora = reloj();
            try {
                $this->contestado($id, $peticion, $respuesta, $cuerpo);
                $this->repartir();
            } catch (FalloH2 $fallo) {
                $this->romper($fallo->codigo);
            }
            $this->cuadrar();
        });
    }

    private function contestado(int $id, Peticion $peticion, Respuesta $respuesta, string|Tramo $cuerpo): void
    {
        if ($peticion->canal instanceof Eventos && $peticion->canal->propia($respuesta)) {
            $this->cabezas($id, campos_h2($respuesta, false), false);
            $this->abrirEventos($id, $peticion->canal);
            return;
        }
        $this->entregar($id, $respuesta, $cuerpo);
    }

    private function entregar(int $id, Respuesta $respuesta, string|Tramo $cuerpo): void
    {
        $retenido = en_memoria($cuerpo);
        if ($retenido > 0 && $this->retenido > 0 && $this->retenido + $retenido > $this->servidor->respuestasEnVuelo) {
            throw new FalloH2(CALMA, 'las respuestas en vuelo pasan del presupuesto de la conexión');
        }
        $this->cabezas($id, campos_h2($respuesta), $cuerpo === '');
        if ($cuerpo === '') {
            $this->olvidar($id, false);
            return;
        }
        $flujo = $this->flujos[$id];
        $flujo->respuesta = $cuerpo;
        $flujo->debe = min(largo($cuerpo), AVANCE);
        $flujo->limite = $this->ahora + $this->servidor->espera;
        $this->retenido += $retenido;
    }

    private function abrirEventos(int $id, Eventos $eventos): void
    {
        $flujo = $this->flujos[$id];
        $flujo->respuesta = '';
        $flujo->eventos = $eventos;
        $eventos->atar(fn(?string $octetos) => $this->empujar($id, $octetos));
    }

    private function empujar(int $id, ?string $octetos): bool
    {
        $flujo = $this->flujos[$id] ?? null;
        if ($flujo?->eventos === null || $this->cerrando) {
            return false;
        }
        $this->ahora = reloj();
        $resta = strlen($flujo->respuesta) - $flujo->desde;
        if ($octetos === null) {
            $flujo->eventos = null;
        } elseif ($resta + strlen($octetos) > $flujo->eventos->tope || $this->retenido + strlen($octetos) > $this->servidor->respuestasEnVuelo
            || !$this->cabe(strlen($octetos))) {
            $this->cancelar($id, CANCELADO);
        } else {
            $this->retenido += strlen($octetos) - $flujo->desde;
            $flujo->respuesta = substr($flujo->respuesta, $flujo->desde) . $octetos;
            $flujo->desde = 0;
        }
        if ($resta === 0 && isset($this->flujos[$id])) {
            $flujo->debe = min(strlen($flujo->respuesta), AVANCE);
            $flujo->limite = $this->ahora + $this->servidor->espera;
        }
        $this->repartir();
        $this->cuadrar();
        return isset($this->flujos[$id]);
    }

    private function cabezas(int $id, array $campos, bool $fin): void
    {
        $trozos = str_split(hpack_codificar($campos), $this->maxTrama);
        $ultimo = count($trozos) - 1;
        foreach ($trozos as $i => $trozo) {
            $banderas = ($i === 0 && $fin ? FIN_FLUJO : 0) | ($i === $ultimo ? FIN_CABECERAS : 0);
            $this->poner(trama($i === 0 ? HEADERS : CONTINUATION, $banderas, $id, $trozo));
        }
    }

    private function rehusar(int $id, int $estado): void
    {
        $this->cabezas($id, campos_h2($this->rechazada(new Rechazo($estado, ''), $this->flujos[$id]->inicio)), true);
        $this->cancelar($id, NINGUNO);
    }

    private function cortar(int $id, int $codigo): void
    {
        $this->cancelar($id, $codigo);
        if (++$this->cortes > CORTES) {
            throw new FalloH2(CALMA, 'demasiados flujos cortados');
        }
    }

    private function cancelar(int $id, int $codigo): void
    {
        $this->poner(trama(RST_STREAM, 0, $id, pack('N', $codigo)));
        $this->olvidar($id, true);
    }

    private function olvidar(int $id, bool $nuestro): void
    {
        $flujo = $this->flujos[$id] ?? null;
        if ($flujo !== null) {
            $this->retenido -= en_memoria($flujo->respuesta ?? '');
            $this->guardado -= strlen($flujo->cuerpo) + $flujo->peso;
            unset($this->flujos[$id]);
            $eventos = $flujo->eventos;
            $flujo->eventos = null;
            $eventos?->perdido();
        }
        $this->cerrados[$id] = $nuestro;
        if (count($this->cerrados) > RECUERDO) {
            unset($this->cerrados[array_key_first($this->cerrados)]);
        }
    }

    private function tramaDeDatos(): int
    {
        return min($this->maxTrama, TROZO);
    }

    private function repartir(): void
    {
        while (!$this->cerrando && strlen($this->salida) < LLENO && $this->ventana > 0) {
            $movido = false;
            foreach ($this->flujos as $id => $flujo) {
                $resta = largo($flujo->respuesta ?? '') - $flujo->desde;
                if ($flujo->respuesta === null || $flujo->ventana <= 0 || ($resta === 0 && $flujo->eventos !== null)) {
                    continue;
                }
                $n = min($resta, $flujo->ventana, $this->ventana, $this->tramaDeDatos());
                $fin = $n === $resta && $flujo->eventos === null;
                try {
                    $datos = trozo($flujo->respuesta, $flujo->desde, $n);
                } catch (RuntimeException $fallo) {
                    $this->servidor->anotar('no se pudo seguir enviando una respuesta', $fallo);
                    $this->cancelar($id, INTERNO);
                    continue;
                }
                $this->poner(trama(DATA, $fin ? FIN_FLUJO : 0, $id, $datos));
                $flujo->desde += $n;
                $flujo->ventana -= $n;
                $this->ventana -= $n;
                $movido = true;
                if ($fin) {
                    $this->olvidar($id, false);
                } elseif ($n === $resta) {
                    $flujo->limite = INF;
                } elseif (($flujo->debe -= $n) <= 0) {
                    $flujo->debe = min($resta - $n, AVANCE);
                    $flujo->limite = $this->ahora + $this->servidor->espera;
                }
                if (strlen($this->salida) >= LLENO || $this->ventana <= 0) {
                    break;
                }
            }
            if (!$movido) {
                break;
            }
        }
    }
}

function con_preambulo(string $entrada): bool
{
    return str_starts_with(PREAMBULO, substr($entrada, 0, strlen(PREAMBULO)));
}

function ascenso(Peticion $peticion): ?string
{
    $ajustes = $peticion->todas('http2-settings');
    if ($peticion->version !== 'HTTP/1.1' || count($ajustes) !== 1 || fichas($peticion->cabecera('upgrade')) !== ['h2c']
        || array_diff(['upgrade', 'http2-settings'], fichas($peticion->cabecera('connection')))
        || strlen($peticion->cuerpo) > VENTANA || !preg_match('/^[A-Za-z0-9_-]+$/D', $ajustes[0]) || strlen($ajustes[0]) % 4 === 1) {
        return null;
    }
    $crudo = base64_decode(strtr($ajustes[0], '-_', '+/'), true);
    return $crudo === false || strlen($crudo) % 6 !== 0 ? null : $crudo;
}

function ascendida(Peticion $p): Peticion
{
    $quitar = [...DE_CONEXION, 'http2-settings'];
    $cabeceras = array_values(array_filter($p->cabeceras, fn($c) => !in_array($c[0], $quitar, true)));
    $nueva = new Peticion($p->verbo, $p->destino, $p->camino, $p->consulta, 'HTTP/2', $cabeceras);
    $nueva->cuerpo = $p->cuerpo;
    return $nueva;
}

function trama(int $tipo, int $banderas, int $flujo, string $carga = ''): string
{
    return substr(pack('N', strlen($carga)), 1) . chr($tipo) . chr($banderas) . pack('N', $flujo) . $carga;
}

function valores(string $carga): array
{
    $valores = [];
    foreach (str_split($carga, 6) as $par) {
        ['id' => $id, 'valor' => $valor] = unpack('nid/Nvalor', $par);
        $valores[$id] = match (true) {
            $id === 2 && $valor > 1 => throw new FalloH2(PROTOCOLO, 'ENABLE_PUSH que no es 0 ni 1'),
            $id === 4 && $valor > MAXIMA => throw new FalloH2(CONTROL_DE_FLUJO, 'ventana inicial imposible'),
            $id === 5 && ($valor < TRAMA || $valor > 0xffffff) => throw new FalloH2(PROTOCOLO, 'MAX_FRAME_SIZE fuera de rango'),
            default => $valor,
        };
    }
    return $valores;
}

function recortar(int $tipo, int $banderas, string $carga): string
{
    $desde = $relleno = 0;
    $largo = strlen($carga);
    if ($banderas & RELLENO) {
        if ($largo === 0) {
            throw new FalloH2(PROTOCOLO, 'relleno declarado y carga vacía');
        }
        $relleno = ord($carga[0]);
        $desde = 1;
    }
    if ($tipo === HEADERS && ($banderas & PRIORIDAD)) {
        $desde += 5;
    }
    if ($desde + $relleno > $largo) {
        throw new FalloH2(PROTOCOLO, 'relleno mayor que la carga');
    }
    return substr($carga, $desde, $largo - $desde - $relleno);
}

function validar(array $campos): int|null|false
{
    $pseudo = [];
    $normal = false;
    $largos = [];
    foreach ($campos as [$nombre, $valor]) {
        if (strpbrk($valor, "\0\r\n") !== false) {
            return false;
        }
        if (str_starts_with($nombre, ':')) {
            if ($normal || isset($pseudo[$nombre]) || !in_array($nombre, PSEUDO, true)) {
                return false;
            }
            $pseudo[$nombre] = $valor;
            continue;
        }
        $normal = true;
        if (!preg_match(NOMBRE, $nombre) || in_array($nombre, DE_CONEXION, true)
            || ($nombre === 'te' && trim($valor, " \t") !== 'trailers')) {
            return false;
        }
        if ($nombre === 'content-length') {
            $largos[] = $valor;
        }
    }
    if (!isset($pseudo[':method'], $pseudo[':scheme'], $pseudo[':path']) || $pseudo[':path'] === '') {
        return false;
    }
    if (!$largos) {
        return null;
    }
    $largo = longitud($largos);
    return $largo === null || strlen($largo) > 15 ? false : (int) $largo;
}

function campos_h2(Respuesta $respuesta, bool $largo = true): array
{
    $campos = [[':status', (string) $respuesta->estado]];
    foreach ($respuesta->campos($largo) as [$nombre, $valor]) {
        $nombre = strtolower($nombre);
        if (!in_array($nombre, DE_CONEXION, true)) {
            $campos[] = [$nombre, $valor];
        }
    }
    return $campos;
}
