<?php

use Cero\Conexion;
use Cero\Http2;
use Cero\Peticion;
use Cero\Respuesta;
use Cero\Servidor;
use Cero\Socket;

use function Cero\reloj;

function ws_eco(mixed ...$ajustes): Servidor
{
    return callado()->get('/', fn() => 'ok')->websocket('/ws', fn(Socket $s) => $s->alMensaje(fn(string $m, bool $b) => $s->enviar($m, $b)), ...$ajustes);
}

final class Ws
{
    public Socket $s;
    public string $cabeza;
    public float $ahora = 0.0;
    private string $resto;

    public function __construct(?Servidor $servidor = null, string $despues = '')
    {
        $c = new Conexion($servidor ?? ws_eco(), 0.0);
        $c->recibir(ws_pedido() . $despues, 0.0);
        cierto($c->relevo instanceof Socket, 'el apretón releva la conexión');
        $this->s = $c->relevo;
        $salida = vaciar($this->s);
        $fin = strpos($salida, "\r\n\r\n") + 4;
        $this->cabeza = substr($salida, 0, $fin);
        $this->resto = substr($salida, $fin);
    }

    public function mandar(string $octetos): array
    {
        $this->s->recibir($octetos, $this->ahora);
        return $this->leer();
    }

    public function leer(): array
    {
        $this->resto .= vaciar($this->s, $this->ahora);
        return ws_desarmar($this->resto);
    }
}

function prueba_ws_el_apreton_responde_101_con_la_clave_firmada(): void
{
    $w = new Ws();
    cierto(str_starts_with($w->cabeza, "HTTP/1.1 101 Switching Protocols\r\n"), $w->cabeza);
    cierto(str_contains($w->cabeza, "\r\nUpgrade: websocket\r\n") && str_contains($w->cabeza, "\r\nConnection: Upgrade\r\n"), 'confirma el cambio');
    cierto(str_contains($w->cabeza, "\r\nSec-WebSocket-Accept: s3pPLMBiTxaQ9kYGzzhZRbK+xOo=\r\n"), 'la clave firmada del RFC 6455');
    cierto(!str_contains($w->cabeza, 'Content-Length'), 'un 101 no lleva Content-Length');
    cierto($w->s->abierto(), 'el socket queda abierto');
}

function ws_estado(string $peticion, ?Servidor $servidor = null): string
{
    $c = new Conexion($servidor ?? ws_eco(), 0.0);
    $c->recibir($peticion, 0.0);
    return substr(vaciar($c->relevo ?? $c), 9, 3);
}

function prueba_ws_un_apreton_incompleto_se_rechaza(): void
{
    $pedido = ws_pedido();
    igual('400', ws_estado(str_replace("Upgrade: websocket\r\n", '', $pedido)), 'sin Upgrade');
    igual('400', ws_estado(str_replace('Connection: Upgrade', 'Connection: keep-alive', $pedido)), 'sin upgrade en Connection');
    igual('101', ws_estado(str_replace('Connection: Upgrade', 'Connection: keep-alive, Upgrade', $pedido)), 'upgrade como una ficha más');
    igual('400', ws_estado(preg_replace('/Sec-WebSocket-(Key|Version)[^\r]*\r\n/', '', $pedido)), 'sin clave');
    igual('426', ws_estado(str_replace('Version: 13', 'Version: 8', $pedido)), 'otra versión');
    cierto(str_contains(hablarle(ws_eco(), str_replace('Version: 13', 'Version: 8', $pedido)), "Sec-WebSocket-Version: 13\r\n"), 'y dice cuál admite');
    igual('400', ws_estado(str_replace(CLAVE_WS, 'abc', $pedido)), 'una clave que no son 16 octetos');
    igual('400', ws_estado(ws_pedido(['Sec-WebSocket-Key: ' . CLAVE_WS])), 'dos claves');
    igual('400', ws_estado(str_replace('HTTP/1.1', 'HTTP/1.0', $pedido)), 'HTTP/1.0');
    igual('405', ws_estado(str_replace('GET', 'POST', $pedido)), 'otro método');
    igual('400', ws_estado("GET /ws HTTP/1.1\r\nHost: x\r\n\r\n"), 'una petición normal a la ruta');
    $par = new Par(ws_eco());
    $par->mandar(cab(1, bloque('/ws')));
    igual(400, $par->respuesta(1)['estado'], 'por HTTP/2 no hay WebSocket');
}

