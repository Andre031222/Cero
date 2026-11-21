<?php

use Cero\Acceso;
use Cero\Conexion;
use Cero\Hpack;
use Cero\Http2;
use Cero\Metricas;
use Cero\Peticion;
use Cero\Respuesta;
use Cero\Servidor;
use Cero\Socket;

function eco(): Servidor
{
    $eco = fn(Peticion $p) => new Respuesta(200, [], $p->cuerpo);
    return Servidor::vacio()->get('/', fn() => 'ok')->get('/eco', $eco)->post('/eco', $eco);
}

function conversar(string|array $trozos, ?Servidor $servidor = null): array
{
    $c = new Conexion($servidor ?? eco(), 0.0);
    $salida = '';
    foreach ((array) $trozos as $trozo) {
        $c->recibir($trozo, 0.0);
        $salida .= vaciar($c, 0.0);
    }
    return [$salida, $c];
}

function estado(string|array $trozos, ?Servidor $servidor = null): int
{
    [$salida] = conversar($trozos, $servidor);
    return preg_match('/^HTTP\/1\.1 (\d{3}) /', $salida, $m) ? (int) $m[1] : 0;
}

function estados(string $salida): array
{
    preg_match_all('/HTTP\/1\.1 (\d{3}) /', $salida, $m);
    return array_map('intval', $m[1]);
}

const FIN = Http2::FIN_FLUJO | Http2::FIN_CABECERAS;

function servidor_h2(): Servidor
{
    $eco = fn(Peticion $p) => new Respuesta(200, [], $p->cuerpo);
    return Servidor::vacio()
        ->registro(fn() => null)
        ->get('/', fn() => 'ok')
        ->get('/eco', $eco)
        ->post('/eco', $eco)
        ->get('/grande', fn() => str_repeat('x', 1 << 20))
        ->get('/capas', fn() => new Respuesta(200, [['X-Capa', 'Sí'], ['Keep-Alive', 'timeout=5'], ['Upgrade', 'h2c'], ['Content-Length', '99']], 'hola'))
        ->get('/enorme', fn() => new Respuesta(200, [['x-grande', str_repeat('v', 20000)]], 'ok'))
        ->get('/cabeceras', fn(Peticion $p) => Respuesta::json(['host' => $p->cabecera('host'), 'cookie' => $p->cabecera('cookie'), 'version' => $p->version, 'consulta' => $p->consulta]));
}

final class Par
{
    public Http2 $h;
    public float $ahora = 0.0;
    public array $vistas = [];
    private string $resto = '';
    private Hpack $hpack;

    public function __construct(?Servidor $servidor = null, string $ajustes = '', ?string $cliente = null)
    {
        $c = new Conexion($servidor ?? servidor_h2(), 0.0);
        $c->cliente = $cliente;
        $c->recibir(Http2::PREAMBULO . Http2::trama(Http2::SETTINGS, 0, 0, $ajustes), 0.0);
        cierto($c->relevo !== null, 'el preámbulo releva la conexión a HTTP/2');
        $this->h = $c->relevo;
        $this->hpack = new Hpack(4096, 1 << 30);
        $primeras = $this->leer();
        igual(Http2::SETTINGS, $primeras[0]['tipo'] ?? null, 'la primera trama es SETTINGS');
        $this->mandar(Http2::trama(Http2::SETTINGS, Http2::ACK, 0));
    }

    public function mandar(string $octetos): array
    {
        $this->h->recibir($octetos, $this->ahora);
        return $this->leer();
    }

    public function esperar(float $segundos): array
    {
        $this->ahora += $segundos;
        $this->h->vencida($this->ahora);
        return $this->leer();
    }

    public function leer(): array
    {
        $this->resto .= vaciar($this->h, $this->ahora);
        $nuevas = desarmar($this->resto);
        array_push($this->vistas, ...$nuevas);
        return $nuevas;
    }

    public function respuesta(int $flujo): array
    {
        $bloque = '';
        $cuerpo = '';
        $fin = false;
        $campos = [];
        foreach ($this->vistas as $t) {
            if ($t['flujo'] !== $flujo) {
                continue;
            }
            if ($t['tipo'] === Http2::HEADERS || $t['tipo'] === Http2::CONTINUATION) {
                $bloque .= $t['carga'];
                if ($t['banderas'] & Http2::FIN_CABECERAS) {
                    $campos = $this->hpack->decodificar($bloque);
                    $bloque = '';
                }
            }
            if ($t['tipo'] === Http2::DATA) {
                $cuerpo .= $t['carga'];
            }
            $fin = $fin || ($t['tipo'] !== Http2::CONTINUATION && $t['tipo'] !== Http2::RST_STREAM && ($t['banderas'] & Http2::FIN_FLUJO));
        }
        $mapa = [];
        foreach ($campos as [$n, $v]) {
            $mapa[$n] = $v;
        }
        return ['estado' => (int) ($mapa[':status'] ?? 0), 'campos' => $mapa, 'lista' => $campos, 'cuerpo' => $cuerpo, 'fin' => $fin];
    }

