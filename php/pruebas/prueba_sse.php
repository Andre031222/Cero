<?php

use Cero\Conexion;
use Cero\Eventos;
use Cero\Http2;
use Cero\Peticion;
use Cero\Respuesta;
use Cero\Servidor;

use function Cero\reloj;

final class Oyentes
{
    public array $abiertos = [];
    public int $cierres = 0;

    public function servidor(mixed ...$ajustes): Servidor
    {
        return callado()->get('/', fn() => 'ok')->eventos('/e', function (Eventos $e) {
            $this->abiertos[] = $e;
            $e->alCerrar(function () {
                $this->cierres++;
            });
            $e->enviar('hola');
        }, ...$ajustes);
    }
}

function sse_abrir(Servidor $servidor, string $peticion = "GET /e HTTP/1.1\r\nHost: x\r\n\r\n"): array
{
    $c = new Conexion($servidor, 0.0);
    $c->recibir($peticion, 0.0);
    $enlace = $c->relevo ?? $c;
    return [$enlace, vaciar($enlace)];
}

function prueba_sse_cabeceras_y_primer_evento(): void
{
    $o = new Oyentes();
    [$e, $salida] = sse_abrir($o->servidor());
    cierto($e instanceof Eventos, 'la conexión pasa a los eventos');
    [$cabeza, $cuerpo] = explode("\r\n\r\n", $salida, 2);
    cierto(str_starts_with($cabeza, 'HTTP/1.1 200 OK'), $cabeza);
    cierto(str_contains($cabeza, "\r\nContent-Type: text/event-stream; charset=utf-8"), 'el tipo');
    cierto(str_contains($cabeza, "\r\nCache-Control: no-cache"), 'sin caché');
    cierto(str_contains($cabeza, "\r\nX-Accel-Buffering: no"), 'y le dice a nginx que no acumule');
    cierto(str_contains($cabeza, "\r\nConnection: close") && !str_contains($cabeza, 'Content-Length'), 'el cuerpo termina al cerrar la conexión');
    igual("data: hola\n\n", $cuerpo, 'el primer evento sale con la cabecera');
}

function prueba_sse_formato_de_los_eventos(): void
{
    $o = new Oyentes();
    [$e] = sse_abrir($o->servidor());
    $e->enviar("a\nb\r\nc\rd", 'tic', '7');
    $e->comentario();
    $e->comentario("uno\ndos");
    $e->reintento(3000);
    $e->enviar('');
    igual("id: 7\nevent: tic\ndata: a\ndata: b\ndata: c\ndata: d\n\n: \n\n: uno\n: dos\n\nretry: 3000\n\ndata: \n\n", vaciar($e));
    lanza(InvalidArgumentException::class, fn() => $e->enviar('x', "tic\ndata: falso"), 'un evento con salto de línea');
    lanza(InvalidArgumentException::class, fn() => $e->enviar('x', null, "7\r"), 'un id con salto de línea');
    lanza(InvalidArgumentException::class, fn() => $e->enviar('x', null, "7\0"), 'un id con nulo');
    lanza(InvalidArgumentException::class, fn() => $e->reintento(-1), 'un reintento negativo');
}

function prueba_sse_el_mango_se_guarda_y_se_escribe_desde_fuera(): void
{
    $o = new Oyentes();
    $servidor = $o->servidor()->post('/aviso', fn(Peticion $p) => count(array_filter($o->abiertos, fn(Eventos $e) => $e->enviar($p->cuerpo))));
    [$uno] = sse_abrir($servidor);
    [$dos] = sse_abrir($servidor);
    igual(false, $uno->pendiente(), 'sin nada que mandar');
    cierto(str_ends_with(hablarle($servidor, "POST /aviso HTTP/1.1\r\nHost: x\r\nContent-Length: 5\r\n\r\nluego"), '2'), 'otra petición escribe en los dos');
    igual("data: luego\n\n", vaciar($uno));
    igual("data: luego\n\n", vaciar($dos));
    $servidor->cada(1, fn() => $o->abiertos[0]->enviar('tic'));
    latir($servidor, reloj() + 2);
    igual("data: tic\n\n", vaciar($uno), 'y una tarea periódica también');
}