function prueba_ws_origen(): void
{
    $con = fn(?string $origen, ?Servidor $s = null) => ws_estado(ws_pedido($origen === null ? [] : ["Origin: $origen"]), $s);
    igual('403', $con('https://mala.pe'), 'un origen ajeno');
    $rechazo = hablarle(ws_eco(), ws_pedido(['Origin: https://mala.pe']));
    cierto(!str_contains($rechazo, 'mala.pe'), "el rechazo no devuelve el origen: $rechazo");
    igual('403', $con('https://x'), 'el mismo host con otro esquema');
    igual('403', $con('ws://x'), 'un esquema que no es el de la página');
    igual('403', $con('foo//x'), 'un origen sin forma de origen');
    igual('403', $con('http://x/'), 'un origen con camino');
    $seguro = function (string $origen) {
        $c = new Conexion(ws_eco(), 0.0);
        $c->segura = true;
        $c->recibir(ws_pedido(["Origin: $origen"]), 0.0);
        return substr(vaciar($c->relevo ?? $c), 9, 3);
    };
    igual('101', $seguro('https://x'), 'por TLS el origen es https');
    igual('403', $seguro('http://x'), 'y no http');
    igual('403', $con('http://x:9999'), 'otro puerto del mismo host');
    igual('101', $con('http://x'), 'el mismo origen');
    igual('101', $con(null), 'sin Origin');
    igual('101', $con(''), 'Origin vacío');
    igual('403', $con('null'), 'el origen «null»');
    igual('101', $con('http://X'), 'las mayúsculas del host no importan');
    $declarado = ws_eco(origenes: ['https://panel.ginit.dev']);
    igual('101', $con('https://panel.ginit.dev', $declarado), 'un origen declarado');
    igual('403', $con('https://panel.ginit.dev.mala.pe', $declarado), 'uno parecido');
    igual('101', $con('http://x', $declarado), 'y el mismo origen sigue entrando');
    $propio = ws_eco(origenes: fn(?string $origen, Peticion $p) => $origen === 'app://uno');
    igual('101', $con('app://uno', $propio), 'una regla propia');
    igual('403', $con('http://x', $propio), 'que manda sobre la de siempre');
}

function prueba_ws_eco_de_texto_y_binario(): void
{
    $w = new Ws();
    igual([['codigo' => 1, 'fin' => true, 'carga' => 'hola']], $w->mandar(ws_marco(Socket::TEXTO, 'hola')));
    $acentos = 'ñandú · 中文 · 🜏';
    igual($acentos, $w->mandar(ws_marco(Socket::TEXTO, $acentos))[0]['carga'], 'el UTF-8 va y vuelve entero');
    igual([['codigo' => 2, 'fin' => true, 'carga' => "\x00\xff"]], $w->mandar(ws_marco(Socket::BINARIO, "\x00\xff")), 'binario');
    $grande = str_repeat('a', 70000);
    igual($grande, $w->mandar(ws_marco(Socket::TEXTO, $grande))[0]['carga'], 'con longitud de 64 bits');
    $partido = ws_marco(Socket::TEXTO, 'uno') . ws_marco(Socket::TEXTO, 'dos');
    $w->mandar(substr($partido, 0, 5));
    igual(['uno', 'dos'], array_column($w->mandar(substr($partido, 5)), 'carga'), 'marcos partidos y pegados entre lecturas');
}

function prueba_ws_mensaje_fragmentado_con_un_ping_en_medio(): void
{
    $w = new Ws();
    $marcos = $w->mandar(ws_marco(Socket::TEXTO, 'uno ', false) . ws_marco(Socket::PING, 'late') . ws_marco(0, 'dos ', false) . ws_marco(0, 'tres'));
    igual([[Socket::PONG, 'late'], [Socket::TEXTO, 'uno dos tres']], array_map(fn($m) => [$m['codigo'], $m['carga']], $marcos));
}