    public function viva(): bool
    {
        $respuesta = $this->mandar(Http2::trama(Http2::PING, 0, 0, 'vivavida'));
        return !$this->h->cerrando && array_filter($respuesta, fn($t) => $t['tipo'] === Http2::PING && $t['carga'] === 'vivavida') !== [];
    }
}

function desarmar(string &$octetos): array
{
    $tramas = [];
    while (strlen($octetos) >= 9) {
        $c = unpack('Nlargo/Ctipo/Cbanderas/Nflujo', "\0" . substr($octetos, 0, 9));
        if (strlen($octetos) < 9 + $c['largo']) {
            break;
        }
        $tramas[] = ['tipo' => $c['tipo'], 'banderas' => $c['banderas'], 'flujo' => $c['flujo'] & 0x7fffffff, 'carga' => substr($octetos, 9, $c['largo'])];
        $octetos = substr($octetos, 9 + $c['largo']);
    }
    return $tramas;
}

function bloque(string $camino = '/', string $verbo = 'GET', array $extra = [], ?array $pseudo = null): string
{
    $pseudo ??= [[':method', $verbo], [':scheme', 'http'], [':path', $camino], [':authority', 'x']];
    return Hpack::codificar([...$pseudo, ...$extra]);
}

function cab(int $flujo, string $bloque, int $banderas = FIN): string
{
    return Http2::trama(Http2::HEADERS, $banderas, $flujo, $bloque);
}

function datos(int $flujo, string $carga, bool $fin = false): string
{
    return Http2::trama(Http2::DATA, $fin ? Http2::FIN_FLUJO : 0, $flujo, $carga);
}

function ventana(int $flujo, int $cuanto): string
{
    return Http2::trama(Http2::WINDOW_UPDATE, 0, $flujo, pack('N', $cuanto));
}

function ajuste(int $id, int $valor): string
{
    return pack('nN', $id, $valor);
}

function adios(array $tramas): ?int
{
    foreach ($tramas as $t) {
        if ($t['tipo'] === Http2::GOAWAY) {
            return unpack('N', substr($t['carga'], 4, 4))[1];
        }
    }
    return null;
}

function corte(array $tramas, int $flujo): ?int
{
    foreach ($tramas as $t) {
        if ($t['tipo'] === Http2::RST_STREAM && $t['flujo'] === $flujo) {
            return unpack('N', $t['carga'])[1];
        }
    }
    return null;
}

function cuantos(array $tramas, int $tipo, ?int $flujo = null): int
{
    return count(array_filter($tramas, fn($t) => $t['tipo'] === $tipo && ($flujo === null || $t['flujo'] === $flujo)));
}

function rompe(string $octetos, int $codigo, string $que, ?Par $par = null): void
{
    $par ??= new Par();
    igual($codigo, adios($par->mandar($octetos)), $que);
    cierto($par->h->cerrando, "$que: la conexión se cierra");
}

function corta(string $octetos, int $flujo, int $codigo, string $que, ?Par $par = null): Par
{
    $par ??= new Par();
    $vistas = $par->mandar($octetos);
    igual(null, adios($vistas), "$que: no rompe la conexión");
    igual($codigo, corte($vistas, $flujo), $que);
    cierto($par->viva(), "$que: la conexión sigue");
    return $par;
}