function prueba_sse_el_cliente_que_se_va(): void
{
    $o = new Oyentes();
    [$e] = sse_abrir($o->servidor());
    $e->recibir("GET / HTTP/1.1\r\n\r\n", 0.0);
    igual(0, $e->ocupado(), 'lo que manda el cliente se descarta');
    $e->fin(0.0);
    igual(1, $o->cierres, 'la aplicación se entera');
    cierto(!$e->abierto() && $e->terminada(), 'y la conexión termina');
    igual(false, $e->enviar('tarde'), 'lo que se manda después no sale');
    $e->soltar();
    igual(1, $o->cierres, 'se avisa una sola vez');
}

function prueba_sse_un_cliente_lento_se_cierra_al_pasar_el_tope(): void
{
    $o = new Oyentes();
    $servidor = $o->servidor(tope: 1000);
    [$e] = sse_abrir($servidor);
    for ($i = 0; $i < 20 && $e->enviar(str_repeat('x', 100)); $i++) {
    }
    igual(9, $i, 'caben los que caben');
    igual(1, $o->cierres, 'la aplicación se entera');
    cierto($e->cerrando && !$e->pendiente(), 'la cola se suelta y la conexión se cierra');
    igual(0, $servidor->enVuelo, 'sin nada en el presupuesto');
}

function prueba_sse_cerrar_desde_la_aplicacion(): void
{
    $o = new Oyentes();
    [$e] = sse_abrir($o->servidor());
    $e->enviar('último');
    $e->cerrar();
    $e->cortada = true;
    cierto($e->cerrando && !$e->abierto(), 'se cierra');
    igual("data: último\n\n", vaciar($e, 5.0), 'después de mandar lo que había');
    cierto(!$e->vencida(5.5) && $e->vencida(6.5), 'y espera un segundo a que el cliente corte');
    igual(1, $o->cierres);
}

function prueba_sse_head_y_el_middleware_no_abren(): void
{
    $o = new Oyentes();
    [$c, $salida] = sse_abrir($o->servidor(), "HEAD /e HTTP/1.1\r\nHost: x\r\n\r\n");
    cierto($c instanceof Conexion && str_contains($salida, "Content-Length: 0\r\n"), "un HEAD responde las cabeceras: $salida");
    $cortado = $o->servidor()->usar(fn(Peticion $p, Closure $siguiente) => $siguiente($p)->estado === 200 ? Respuesta::texto('no', 401) : null);
    [$c, $salida] = sse_abrir($cortado);
    cierto($c instanceof Conexion && str_starts_with($salida, 'HTTP/1.1 401'), 'un middleware que cambia la respuesta');
    igual(0, $o->cierres);
}

function sse_h2(Oyentes $o, mixed ...$ajustes): Par
{
    $par = new Par($o->servidor(), ...$ajustes);
    $par->mandar(cab(1, bloque('/e')));
    return $par;
}

function prueba_sse_por_http2_el_flujo_queda_abierto(): void
{
    $o = new Oyentes();
    $par = sse_h2($o);
    $r = $par->respuesta(1);
    igual(200, $r['estado']);
    igual('text/event-stream; charset=utf-8', $r['campos']['content-type'] ?? null, 'el tipo');
    cierto(!isset($r['campos']['content-length']), 'sin content-length');
    igual("data: hola\n\n", $r['cuerpo'], 'el primer evento');
    cierto(!$r['fin'], 'el flujo sigue abierto');
    $o->abiertos[0]->enviar('dos');
    $par->leer();
    igual("data: hola\n\ndata: dos\n\n", $par->respuesta(1)['cuerpo'], 'lo que se manda después');
    $par->esperar(30);
    cierto($par->viva() && !$par->respuesta(1)['fin'], 'un flujo de eventos no deja la conexión ociosa');
    $par->mandar(cab(3, bloque('/')));
    igual('ok', $par->respuesta(3)['cuerpo'], 'y la conexión atiende otros flujos');
    $o->abiertos[0]->cerrar();
    $par->leer();
    cierto($par->respuesta(1)['fin'], 'al cerrar termina el flujo');
    igual(1, $o->cierres);
}