function prueba_ws_cierre_ordenado(): void
{
    $vistos = [];
    $servidor = callado()->websocket('/ws', function (Socket $s) use (&$vistos) {
        $s->alCerrar(function (int $codigo, string $motivo) use (&$vistos) {
            $vistos[] = [$codigo, $motivo];
        });
    });
    $w = new Ws($servidor);
    $marcos = $w->mandar(ws_marco(Socket::CIERRE, pack('n', 1000) . 'adiós'));
    igual(1000, cierre_de($marcos), 'el servidor devuelve el cierre');
    igual([[1000, 'adiós']], $vistos, 'y avisa con el motivo del cliente');
    cierto($w->s->cerrando && !$w->s->abierto(), 'y deja de mandar');
    igual(false, $w->s->enviar('tarde'), 'lo que se manda después no sale');
    $w = new Ws($servidor);
    $marcos = $w->mandar(ws_marco(Socket::CIERRE));
    igual('', $marcos[0]['carga'] ?? null, 'un cierre sin código se devuelve sin código');
    igual([1005, ''], end($vistos), 'y la aplicación ve 1005');
}

function prueba_ws_cerrar_desde_la_aplicacion(): void
{
    $w = new Ws();
    $w->s->cerrar(4000, 'adiós');
    $marcos = $w->leer();
    igual(pack('n', 4000) . 'adiós', $marcos[0]['carga'], 'el cierre lleva código y motivo');
    cierto($w->s->cerrando, 'la conexión se cierra después de mandarlo');
    lanza(InvalidArgumentException::class, fn() => (new Ws())->s->cerrar(1005), '1005 no se manda');
    lanza(InvalidArgumentException::class, fn() => (new Ws())->s->cerrar(1000, str_repeat('a', 124)), 'un motivo de más de 123 octetos');
    lanza(InvalidArgumentException::class, fn() => (new Ws())->s->enviar("\xff"), 'un texto que no es UTF-8');
    lanza(InvalidArgumentException::class, fn() => (new Ws())->s->ping(str_repeat('a', 126)), 'un ping de más de 125');
}

function prueba_ws_errores_de_protocolo_cierran_con_1002(): void
{
    $mascara = "\x00\x00\x00\x00";
    $casos = [
        'sin máscara' => "\x81\x05hello",
        'bits reservados' => chr(0xc1) . substr(ws_marco(Socket::TEXTO, 'a'), 1),
        'código desconocido' => ws_marco(3, 'a'),
        'control desconocido' => ws_marco(0xb, 'a'),
        'control fragmentado' => ws_marco(Socket::PING, 'a', false),
        'control de 126' => ws_marco(Socket::PING, str_repeat('a', 126)),
        'continuación sin mensaje' => ws_marco(0, 'a'),
        'mensaje nuevo a medias' => ws_marco(Socket::TEXTO, 'a', false) . ws_marco(Socket::TEXTO, 'b'),
        'binario a medias' => ws_marco(Socket::BINARIO, 'a', false) . ws_marco(Socket::TEXTO, 'b'),
        '16 bits para 5' => "\x81" . chr(0x80 | 126) . pack('n', 5) . $mascara . 'hola!',
        '64 bits para 5' => "\x81" . chr(0x80 | 127) . pack('J', 5) . $mascara . 'hola!',
        'cierre de un octeto' => ws_marco(Socket::CIERRE, "\x03"),
    ];
    foreach ([0, 999, 1004, 1005, 1006, 1015, 1016, 1100, 2000, 2999, 5000, 65535] as $codigo) {
        $casos["cierre con $codigo"] = ws_marco(Socket::CIERRE, pack('n', $codigo));
    }
    foreach ($casos as $que => $octetos) {
        $recibidos = [];
        $w = new Ws(callado()->websocket('/ws', function (Socket $s) use (&$recibidos) {
            $s->alMensaje(function ($m) use (&$recibidos) {
                $recibidos[] = $m;
            });
        }));
        igual(1002, cierre_de($w->mandar($octetos)), $que);
        cierto($w->s->cerrando, "$que: se cierra");
        igual(0, $w->s->ocupado(), "$que: y no guarda nada de lo que llega");
    }
}

function prueba_ws_los_codigos_de_cierre_validos_se_devuelven(): void
{
    foreach ([1000, 1001, 1002, 1003, 1007, 1008, 1009, 1010, 1011, 3000, 3999, 4000, 4999] as $codigo) {
        igual($codigo, cierre_de((new Ws())->mandar(ws_marco(Socket::CIERRE, pack('n', $codigo)))), "$codigo");
    }
    igual(1007, cierre_de((new Ws())->mandar(ws_marco(Socket::CIERRE, pack('n', 1000) . "\xff"))), 'un motivo que no es UTF-8');
}