function carpeta_de_estaticos(): string
{
    static $carpeta = null;
    if ($carpeta !== null) {
        return $carpeta;
    }
    $base = sys_get_temp_dir() . '/cero-estaticos-' . getmypid();
    $carpeta = "$base/sitio";
    @mkdir("$carpeta/sub", 0777, true);
    @mkdir("$base/fuera", 0777, true);
    file_put_contents("$carpeta/index.html", '<h1>inicio</h1>');
    file_put_contents("$carpeta/sub/index.html", '<h1>sub</h1>');
    file_put_contents("$carpeta/app.3f9a1c2b.js", 'console.log(1)');
    file_put_contents("$carpeta/estilo.css", 'body{}');
    file_put_contents("$carpeta/diez.txt", '0123456789');
    file_put_contents("$carpeta/vacio.txt", '');
    file_put_contents("$carpeta/a..b.txt", 'puntos');
    file_put_contents("$carpeta/.env", 'CLAVE=secreta');
    file_put_contents("$carpeta/grande.bin", str_repeat(implode('', array_map('chr', range(0, 255))), 3 << 12));
    file_put_contents("$carpeta/largo.css", str_repeat('a{color:red}', 500));
    file_put_contents("$carpeta/noleer.bin", str_repeat('n', 2 << 20));
    chmod("$carpeta/noleer.bin", 0);
    posix_mkfifo("$carpeta/tubo.txt", 0644);
    file_put_contents("$base/fuera/secreto.txt", 'SECRETO');
    file_put_contents("$base/sitio-secreto.txt", 'SECRETO');
    @symlink("$base/fuera", "$carpeta/enlace");
    @symlink("$base/fuera/secreto.txt", "$carpeta/secreto.txt");
    @symlink("$carpeta/diez.txt", "$carpeta/dentro.txt");
    @symlink("$carpeta/.env", "$carpeta/pista.txt");
    register_shutdown_function(fn() => exec('rm -rf ' . escapeshellarg($base)));
    return $carpeta;
}

const CLAVE_WS = 'dGhlIHNhbXBsZSBub25jZQ==';

function ws_pedido(array $extra = [], string $camino = '/ws'): string
{
    $lineas = ["GET $camino HTTP/1.1", 'Host: x', 'Upgrade: websocket', 'Connection: Upgrade', 'Sec-WebSocket-Key: ' . CLAVE_WS, 'Sec-WebSocket-Version: 13', ...$extra];
    return implode("\r\n", $lineas) . "\r\n\r\n";
}

function ws_marco(int $codigo, string $carga = '', bool $fin = true, string $mascara = "\x12\x34\x56\x78"): string
{
    $n = strlen($carga);
    $largo = $n < 126 ? chr(0x80 | $n) : ($n < 65536 ? chr(0x80 | 126) . pack('n', $n) : chr(0x80 | 127) . pack('J', $n));
    return chr(($fin ? 0x80 : 0) | $codigo) . $largo . $mascara . ($carga ^ str_repeat($mascara, ($n >> 2) + 1));
}

function ws_desarmar(string &$octetos): array
{
    $marcos = [];
    while (strlen($octetos) >= 2) {
        $n = ord($octetos[1]) & 0x7f;
        $desde = [126 => 4, 127 => 10][$n] ?? 2;
        if (strlen($octetos) < $desde) {
            break;
        }
        $n = match ($desde) {
            4 => unpack('n', $octetos, 2)[1],
            10 => unpack('J', $octetos, 2)[1],
            default => $n,
        };
        if (strlen($octetos) < $desde + $n) {
            break;
        }
        $marcos[] = ['codigo' => ord($octetos[0]) & 0x0f, 'fin' => (ord($octetos[0]) & 0x80) !== 0, 'carga' => substr($octetos, $desde, $n)];
        $octetos = substr($octetos, $desde + $n);
    }
    return $marcos;
}

function cierre_de(array $marcos): ?int
{
    foreach ($marcos as $m) {
        if ($m['codigo'] === Socket::CIERRE) {
            return strlen($m['carga']) >= 2 ? unpack('n', $m['carga'])[1] : 0;
        }
    }
    return null;
}

function ws_cliente(int $puerto, string $camino = '/ws', $s = null)
{
    $s ??= conectar($puerto);
    fwrite($s, ws_pedido([], $camino));
    $cabeza = '';
    while (!str_contains($cabeza, "\r\n\r\n") && ($linea = fgets($s)) !== false) {
        $cabeza .= $linea;
    }
    cierto(str_starts_with($cabeza, 'HTTP/1.1 101'), $cabeza);
    return $s;
}

function ws_leer($s, int $cuantos = 1): array
{
    $resto = '';
    $marcos = [];
    $limite = microtime(true) + 5;
    while (count($marcos) < $cuantos && microtime(true) < $limite && !feof($s)) {
        $resto .= fread($s, 65536);
        array_push($marcos, ...ws_desarmar($resto));
    }
    return $marcos;
}

function latir(Servidor $servidor, float $ahora): void
{
    (fn() => $this->latir($ahora))->call($servidor);
}
