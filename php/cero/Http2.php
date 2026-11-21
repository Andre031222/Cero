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
    public ?int $por = Http2::PROTOCOLO;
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

final class Http2 extends Enlace
{
    public const PREAMBULO = "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n";
    public const DATA = 0x0;
    public const HEADERS = 0x1;
    public const PRIORITY = 0x2;
    public const RST_STREAM = 0x3;
    public const SETTINGS = 0x4;
    public const PUSH_PROMISE = 0x5;
    public const PING = 0x6;
    public const GOAWAY = 0x7;
    public const WINDOW_UPDATE = 0x8;
    public const CONTINUATION = 0x9;
    public const FIN_FLUJO = 0x1;
    public const ACK = 0x1;
    public const FIN_CABECERAS = 0x4;
    public const RELLENO = 0x8;
    public const PRIORIDAD = 0x20;
    public const NINGUNO = 0x0;
    public const PROTOCOLO = 0x1;
    public const INTERNO = 0x2;
    public const CONTROL_DE_FLUJO = 0x3;
    public const FLUJO_CERRADO = 0x5;
    public const TAMANO = 0x6;
    public const RECHAZADO = 0x7;
    public const CANCELADO = 0x8;
    public const COMPRESION = 0x9;
    public const CALMA = 0xb;
    public const TRAMA = 16384;
    public const LISTA = 16384;
    public const FLUJOS = 128;
    public const VENTANA = 65535;
    private const BLOQUE = 65536;
    public const ANULADOS = 200;
    public const CONTROL = 1000;
    public const CORTES = 1000;
    public const VACIAS = 100;
    private const COSTE_CAMPO = 448;
    private const MAXIMA = 0x7fffffff;
    private const RECUERDO = 256;
    private const LLENO = 131072;
    private const TOPE = 524288;
    private const DE_CONEXION = ['connection', 'keep-alive', 'proxy-connection', 'transfer-encoding', 'upgrade'];
    private const PSEUDO = [':method', ':scheme', ':path', ':authority'];
    private const NOMBRE = '/^[!#$%&\'*+\-.^_`|~0-9a-z]+$/';