function prueba_ws_texto_mal_formado_cierra_con_1007(): void
{
    $recibidos = [];
    $servidor = callado()->websocket('/ws', function (Socket $s) use (&$recibidos) {
        $s->alMensaje(function ($m) use (&$recibidos) {
            $recibidos[] = $m;
        });
    });
    foreach (["\xc3\x28", "\xa0\xa1", "\xe2\x28\xa1", "\xf0\x28\x8c\x28", "\xff", "\xc3", "\xed\xa0\x80", "\xc0\xaf", "\xf4\x90\x80\x80"] as $roto) {
        igual(1007, cierre_de((new Ws($servidor))->mandar(ws_marco(Socket::TEXTO, $roto))), bin2hex($roto));
        igual(1007, cierre_de((new Ws($servidor))->mandar(ws_marco(Socket::TEXTO, 'a', false) . ws_marco(0, $roto))), bin2hex($roto) . ' en una continuación');
    }
    igual([], $recibidos, 'nada de eso llega a la aplicación');
    igual(['€'], array_column((new Ws())->mandar(ws_marco(Socket::TEXTO, "\xe2", false) . ws_marco(0, "\x82", false) . ws_marco(0, "\xac")), 'carga'), 'un carácter partido entre fragmentos');
    igual(1007, cierre_de((new Ws())->mandar(ws_marco(Socket::TEXTO, "a\xc3\x28", false))), 'se corta en el primer fragmento, sin esperar al último');
    foreach (["\xf4\x90", "\xed\xa0", "\xe0\x80", "\xc0", "\xf5"] as $comienzo) {
        igual(1007, cierre_de((new Ws())->mandar(ws_marco(Socket::TEXTO, "a$comienzo", false))), 'un comienzo imposible: ' . bin2hex($comienzo));
    }
    foreach (["\xf4\x8f", "\xed\x9f", "\xe0\xa0", "\xf0\x90\x80"] as $comienzo) {
        igual(null, cierre_de((new Ws())->mandar(ws_marco(Socket::TEXTO, "a$comienzo", false))), 'un comienzo posible: ' . bin2hex($comienzo));
    }
    igual("\xff", (new Ws())->mandar(ws_marco(Socket::BINARIO, "\xff"))[0]['carga'], 'el binario no se valida');
}

function prueba_ws_mensaje_demasiado_grande_cierra_con_1009(): void
{
    $w = new Ws();
    igual(1009, cierre_de($w->mandar("\x81\xff" . pack('J', 8 << 20))), 'se rechaza por la cabecera, sin esperar la carga');
    igual(0, $w->s->ocupado(), 'sin reservar memoria');
    $w = new Ws(ws_eco(maximo: 10));
    igual(1009, cierre_de($w->mandar(ws_marco(Socket::TEXTO, 'aaaaaa', false) . ws_marco(0, 'bbbbbb'))), 'los fragmentos suman');
    igual(['abcdefghij'], array_column((new Ws(ws_eco(maximo: 10)))->mandar(ws_marco(Socket::TEXTO, 'abcde', false) . ws_marco(0, 'fghij')), 'carga'), 'justo en el tope pasa');
    $servidor = ws_eco()->topes(memoria: 4096);
    igual(1013, cierre_de((new Ws($servidor))->mandar("\x82" . chr(0x80 | 126) . pack('n', 8000))), 'lo que no cabe en el presupuesto del proceso');
}

function prueba_ws_un_cliente_que_no_lee_se_cierra_al_pasar_el_tope(): void
{
    $cierres = [];
    $servidor = callado()->websocket('/ws', function (Socket $s) use (&$cierres) {
        $s->alMensaje(function () use ($s) {
            for ($i = 0; $i < 100 && $s->enviar(str_repeat('x', 100)); $i++) {
            }
        });
        $s->alCerrar(function (int $codigo) use (&$cierres) {
            $cierres[] = $codigo;
        });
    }, tope: 1000);
    $w = new Ws($servidor);
    $w->s->recibir(ws_marco(Socket::TEXTO, 'dame'), 0.0);
    cierto($w->s->ocupado() < 200, 'la cola se suelta: ' . $w->s->ocupado());
    igual([1008], $cierres, 'la aplicación se entera');
    $marcos = $w->leer();
    igual(1008, cierre_de($marcos), 'y al cliente le llega el cierre si llega a leer');
    igual(1, count($marcos), 'sin lo que no cupo');
}