function prueba_sse_por_http2_respeta_la_ventana(): void
{
    $o = new Oyentes();
    $par = sse_h2($o, ajuste(4, 5));
    igual('data:', $par->respuesta(1)['cuerpo'], 'no se pasa de la ventana del flujo');
    $par->mandar(ventana(1, 100));
    igual("data: hola\n\n", $par->respuesta(1)['cuerpo'], 'y sigue con el crédito');
    $par->ahora = reloj();
    $o->abiertos[0]->enviar(str_repeat('x', 200));
    $par->leer();
    $par->esperar(31);
    igual(Http2::CANCELADO, corte($par->vistas, 1), 'un flujo sin crédito pasado el plazo se corta');
    igual(1, $o->cierres, 'y la aplicación se entera');
}

function prueba_sse_por_http2_tope_y_rst(): void
{
    $o = new Oyentes();
    $par = new Par($o->servidor(tope: 50), ajuste(4, 0));
    $par->mandar(cab(1, bloque('/e')));
    $e = end($o->abiertos);
    igual(false, $e->enviar(str_repeat('x', 100)), 'lo que no cabe en el tope');
    igual(Http2::CANCELADO, corte($par->leer(), 1), 'corta el flujo');
    igual(1, $o->cierres);
    $o = new Oyentes();
    $par = sse_h2($o);
    $par->mandar(Http2::trama(Http2::RST_STREAM, 0, 1, pack('N', Http2::CANCELADO)));
    igual(1, $o->cierres, 'un RST del cliente avisa');
    igual(false, $o->abiertos[0]->enviar('tarde'));
    $par = sse_h2($o);
    $par->h->soltar();
    igual(2, $o->cierres, 'y soltar la conexión también');
    igual(false, $o->abiertos[1]->enviar('tarde'));
}

function prueba_tarea_periodica_sin_deriva_y_cancelable(): void
{
    $vueltas = 0;
    $servidor = callado();
    $servidor->cada(1, fn() => throw new RuntimeException('roto'));
    $tarea = $servidor->cada(1, function () use (&$vueltas) {
        $vueltas++;
    });
    $cero = $tarea->cuando - 1;
    latir($servidor, $cero + 0.5);
    igual(0, $vueltas, 'antes de tiempo no corre');
    latir($servidor, $cero + 1.4);
    latir($servidor, $cero + 1.6);
    igual(1, $vueltas, 'una vez por plazo, aunque otra falle');
    igual($cero + 2, $tarea->cuando, 'la siguiente cuenta desde la hora prevista, no desde que corrió');
    latir($servidor, $cero + 5.5);
    igual(2, $vueltas, 'si el bucle se atrasó, corre una vez y no las que perdió');
    igual($cero + 6, $tarea->cuando, 'y vuelve a su compás');
    $tarea->cancelar();
    latir($servidor, $cero + 10);
    igual(2, $vueltas, 'cancelada no corre más');
    lanza(InvalidArgumentException::class, fn() => callado()->cada(0, fn() => null), 'un plazo de cero');
}

