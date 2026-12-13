<?php

use Cero\Conexion;
use function Cero\servidor;
use const Cero\{NINGUNO, RECHAZADO};

function avisar_parada(array $servidor): void
{
    proc_terminate($servidor[0], 15);
    $limite = microtime(true) + 5;
    while (($s = @stream_socket_client("tcp://127.0.0.1:{$servidor[1]}", $e, $m, 0.2)) !== false) {
        fclose($s);
        cierto(microtime(true) < $limite, 'deja de aceptar');
        usleep(20000);
    }
}

function salida_de(array $servidor, float $plazo = 5): int
{
    $limite = microtime(true) + $plazo;
    while (($visto = proc_get_status($servidor[0]))['running']) {
        cierto(microtime(true) < $limite, "el proceso termina en $plazo s");
        usleep(20000);
    }
    cierto(!$visto['signaled'], 'sale él, no lo mata la señal');
    return $visto['exitcode'];
}

function con_parada(array $servidor, callable $prueba): void
{
    try {
        if (function_exists('pcntl_signal')) {
            $prueba($servidor);
        } else {
            echo "  omitido: sin pcntl no hay parada con margen\n";
        }
    } finally {
        parar($servidor);
    }
}

function prueba_http_032_sigterm_termina_lo_empezado_y_sale_con_0(): void
{
    con_parada(conforme(), function (array $servidor) {
        $ociosa = conectar($servidor[1]);
        $media = conectar($servidor[1]);
        fwrite($media, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 10\r\n\r\nhola,");
        usleep(200000);
        avisar_parada($servidor);
        igual('', stream_get_contents($ociosa), 'la ociosa se cierra sin más');
        fwrite($media, 'adios');
        $respuesta = stream_get_contents($media);
        cierto(str_starts_with($respuesta, 'HTTP/1.1 200') && str_ends_with($respuesta, 'hola,adios'), "el eco vuelve entero: $respuesta");
        cierto(str_contains($respuesta, "Connection: close\r\n"), 'y anuncia el cierre');
        fclose($media);
        igual(0, salida_de($servidor));
    });
}

function prueba_http_032_lo_que_no_acaba_se_corta_al_agotar_el_margen(): void
{
    $codigo = 'Cero\servidor()->plazos(apagado: 0.5)->post("/", fn() => "ok")->escuchar((int) $argv[1]);';
    con_parada(a_mano($codigo), function (array $servidor) {
        $media = conectar($servidor[1]);
        fwrite($media, "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 10\r\n\r\nhola,");
        usleep(200000);
        $inicio = microtime(true);
        avisar_parada($servidor);
        igual(0, salida_de($servidor, 3));
        cierto(microtime(true) - $inicio >= 0.4, 'espera el margen');
        igual('', stream_get_contents($media), 'la petición a medias se corta');
    });
}

function prueba_http_032_un_websocket_recibe_1001(): void
{
    $codigo = '$s = Cero\servidor(); $s->get("/ws", Cero\ruta_websocket($s, fn() => null))->escuchar((int) $argv[1]);';
    con_parada(a_mano($codigo), function (array $servidor) {
        $s = ws_cliente($servidor[1]);
        avisar_parada($servidor);
        igual(1001, cierre_de(ws_leer($s)));
        fclose($s);
        igual(0, salida_de($servidor));
    });
}

function prueba_http_032_http2_avisa_con_goaway_y_termina_sus_flujos(): void
{
    $par = new Par();
    $par->mandar(cab(1, bloque('/eco', 'POST'), Cero\FIN_CABECERAS) . datos(1, 'hola,'));
    igual(false, $par->h->apagar(0.0));
    igual(NINGUNO, adios($par->leer()), 'GOAWAY sin error');
    cierto(!$par->h->cerrando, 'con un flujo a medias no se cierra');
    igual(RECHAZADO, corte($par->mandar(cab(3, bloque('/'))), 3), 'un flujo nuevo se rechaza y se puede repetir en otro servidor');
    $par->mandar(datos(1, 'adios', true));
    igual('hola,adios', $par->respuesta(1)['cuerpo']);
    $par->h->apagar(0.0);
    cierto($par->h->cerrando, 'sin flujos se cierra');
}

function prueba_http_032_un_margen_de_0_no_arranca(): void
{
    lanza(InvalidArgumentException::class, fn() => servidor()->plazos(apagado: 0)->escuchar(puerto_libre()));
    cierto(new Conexion(eco(), 0.0)->apagar(0.0), 'una conexión sin petición se puede cerrar');
}