    private float $ahora;
    private string $salida = '';
    private string $entrada = '';
    private int $leido = 0;
    private bool $preambulo = true;
    private Hpack $hpack;
    private array $flujos = [];
    private array $cerrados = [];
    private int $ultimo = 0;
    private ?Bloque $bloque = null;
    private int $ventana = self::VENTANA;
    private int $recepcion = self::VENTANA;
    private int $inicial = self::VENTANA;
    private int $maxTrama = self::TRAMA;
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
        $this->hpack = new Hpack(4096, self::LISTA);
        if ($primera !== null) {
            $this->poner("HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: h2c\r\n\r\n");
        }
        $this->poner(self::trama(self::SETTINGS, 0, 0, pack('nNnNnNnNnN', 2, 0, 3, self::FLUJOS, 4, self::VENTANA, 5, self::TRAMA, 6, self::LISTA)));
        if ($primera !== null) {
            $this->aplicar($ajustes);
            $flujo = new Flujo(self::VENTANA, $this->inicial);
            $flujo->remoto = $flujo->cabeceras = true;
            $this->flujos[1] = $flujo;
            $this->ultimo = 1;
            $this->atender(1, self::ascendida($primera));
        }
        $this->recibir($entrada, $ahora);
    }

    public static function conPreambulo(string $entrada): bool
    {
        return str_starts_with(self::PREAMBULO, substr($entrada, 0, strlen(self::PREAMBULO)));
    }

    public static function ascenso(Peticion $peticion): ?string
    {
        $ajustes = $peticion->todas('http2-settings');
        if ($peticion->version !== 'HTTP/1.1' || count($ajustes) !== 1 || !in_array('h2c', fichas($peticion->cabecera('upgrade')), true)
            || array_diff(['upgrade', 'http2-settings'], fichas($peticion->cabecera('connection')))) {
            return null;
        }
        $texto = preg_replace('/={1,2}$/', '', $ajustes[0]);
        if (!preg_match('/^[A-Za-z0-9_-]*$/', $texto) || strlen($texto) % 4 === 1) {
            return null;
        }
        $crudo = base64_decode(strtr($texto, '-_', '+/'), true);
        if ($crudo === false || strlen($crudo) % 6 !== 0) {
            return null;
        }
        try {
            self::valores($crudo);
        } catch (FalloH2) {
            return null;
        }
        return $crudo;
    }

    private static function ascendida(Peticion $p): Peticion
    {
        $quitar = [...self::DE_CONEXION, 'http2-settings'];
        $cabeceras = array_values(array_filter($p->cabeceras, fn($c) => !in_array($c[0], $quitar, true)));
        $nueva = new Peticion($p->verbo, $p->destino, $p->camino, $p->consulta, 'HTTP/2', $cabeceras);
        $nueva->cuerpo = $p->cuerpo;
        return $nueva;
    }

    public static function trama(int $tipo, int $banderas, int $flujo, string $carga = ''): string
    {
        return substr(pack('N', strlen($carga)), 1) . chr($tipo) . chr($banderas) . pack('N', $flujo) . $carga;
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
        return $this->cerrando ? $this->cortada : strlen($this->salida) < self::TOPE;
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
                throw new FalloH2(self::CALMA, 'un bloque de cabeceras que no termina a tiempo');
            }
            $enMarcha = false;
            foreach ($this->flujos as $id => $flujo) {
                if ($ahora >= $flujo->limite) {
                    $flujo->respuesta === null ? $this->rehusar($id, 408) : $this->cancelar($id, self::CANCELADO);
                } elseif ($flujo->respuesta !== null) {
                    $enMarcha = true;
                }
            }
            if ($enMarcha) {
                $this->ociosa = $ahora;
            } elseif ($ahora >= $this->ociosa + $this->servidor->inactividad) {
                $this->romper(self::NINGUNO);
            }
            $this->repartir();
        } catch (FalloH2 $fallo) {
            $this->romper($fallo->codigo);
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
        $this->poner(self::trama(self::GOAWAY, 0, 0, pack('NN', $this->ultimo, $codigo)));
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
            if (!self::conPreambulo($this->entrada)) {
                throw new FalloH2(self::PROTOCOLO, 'el preámbulo no es el de HTTP/2');
            }
            if (strlen($this->entrada) < strlen(self::PREAMBULO)) {
                return;
            }
            $this->entrada = substr($this->entrada, strlen(self::PREAMBULO));
            $this->preambulo = false;
        }
        $this->leido = 0;
        $largo = strlen($this->entrada);
        while (!$this->cerrando && $largo - $this->leido >= 9) {
            $cabeza = unpack('Nlargo/Ctipo/Cbanderas/Nflujo', "\0" . substr($this->entrada, $this->leido, 9));
            if ($cabeza['largo'] > self::TRAMA) {
                throw new FalloH2(self::TAMANO, 'trama mayor que el máximo anunciado');
            }
            if ($largo - $this->leido < 9 + $cabeza['largo']) {
                break;
            }
            $carga = substr($this->entrada, $this->leido + 9, $cabeza['largo']);
            $this->leido += 9 + $cabeza['largo'];
            $this->procesar($cabeza['tipo'], $cabeza['banderas'], $cabeza['flujo'] & self::MAXIMA, $carga);
        }
        $this->entrada = $this->cerrando ? '' : substr($this->entrada, $this->leido);
        $this->leido = 0;
    }

    private function procesar(int $tipo, int $banderas, int $flujo, string $carga): void
    {
        if ($this->bloque !== null && ($tipo !== self::CONTINUATION || $flujo !== $this->bloque->id)) {
            throw new FalloH2(self::PROTOCOLO, 'trama por medio de un bloque de cabeceras');
        }
        if ($tipo === self::DATA || $tipo === self::HEADERS || $tipo === self::CONTINUATION) {
            $this->ociosa = $this->ahora;
        }
        match ($tipo) {
            self::DATA => $this->datos($banderas, $flujo, $carga),
            self::HEADERS => $this->cabeceras($banderas, $flujo, $carga),
            self::PRIORITY => $this->prioridad($flujo, $carga),
            self::RST_STREAM => $this->anulado($flujo, $carga),
            self::SETTINGS => $this->ajustes($banderas, $flujo, $carga),
            self::PUSH_PROMISE => throw new FalloH2(self::PROTOCOLO, 'PUSH_PROMISE de un cliente'),
            self::PING => $this->ping($banderas, $flujo, $carga),
            self::GOAWAY => $this->adios($flujo),
            self::WINDOW_UPDATE => $this->credito($flujo, $carga),
            self::CONTINUATION => $this->continuacion($banderas, $flujo, $carga),
            default => $this->sinTrabajo(),
        };
    }

    private function sinTrabajo(): void
    {
        if (++$this->control > self::CONTROL) {
            throw new FalloH2(self::CALMA, 'demasiadas tramas de control sin abrir un flujo');
        }
    }

    private function vacia(): void
    {
        if (++$this->vacias > self::VACIAS) {
            throw new FalloH2(self::CALMA, 'demasiadas tramas vacías');
        }
    }

    private function ajustes(int $banderas, int $flujo, string $carga): void
    {
        if ($flujo !== 0) {
            throw new FalloH2(self::PROTOCOLO, 'SETTINGS sobre un flujo');
        }
        if ($banderas & self::ACK) {
            if ($carga !== '') {
                throw new FalloH2(self::TAMANO, 'SETTINGS con ACK y carga');
            }
            return;
        }
        if (strlen($carga) % 6 !== 0) {
            throw new FalloH2(self::TAMANO, 'SETTINGS que no es múltiplo de seis');
        }
        $this->sinTrabajo();
        $this->aplicar($carga);
        $this->poner(self::trama(self::SETTINGS, self::ACK, 0));
    }

    private static function valores(string $carga): array
    {
        $valores = [];
        foreach (str_split($carga, 6) as $par) {
            ['id' => $id, 'valor' => $valor] = unpack('nid/Nvalor', $par);
            $valores[$id] = match (true) {
                $id === 2 && $valor > 1 => throw new FalloH2(self::PROTOCOLO, 'ENABLE_PUSH que no es 0 ni 1'),
                $id === 4 && $valor > self::MAXIMA => throw new FalloH2(self::CONTROL_DE_FLUJO, 'ventana inicial imposible'),
                $id === 5 && ($valor < self::TRAMA || $valor > 0xffffff) => throw new FalloH2(self::PROTOCOLO, 'MAX_FRAME_SIZE fuera de rango'),
                default => $valor,
            };
        }
        return $valores;
    }

    private function aplicar(string $carga): void
    {
        $valores = self::valores($carga);
        if (isset($valores[4])) {
            $delta = $valores[4] - $this->inicial;
            foreach ($this->flujos as $flujo) {
                if ($flujo->ventana + $delta > self::MAXIMA) {
                    throw new FalloH2(self::CONTROL_DE_FLUJO, 'la ventana inicial desborda la de un flujo');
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
            throw new FalloH2(self::PROTOCOLO, 'PING sobre un flujo');
        }
        if (strlen($carga) !== 8) {
            throw new FalloH2(self::TAMANO, 'PING que no mide ocho');
        }
        if ($banderas & self::ACK) {
            return;
        }
        $this->sinTrabajo();
        $this->poner(self::trama(self::PING, self::ACK, 0, $carga));
    }

    private function adios(int $flujo): void
    {
        if ($flujo !== 0) {
            throw new FalloH2(self::PROTOCOLO, 'GOAWAY sobre un flujo');
        }
    }

    private function credito(int $id, string $carga): void
    {
        if (strlen($carga) !== 4) {
            throw new FalloH2(self::TAMANO, 'WINDOW_UPDATE que no mide cuatro');
        }
        $incremento = unpack('N', $carga)[1] & self::MAXIMA;
        if ($id === 0 && $incremento === 0) {
            throw new FalloH2(self::PROTOCOLO, 'incremento cero sobre la conexión');
        }
        if ($id > $this->ultimo) {
            throw new FalloH2(self::PROTOCOLO, 'WINDOW_UPDATE sobre un flujo que no ha existido');
        }
        if (!$this->flujos) {
            $this->sinTrabajo();
        }
        if ($id === 0) {
            if ($this->ventana + $incremento > self::MAXIMA) {
                throw new FalloH2(self::CONTROL_DE_FLUJO, 'la ventana de la conexión pasa de 2^31-1');
            }
            $this->ventana += $incremento;
            return;
        }
        if ($incremento === 0) {
            $this->cortar($id, self::PROTOCOLO);
            return;
        }
        $flujo = $this->flujos[$id] ?? null;
        if ($flujo === null) {
            return;
        }
        if ($flujo->ventana + $incremento > self::MAXIMA) {
            $this->cortar($id, self::CONTROL_DE_FLUJO);
            return;
        }
        $flujo->ventana += $incremento;
    }

    private function prioridad(int $id, string $carga): void
    {
        if ($id === 0) {
            throw new FalloH2(self::PROTOCOLO, 'PRIORITY sobre la conexión');
        }
        if (strlen($carga) !== 5) {
            throw new FalloH2(self::TAMANO, 'PRIORITY que no mide cinco');
        }
        $this->sinTrabajo();
        if ((unpack('N', $carga)[1] & self::MAXIMA) === $id) {
            $this->cortar($id, self::PROTOCOLO);
        }
    }

    private function anulado(int $id, string $carga): void
    {
        if ($id === 0) {
            throw new FalloH2(self::PROTOCOLO, 'RST_STREAM sobre la conexión');
        }
        if (strlen($carga) !== 4) {
            throw new FalloH2(self::TAMANO, 'RST_STREAM que no mide cuatro');
        }
        if ($id > $this->ultimo) {
            throw new FalloH2(self::PROTOCOLO, 'RST_STREAM de un flujo que no ha existido');
        }
        if (isset($this->flujos[$id])) {
            $this->olvidar($id, false);
        }
        if (++$this->anulados > self::ANULADOS) {
            throw new FalloH2(self::CALMA, 'demasiados flujos anulados');
        }
    }

    private static function recortar(int $tipo, int $banderas, string $carga): string
    {
        $desde = $relleno = 0;
        $largo = strlen($carga);
        if ($banderas & self::RELLENO) {
            if ($largo === 0) {
                throw new FalloH2(self::PROTOCOLO, 'relleno declarado y carga vacía');
            }
            $relleno = ord($carga[0]);
            $desde = 1;
        }
        if ($tipo === self::HEADERS && ($banderas & self::PRIORIDAD)) {
            $desde += 5;
        }
        if ($desde + $relleno > $largo) {
            throw new FalloH2(self::PROTOCOLO, 'relleno mayor que la carga');
        }
        return substr($carga, $desde, $largo - $desde - $relleno);
    }

    private function cabeceras(int $banderas, int $id, string $carga): void
    {
        if ($id === 0) {
            throw new FalloH2(self::PROTOCOLO, 'HEADERS sobre el flujo 0');
        }
        if ($id % 2 === 0) {
            throw new FalloH2(self::PROTOCOLO, 'HEADERS sobre un flujo par: los pares son del servidor');
        }
        $fragmento = self::recortar(self::HEADERS, $banderas, $carga);
        $fin = ($banderas & self::FIN_FLUJO) !== 0;
        $flujo = $this->flujos[$id] ?? null;
        $trailers = $flujo !== null && !$flujo->remoto && $flujo->cabeceras;
        if ($trailers && !$fin) {
            throw new FalloH2(self::PROTOCOLO, 'segundo bloque de cabeceras sin fin de flujo');
        }
        if ($flujo?->remoto) {
            $flujo->malformado = 'cabeceras después del fin de flujo';
            $flujo->por = self::FLUJO_CERRADO;
        }
        $flujo ??= $this->abrir($id, $banderas, $carga);
        if ($fragmento === '' && !($banderas & self::FIN_CABECERAS)) {
            $this->vacia();
        }
        $bloque = new Bloque($id, $flujo, $fragmento, $fin, $trailers, $this->ahora + $this->servidor->plazoCabecera);
        if ($banderas & self::FIN_CABECERAS) {
            $this->terminar($bloque);
        } else {
            $this->bloque = $bloque;
        }
    }

    private function abrir(int $id, int $banderas, string $carga): Flujo
    {
        if (isset($this->cerrados[$id])) {
            if (!$this->cerrados[$id]) {
                throw new FalloH2(self::FLUJO_CERRADO, 'cabeceras sobre un flujo cerrado');
            }
            $flujo = new Flujo(0, 0);
            $flujo->malformado = 'cabeceras sobre un flujo que cortamos';
            $flujo->por = null;
            return $flujo;
        }
        if ($id <= $this->ultimo) {
            throw new FalloH2(self::PROTOCOLO, 'identificador de flujo que no avanza');
        }
        $flujo = new Flujo(self::VENTANA, $this->inicial);
        if (count($this->flujos) >= self::FLUJOS) {
            $flujo->malformado = 'tope de flujos';
            $flujo->por = self::RECHAZADO;
        } else {
            $this->control = 0;
        }
        if (($banderas & self::PRIORIDAD) && (unpack('N', substr($carga, ($banderas & self::RELLENO) ? 1 : 0, 4))[1] & self::MAXIMA) === $id) {
            $flujo->malformado = 'el flujo depende de sí mismo';
        }
        $this->ultimo = $id;
        return $this->flujos[$id] = $flujo;
    }

    private function continuacion(int $banderas, int $id, string $carga): void
    {
        if ($this->bloque === null) {
            throw new FalloH2(self::PROTOCOLO, 'CONTINUATION sin HEADERS delante');
        }
        $this->bloque->fragmento .= $carga;
        if (strlen($this->bloque->fragmento) > self::BLOQUE) {
            throw new FalloH2(self::CALMA, 'bloque de cabeceras sin fin');
        }
        if (!($banderas & self::FIN_CABECERAS)) {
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
        $declarado = self::validar($campos);
        if ($declarado === false) {
            $this->cortar($id, self::PROTOCOLO);
            return;
        }
        $flujo->cabeceras = true;
        $peso = array_sum(array_map(fn($c) => strlen($c[0]) + strlen($c[1]) + self::COSTE_CAMPO, $campos));
        if (!$this->cabe($peso)) {
            $this->cortar($id, self::RECHAZADO);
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
            if (!preg_match(self::NOMBRE, $nombre) || in_array($nombre, self::DE_CONEXION, true)) {
                $this->cortar($id, self::PROTOCOLO);
                return;
            }
        }
        $this->completo($id, $flujo);
    }

    private static function validar(array $campos): int|null|false
    {
        $pseudo = [];
        $normal = false;
        $largos = [];
        foreach ($campos as [$nombre, $valor]) {
            if (strpbrk($valor, "\0\r\n") !== false) {
                return false;
            }
            if (str_starts_with($nombre, ':')) {
                if ($normal || isset($pseudo[$nombre]) || !in_array($nombre, self::PSEUDO, true)) {
                    return false;
                }
                $pseudo[$nombre] = $valor;
                continue;
            }
            $normal = true;
            if (!preg_match(self::NOMBRE, $nombre) || in_array($nombre, self::DE_CONEXION, true)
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
        $largo = Http::longitud($largos);
        return $largo === null || strlen($largo) > 15 ? false : (int) $largo;
    }

    private function datos(int $banderas, int $id, string $carga): void
    {
        if ($id === 0) {
            throw new FalloH2(self::PROTOCOLO, 'DATA sobre el flujo 0');
        }
        $largo = strlen($carga);
        if ($largo > $this->recepcion) {
            throw new FalloH2(self::CONTROL_DE_FLUJO, 'el cliente se pasó de la ventana de la conexión');
        }
        $this->recepcion = $this->reponer(0, $this->recepcion - $largo);
        $fin = ($banderas & self::FIN_FLUJO) !== 0;
        $datos = self::recortar(self::DATA, $banderas, $carga);
        if ($largo === 0 && !$fin) {
            $this->vacia();
        }
        $flujo = $this->flujos[$id] ?? null;
        if ($flujo === null) {
            if ($id > $this->ultimo) {
                throw new FalloH2(self::PROTOCOLO, 'DATA sobre un flujo que no ha existido');
            }
            if (!($this->cerrados[$id] ?? false)) {
                $this->cortar($id, self::FLUJO_CERRADO);
            }
            return;
        }
        if ($flujo->remoto) {
            $this->cortar($id, self::FLUJO_CERRADO);
            return;
        }
        $this->acumular($id, $flujo, $largo, $datos, $fin);
    }

    private function acumular(int $id, Flujo $flujo, int $largo, string $datos, bool $fin): void
    {
        if ($largo > $flujo->entrada) {
            throw new FalloH2(self::CONTROL_DE_FLUJO, 'el cliente se pasó de la ventana del flujo');
        }
        $flujo->entrada -= $largo;
        $total = strlen($flujo->cuerpo) + strlen($datos);
        if ($flujo->declarado !== null && $total > $flujo->declarado) {
            $this->cortar($id, self::PROTOCOLO);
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
        if ($ventana >= self::VENTANA / 2) {
            return $ventana;
        }
        $this->poner(self::trama(self::WINDOW_UPDATE, 0, $id, pack('N', self::VENTANA - $ventana)));
        return self::VENTANA;
    }

    private function completo(int $id, Flujo $flujo): void
    {
        $flujo->remoto = true;
        $flujo->limite = INF;
        if ($flujo->declarado !== null && strlen($flujo->cuerpo) !== $flujo->declarado) {
            $this->cortar($id, self::PROTOCOLO);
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
            Http::token($verbo);
            [$camino, $consulta] = Http::destino($verbo, $pseudo[':path']);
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
        } else {
            [$respuesta, $cuerpo] = $this->contestar($peticion, $inicio);
            if ($peticion->canal instanceof Eventos && $peticion->canal->propia($respuesta)) {
                $this->cabezas($id, self::campos($respuesta, false), false);
                $this->abrirEventos($id, $peticion->canal);
                return;
            }
        }
        $retenido = en_memoria($cuerpo);
        if ($retenido > 0 && $this->retenido > 0 && $this->retenido + $retenido > $this->servidor->respuestasEnVuelo) {
            throw new FalloH2(self::CALMA, 'las respuestas en vuelo pasan del presupuesto de la conexión');
        }
        $this->cabezas($id, self::campos($respuesta), $cuerpo === '');
        if ($cuerpo === '') {
            $this->olvidar($id, false);
            return;
        }
        $flujo = $this->flujos[$id];
        $flujo->respuesta = $cuerpo;
        $flujo->debe = min(largo($cuerpo), $this->tramaDeDatos());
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
            $this->cancelar($id, self::CANCELADO);
        } else {
            $this->retenido += strlen($octetos) - $flujo->desde;
            $flujo->respuesta = substr($flujo->respuesta, $flujo->desde) . $octetos;
            $flujo->desde = 0;
        }
        if ($resta === 0 && isset($this->flujos[$id])) {
            $flujo->debe = min(strlen($flujo->respuesta), $this->maxTrama);
            $flujo->limite = $this->ahora + $this->servidor->espera;
        }
        $this->repartir();
        $this->cuadrar();
        return isset($this->flujos[$id]);
    }

    private static function campos(Respuesta $respuesta, bool $largo = true): array
    {
        $campos = [[':status', (string) $respuesta->estado]];
        foreach ($respuesta->campos($largo) as [$nombre, $valor]) {
            $nombre = strtolower($nombre);
            if (!in_array($nombre, self::DE_CONEXION, true)) {
                $campos[] = [$nombre, $valor];
            }
        }
        return $campos;
    }

    private function cabezas(int $id, array $campos, bool $fin): void
    {
        $trozos = str_split(Hpack::codificar($campos), $this->maxTrama);
        $ultimo = count($trozos) - 1;
        foreach ($trozos as $i => $trozo) {
            $banderas = ($i === 0 && $fin ? self::FIN_FLUJO : 0) | ($i === $ultimo ? self::FIN_CABECERAS : 0);
            $this->poner(self::trama($i === 0 ? self::HEADERS : self::CONTINUATION, $banderas, $id, $trozo));
        }
    }

    private function rehusar(int $id, int $estado): void
    {
        $this->cabezas($id, self::campos($this->rechazada(new Rechazo($estado, ''), $this->flujos[$id]->inicio)), true);
        $this->cancelar($id, self::NINGUNO);
    }

    private function cortar(int $id, int $codigo): void
    {
        $this->cancelar($id, $codigo);
        if (++$this->cortes > self::CORTES) {
            throw new FalloH2(self::CALMA, 'demasiados flujos cortados');
        }
    }

    private function cancelar(int $id, int $codigo): void
    {
        $this->poner(self::trama(self::RST_STREAM, 0, $id, pack('N', $codigo)));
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
        if (count($this->cerrados) > self::RECUERDO) {
            unset($this->cerrados[array_key_first($this->cerrados)]);
        }
    }

    private function tramaDeDatos(): int
    {
        return min($this->maxTrama, Tramo::TROZO);
    }

    private function repartir(): void
    {
        while (!$this->cerrando && strlen($this->salida) < self::LLENO && $this->ventana > 0) {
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
                    $this->cancelar($id, self::INTERNO);
                    continue;
                }
                $this->poner(self::trama(self::DATA, $fin ? self::FIN_FLUJO : 0, $id, $datos));
                $flujo->desde += $n;
                $flujo->ventana -= $n;
                $this->ventana -= $n;
                $movido = true;
                if ($fin) {
                    $this->olvidar($id, false);
                } elseif ($n === $resta) {
                    $flujo->limite = INF;
                } elseif (($flujo->debe -= $n) <= 0) {
                    $flujo->debe = min($resta - $n, $this->tramaDeDatos());
                    $flujo->limite = $this->ahora + $this->servidor->espera;
                }
                if (strlen($this->salida) >= self::LLENO || $this->ventana <= 0) {
                    break;
                }
            }
            if (!$movido) {
                break;
            }
        }
    }
}