function prueba_sse_por_el_socket(): void
{
    $servidor = a_mano('
        $oyentes = new SplObjectStorage();
        $servidor = Cero\Servidor::vacio()
            ->eventos("/e", function (Cero\Eventos $e) use ($oyentes) {
                $oyentes->offsetSet($e);
                $e->alCerrar(fn() => $oyentes->offsetUnset($e));
            })
            ->get("/cuantos", fn() => (string) count($oyentes));
        $servidor->cada(0.05, function () use ($oyentes) {
                foreach ($oyentes as $e) {
                    $e->enviar("tic");
                }
            });
        $servidor->escuchar((int) $argv[1]);
    ');
    try {
        $s = conectar($servidor[1]);
        fwrite($s, "GET /e HTTP/1.1\r\nHost: x\r\n\r\n");
        $visto = '';
        $limite = microtime(true) + 5;
        while (substr_count($visto, "data: tic\n\n") < 3 && microtime(true) < $limite) {
            $visto .= fread($s, 4096);
        }
        cierto(str_starts_with($visto, 'HTTP/1.1 200') && substr_count($visto, "data: tic\n\n") >= 3, $visto);
        $cuantos = fn() => substr(hablar($servidor[1], "GET /cuantos HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n"), -1);
        igual('1', $cuantos(), 'hay un oyente');
        fclose($s);
        usleep(150000);
        igual('0', $cuantos(), 'cuando el cliente se va, la aplicación se entera');
    } finally {
        parar($servidor);
    }
}

function prueba_sse_un_middleware_que_pone_otro_200_no_abre(): void
{
    $o = new Oyentes();
    $servidor = $o->servidor()->usar(fn(Peticion $p, Closure $siguiente) => $siguiente($p) ? Respuesta::json(['otro' => 1]) : null);
    [$c, $salida] = sse_abrir($servidor);
    cierto($c instanceof Conexion && str_ends_with($salida, '{"otro":1}'), "sale la respuesta del middleware, entera: $salida");
    $par = new Par($servidor);
    $par->mandar(cab(1, bloque('/e')));
    $r = $par->respuesta(1);
    cierto($r['fin'] && $r['cuerpo'] === '{"otro":1}', 'también por HTTP/2');
    $cors = $o->servidor()->usar(fn(Peticion $p, Closure $siguiente) => $siguiente($p)->con('Access-Control-Allow-Origin', '*'));
    [$e] = sse_abrir($cors);
    cierto($e instanceof Eventos, 'un middleware que solo suma cabeceras sí abre');
}

function prueba_sse_latido_automatico(): void
{
    $o = new Oyentes();
    [$e] = sse_abrir($o->servidor(latido: 5));
    cierto(!$e->vencida(4.0), 'antes del latido no pasa nada');
    igual('', vaciar($e, 4.0));
    cierto(!$e->vencida(5.5), 'al latido no se corta');
    igual(": \n\n", vaciar($e, 5.5), 'manda un comentario');
    $e->vencida(10.0);
    igual('', vaciar($e, 10.0), 'cada latido cuenta desde el anterior');
    $e->vencida(10.6);
    igual(": \n\n", vaciar($e, 10.6));
    $e->vencida(16.0);
    cierto($e->vencida(reloj() + 31), 'un par muerto no acepta el latido y la espera lo corta');
}

function prueba_sse_por_http2_respeta_las_respuestas_en_vuelo_de_la_conexion(): void
{
    $o = new Oyentes();
    $servidor = $o->servidor();
    $servidor->respuestasEnVuelo = 1 << 20;
    $par = new Par($servidor, ajuste(4, 0));
    for ($id = 1; $id < 20; $id += 2) {
        $par->mandar(cab($id, bloque('/e')));
    }
    $aceptados = 0;
    foreach ($o->abiertos as $e) {
        $aceptados += (int) $e->enviar(str_repeat('x', 900000));
    }
    igual(1, $aceptados, 'con la ventana a cero, solo cabe uno en el MiB de la conexión');
    cierto($servidor->enVuelo < 2 << 20, "y la conexión no se lleva el presupuesto: {$servidor->enVuelo}");
    igual(9, $o->cierres, 'los demás flujos se cortan y la aplicación se entera');
}

function prueba_sse_un_foreach_que_quita_oyentes_en_alcerrar_llega_a_todos(): void
{
    $oyentes = new SplObjectStorage();
    $servidor = callado()->eventos('/e', function (Eventos $e) use ($oyentes) {
        $oyentes->offsetSet($e);
        $e->alCerrar(fn() => $oyentes->offsetUnset($e));
    }, tope: 100);
    $todos = array_map(fn() => sse_abrir($servidor)[0], range(0, 3));
    $todos[0]->enviar(str_repeat('x', 90));
    $todos[2]->enviar(str_repeat('x', 90));
    $servidor->aparte(function () use ($oyentes) {
        foreach ($oyentes as $e) {
            $e->enviar('hola');
        }
    });
    igual([false, true, false, true], array_map(fn(Eventos $e) => str_contains(vaciar($e), 'data: hola'), $todos), 'cada oyente abierto lo recibe una vez');
    igual(2, count($oyentes), 'y los lentos salen después de la vuelta');
}