function prueba_ws_difundir_a_muchos(): void
{
    $sala = [];
    $servidor = callado()->websocket('/ws', function (Socket $s) use (&$sala) {
        $sala[] = $s;
    });
    $todos = [new Ws($servidor), new Ws($servidor), new Ws($servidor)];
    $todos[2]->s->cerrar();
    $todos[2]->leer();
    igual(2, Socket::difundir($sala, 'hola'), 'llega a los abiertos');
    igual('hola', $todos[0]->leer()[0]['carga']);
    igual('hola', $todos[1]->leer()[0]['carga']);
    igual([], $todos[2]->leer(), 'y no al cerrado');
    lanza(InvalidArgumentException::class, fn() => Socket::difundir($sala, "\xc3"), 'texto que no es UTF-8');
    igual(2, Socket::difundir($sala, "\xc3", true), 'como binario sí');
}

function prueba_ws_inactividad_manda_ping_y_luego_cierra(): void
{
    $w = new Ws(ws_eco(inactividad: 5));
    cierto(!$w->s->vencida(4.0), 'antes del plazo no pasa nada');
    igual([], $w->leer());
    cierto(!$w->s->vencida(6.0), 'al plazo no se corta');
    igual(Socket::PING, $w->leer()[0]['codigo'] ?? null, 'se pregunta con un ping');
    $w->ahora = 7.0;
    $w->mandar(ws_marco(Socket::PONG));
    cierto(!$w->s->vencida(12.5), 'el pong renueva el plazo');
    igual(Socket::PING, $w->leer()[0]['codigo'] ?? null, 'y otro ping');
    cierto(!$w->s->vencida(18.0), 'si tampoco contesta');
    igual(1001, cierre_de($w->leer()), 'se cierra con 1001');
}

function prueba_ws_plazo_de_escritura(): void
{
    $w = new Ws();
    $w->s->enviar(str_repeat('x', 1000));
    cierto(!$w->s->vencida(reloj() + 1), 'dentro del plazo');
    cierto($w->s->vencida(reloj() + 31), 'un cliente que no lee se corta al pasar la espera');
}

function prueba_ws_un_fallo_de_la_aplicacion_cierra_con_1011(): void
{
    $w = new Ws(callado()->websocket('/ws', fn(Socket $s) => $s->alMensaje(fn() => throw new RuntimeException('roto'))));
    igual(1011, cierre_de($w->mandar(ws_marco(Socket::TEXTO, 'a'))), 'en un mensaje');
    $w = new Ws(callado()->websocket('/ws', fn() => throw new RuntimeException('roto')));
    igual(1011, cierre_de($w->leer()), 'al abrir');
}

function prueba_ws_marcos_pegados_al_apreton(): void
{
    $w = new Ws(null, ws_marco(Socket::TEXTO, 'pronto'));
    igual('pronto', $w->leer()[0]['carga'] ?? null, 'lo que llega con el apretón no se pierde');
}

function prueba_ws_la_cuenta_del_presupuesto_vuelve_a_cero(): void
{
    $cierres = [];
    $servidor = callado()->websocket('/ws', function (Socket $s) use (&$cierres) {
        $s->alCerrar(function (int $codigo) use (&$cierres) {
            $cierres[] = $codigo;
        });
    });
    $w = new Ws($servidor);
    $w->s->enviar(str_repeat('x', 5000));
    $w->s->recibir(substr(ws_marco(Socket::TEXTO, str_repeat('y', 3000)), 0, 2000), 0.0);
    cierto($servidor->enVuelo >= 7000, "lo que espera cuenta: {$servidor->enVuelo}");
    $w->s->soltar();
    igual(0, $servidor->enVuelo, 'al soltarlo no queda nada');
    igual([1006], $cierres, 'y la aplicación se entera de que se fue');
    $w = new Ws($servidor);
    $w->s->fin(0.0);
    igual([1006, 1006], $cierres, 'también si el cliente corta sin cerrar');
    cierto($w->s->terminada(), 'y la conexión termina');
}

function prueba_ws_un_middleware_que_corta_no_abre(): void
{
    $servidor = ws_eco()->usar(fn(Peticion $p, Closure $siguiente) => Respuesta::texto('no', 401));
    $c = new Conexion($servidor, 0.0);
    $c->recibir(ws_pedido(), 0.0);
    igual(null, $c->relevo, 'no hay relevo');
    cierto(str_starts_with(vaciar($c), 'HTTP/1.1 401'), 'responde lo que dijo el middleware');
}

function prueba_ws_un_101_sin_websocket_es_500(): void
{
    igual('500', ws_estado("GET /x HTTP/1.1\r\nHost: x\r\n\r\n", callado()->get('/x', fn() => new Respuesta(101))));
    $par = new Par(callado()->get('/x', fn() => new Respuesta(101)));
    $par->mandar(cab(1, bloque('/x')));
    igual(500, $par->respuesta(1)['estado'], 'tampoco por HTTP/2');
}

function prueba_ws_por_el_socket_eco_difusion_y_tarea(): void
{
    $servidor = a_mano('
        $sala = new SplObjectStorage();
        $servidor = Cero\Servidor::vacio()
            ->websocket("/ws", function (Cero\Socket $s) use ($sala) {
                $sala->offsetSet($s);
                $s->alMensaje(fn(string $m) => Cero\Socket::difundir($sala, $m));
                $s->alCerrar(fn() => $sala->offsetUnset($s));
            })
            ->get("/cuantos", fn() => (string) count($sala));
        $servidor->cada(0.05, fn() => Cero\Socket::difundir($sala, "tic", true));
        $servidor->escuchar((int) $argv[1]);
    ');
    try {
        $uno = ws_cliente($servidor[1]);
        $dos = ws_cliente($servidor[1]);
        fwrite($uno, ws_marco(Socket::TEXTO, 'hola a todos'));
        $vistos = fn($s) => array_column(array_filter(ws_leer($s, 6), fn($m) => $m['codigo'] === Socket::TEXTO), 'carga');
        igual(['hola a todos'], array_slice($vistos($dos), 0, 1), 'el otro lo recibe');
        cierto(in_array(Socket::BINARIO, array_column(ws_leer($uno, 3), 'codigo'), true), 'la tarea periódica también llega');
        fwrite($dos, ws_marco(Socket::CIERRE, pack('n', 1000)));
        $marcos = ws_leer($dos, 20);
        igual(1000, cierre_de($marcos), 'el cierre se devuelve por el socket');
        usleep(100000);
        igual('1', substr(hablar($servidor[1], "GET /cuantos HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n"), -1), 'y la sala se queda con uno');
        fclose($uno);
        usleep(100000);
        igual('0', substr(hablar($servidor[1], "GET /cuantos HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n"), -1), 'cortar sin cerrar también avisa');
    } finally {
        parar($servidor);
    }
}

function prueba_ws_por_el_socket_un_lector_lento_no_frena_la_difusion(): void
{
    $servidor = a_mano('
        $sala = new SplObjectStorage();
        $servidor = Cero\Servidor::vacio()
            ->websocket("/ws", function (Cero\Socket $s) use ($sala) {
                $sala->offsetSet($s);
                $s->alCerrar(fn() => $sala->offsetUnset($s));
            }, tope: 1 << 20)
            ->get("/cuantos", fn() => count($sala) . " " . memory_get_usage());
        $servidor->cada(0.01, fn() => Cero\Socket::difundir($sala, str_repeat("x", 65536), true));
        $servidor->escuchar((int) $argv[1]);
    ');
    try {
        $lento = ws_cliente($servidor[1]);
        $rapido = ws_cliente($servidor[1]);
        $hasta = microtime(true) + 2;
        $leidos = 0;
        while (microtime(true) < $hasta) {
            $leidos += strlen((string) fread($rapido, 1 << 20));
        }
        cierto($leidos > 4 << 20, "el que lee sigue recibiendo: $leidos octetos");
        [$cuantos, $memoria] = explode(' ', substr(strstr(hablar($servidor[1], "GET /cuantos HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n"), "\r\n\r\n"), 4));
        igual('1', $cuantos, 'el lento se cerró al llenar su cola');
        cierto((int) $memoria < 16 << 20, "y la memoria no crece: $memoria");
        fclose($lento);
        fclose($rapido);
    } finally {
        parar($servidor);
    }
}

function prueba_ws_difundir_con_bajas_en_alcerrar_no_pierde_ni_repite(): void
{
    foreach ([[0], [2], [0, 1], [1, 2], [3]] as $lentos) {
        $sala = new SplObjectStorage();
        $servidor = callado()->websocket('/ws', function (Socket $s) use ($sala) {
            $sala->offsetSet($s);
            $s->alCerrar(fn() => $sala->offsetUnset($s));
        }, tope: 1000);
        $todos = array_map(fn() => new Ws($servidor), range(0, 3));
        foreach ($lentos as $l) {
            $todos[$l]->s->enviar(str_repeat('x', 950));
        }
        $llegan = Socket::difundir($sala, str_repeat('y', 100));
        $vistos = array_map(fn(Ws $w) => count(array_filter($w->leer(), fn($m) => $m['codigo'] === Socket::TEXTO && $m['carga'][0] === 'y')), $todos);
        $esperados = array_map(fn($i) => in_array($i, $lentos, true) ? 0 : 1, range(0, 3));
        igual(4 - count($lentos), $llegan, json_encode($lentos));
        igual($esperados, $vistos, 'lentos ' . json_encode($lentos));
        igual(4 - count($lentos), count($sala), 'los lentos salen de la sala');
    }
}

function prueba_ws_un_marco_difundido_cuenta_una_vez_en_el_presupuesto(): void
{
    $sala = [];
    $cierres = 0;
    $servidor = callado()->topes(memoria: 1 << 20)->websocket('/ws', function (Socket $s) use (&$sala, &$cierres) {
        $sala[] = $s;
        $s->alCerrar(function () use (&$cierres) {
            $cierres++;
        });
    });
    $todos = array_map(fn() => new Ws($servidor), range(1, 100));
    igual(100, Socket::difundir($sala, str_repeat('y', 70000), true), 'llega a los cien, con un presupuesto de 1 MiB');
    igual(0, $cierres, 'sin cerrar a nadie');
    cierto($servidor->enVuelo < 80000, "el marco cuenta una vez: {$servidor->enVuelo}");
    foreach (array_slice($todos, 0, 99) as $w) {
        $w->leer();
    }
    cierto($servidor->enVuelo >= 70000, 'sigue contado mientras alguno lo tenga en cola');
    igual(70000, strlen($todos[99]->leer()[0]['carga']));
    igual(0, $servidor->enVuelo, 'y se suelta con el último');
    Socket::difundir($sala, str_repeat('z', 70000), true);
    foreach ($todos as $w) {
        $w->s->soltar();
    }
    igual(0, $servidor->enVuelo, 'también si se sueltan sin mandarlo');
}

function prueba_ws_un_ping_entre_fragmentos_no_cuenta_en_el_maximo(): void
{
    $w = new Ws(ws_eco(maximo: 100));
    $w->mandar(ws_marco(Socket::TEXTO, str_repeat('a', 90), false));
    igual([[Socket::PONG, 20]], array_map(fn($m) => [$m['codigo'], strlen($m['carga'])], $w->mandar(ws_marco(Socket::PING, str_repeat('p', 20)))), 'el ping se contesta');
    igual(100, strlen($w->mandar(ws_marco(0, str_repeat('b', 10)))[0]['carga'] ?? ''), 'y el mensaje sigue entero');
}

function prueba_ws_un_marco_que_llega_por_partes_no_se_cuenta_dos_veces(): void
{
    $recibido = 0;
    $servidor = callado()->topes(memoria: 20000)->websocket('/ws', function (Socket $s) use (&$recibido) {
        $s->alMensaje(function (string $m) use (&$recibido) {
            $recibido = strlen($m);
        });
    });
    $w = new Ws($servidor);
    $marco = ws_marco(Socket::BINARIO, str_repeat('a', 15000));
    $w->mandar(substr($marco, 0, 8000));
    igual(null, cierre_de($w->mandar(substr($marco, 8000))), 'cabe aunque la mitad ya esté en la entrada');
    igual(15000, $recibido);
}

function prueba_ws_la_cola_se_vacia_en_tiempo_lineal(): void
{
    $w = new Ws(ws_eco(tope: 5 << 20, maximo: 4 << 20));
    $w->s->enviar(str_repeat('x', 4 << 20), true);
    $inicio = hrtime(true);
    while ($w->s->pendiente()) {
        $w->s->escrito(strlen($w->s->porcion(1400)), 0.0);
    }
    $ms = (hrtime(true) - $inicio) / 1e6;
    cierto($ms < 150, "4 MiB en escrituras de 1400 octetos: $ms ms");
}

function prueba_ws_una_longitud_de_64_bits_con_el_bit_alto_es_1002(): void
{
    igual(1002, cierre_de((new Ws())->mandar("\x82\xff" . pack('J', PHP_INT_MIN) . "\0\0\0\0")));
}
