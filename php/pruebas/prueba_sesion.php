<?php

use Cero\Almacen;
use Cero\Memoria;
use Cero\Peticion;
use Cero\Rechazo;
use Cero\Respuesta;
use Cero\Servidor;
use Cero\Sesion;
use Cero\SesionInvalidada;
use Cero\Tabla;
use function Cero\{cabeza, nueva_sesion, servidor};
use function Cero\galleta;
use function Cero\id_de_cookie;

function archivo_de_sesiones(): string
{
    $ruta = tempnam(sys_get_temp_dir(), 'cero-sesiones-');
    register_shutdown_function(fn() => array_map(fn($f) => @unlink($f), [$ruta, "$ruta-wal", "$ruta-shm", "$ruta-journal"]));
    return $ruta;
}

function almacenes(): array
{
    return ['memoria' => new Memoria(), 'tabla' => new Tabla(archivo_de_sesiones())];
}

function guardada(Almacen $almacen, array $atributos = ['quien' => 'ana']): Sesion
{
    $sesion = nueva_sesion($almacen);
    foreach ($atributos as $clave => $valor) {
        $sesion->poner((string) $clave, $valor);
    }
    $sesion->guardar();
    return $sesion;
}

function con_sesiones(?Almacen $almacen = null): Servidor
{
    $servidor = servidor()->registro(fn() => null)
        ->get('/entrar', function (Sesion $s) {
            $s->poner('usuario', 'ana');
            return 'dentro';
        })
        ->get('/quien', fn(?Sesion $s) => $s?->leer('usuario') ?? 'nadie')
        ->get('/rotar', fn(Sesion $s) => $s->rotar() !== '' ? 'rotada' : '')
        ->get('/rotar-y-falla', function (Sesion $s) {
            $s->rotar();
            throw new RuntimeException('falla');
        })
        ->get('/salir', fn(?Sesion $s) => $s?->invalidar())
        ->get('/poner/{clave}', function (string $clave, Sesion $s) {
            $s->poner($clave, 'v');
            return 'puesta';
        })
        ->get('/form', function (Sesion $s) {
            $s->poner('csrf', bin2hex(random_bytes(32)));
            return 'form';
        })
        ->get('/vacia', fn(Sesion $s) => 'abierta sin nada')
        ->get('/libre', fn() => 'sin sesión');
    return $almacen === null ? $servidor : $servidor->sesiones($almacen);
}

function pedir_con(Servidor $servidor, string $camino, ?string $id = null, string $version = 'HTTP/1.1', bool $segura = false, ?string $cookie = null): Respuesta
{
    $cookie ??= $id === null ? null : "a=1; cero_sid=$id; b=2";
    $linea = $cookie === null ? '' : "Cookie: $cookie\r\n";
    [$peticion] = cabeza("GET $camino $version\r\nHost: x\r\n$linea\r\n");
    $peticion->segura = $segura;
    return $servidor->responder($peticion);
}

function galletas(Respuesta $respuesta): array
{
    $vistas = [];
    foreach ($respuesta->cabeceras as [$nombre, $valor]) {
        if (strcasecmp($nombre, 'Set-Cookie') === 0) {
            $vistas[] = $valor;
        }
    }
    return $vistas;
}

function id_emitido(Respuesta $respuesta): string
{
    $vistas = galletas($respuesta);
    igual(1, count($vistas), 'una sola cookie');
    return substr(explode(';', $vistas[0])[0], strlen('cero_sid='));
}

function filas(string $ruta, string $tabla = 'sesiones'): int
{
    return (int) (new PDO("sqlite:$ruta"))->query("SELECT count(*) FROM $tabla")->fetchColumn();
}

function prueba_ses_001_sin_identificador_no_recupera_nada(): void
{
    foreach (almacenes() as $nombre => $almacen) {
        guardada($almacen);
        igual(null, $almacen->recuperar(''), $nombre);
        igual(null, $almacen->recuperar(str_repeat('f', 64)), $nombre);
    }
}

function prueba_ses_001_sin_cookie_no_hay_sesion_aunque_existan_otras(): void
{
    $servidor = con_sesiones();
    pedir_con($servidor, '/entrar');
    $respuesta = pedir_con($servidor, '/quien');
    igual('nadie', $respuesta->cuerpo);
    igual([], galletas($respuesta));
}

function prueba_ses_001_una_cookie_mal_formada_no_llega_al_almacen(): void
{
    $id = str_repeat('c', 64);
    igual($id, id_de_cookie(["a=1; cero_sid=$id; b=2"]));
    igual($id, id_de_cookie(['a=1', "cero_sid=$id"]));
    igual($id, id_de_cookie(["cero_sid=\"$id\""]), 'entre comillas, como admite RFC 6265');
    igual($id, id_de_cookie(["cero_sid=zz; cero_sid=$id"]), 'una mal formada no tapa la buena');
    igual($id, id_de_cookie(['cero_sid=', "cero_sid=$id"]));
    igual(null, id_de_cookie(['a=1']));
    igual(null, id_de_cookie([]));
    igual(null, id_de_cookie(['cero_sid=../../etc/passwd']));
    igual(null, id_de_cookie(['cero_sid=' . strtoupper($id)]));
    igual(null, id_de_cookie(["CERO_SID=$id"]));
    igual(null, id_de_cookie(["xcero_sid=$id"]));
}

function prueba_ses_002_identificador_de_64_hexadecimales(): void
{
    foreach (almacenes() as $nombre => $almacen) {
        $id = guardada($almacen)->id;
        cierto(preg_match('/^[0-9a-f]{64}$/', $id) === 1, "$nombre: $id");
    }
    $cifras = count_chars(implode('', array_map(fn() => nueva_sesion(new Memoria())->id, range(1, 50))), 3);
    igual('0123456789abcdef', $cifras, 'salen todas las cifras');
}

function prueba_ses_003_dos_sesiones_no_comparten_identificador(): void
{
    $memoria = new Memoria();
    igual(2000, count(array_unique(array_map(fn() => guardada($memoria)->id, range(1, 2000)))));
    $tabla = new Tabla(archivo_de_sesiones());
    igual(200, count(array_unique(array_map(fn() => guardada($tabla)->id, range(1, 200)))));
}

function prueba_ses_003_la_cookie_crea_sesiones_distintas(): void
{
    $servidor = con_sesiones();
    cierto(id_emitido(pedir_con($servidor, '/entrar')) !== id_emitido(pedir_con($servidor, '/entrar')), 'dos visitas, dos sesiones');
}

function prueba_ses_004_invalidada_no_se_lee_ni_se_escribe(): void
{
    foreach (almacenes() as $nombre => $almacen) {
        $s = guardada($almacen);
        $s->invalidar();
        lanza(SesionInvalidada::class, fn() => $s->leer('quien'), "$nombre: leer");
        lanza(SesionInvalidada::class, fn() => $s->poner('quien', 'otro'), "$nombre: poner");
        lanza(SesionInvalidada::class, fn() => $s->quitar('quien'), "$nombre: quitar");
        lanza(SesionInvalidada::class, fn() => $s->todos(), "$nombre: todos");
    }
}

function prueba_ses_004_invalidada_no_renace_en_el_almacen(): void
{
    foreach (almacenes() as $nombre => $almacen) {
        $s = guardada($almacen);
        $otra = $almacen->recuperar($s->id);
        $s->invalidar();
        $s->guardar();
        $otra->poner('quien', 'eva');
        $otra->guardar();
        igual(null, $almacen->recuperar($s->id), $nombre);
        lanza(SesionInvalidada::class, fn() => $otra->leer('quien'), "$nombre: la otra vista se entera al guardar");
    }
}

function prueba_ses_004_tras_salir_la_cookie_vieja_no_recupera_nada(): void
{
    $servidor = con_sesiones();
    $id = id_emitido(pedir_con($servidor, '/entrar'));
    $salida = pedir_con($servidor, '/salir', $id);
    igual(204, $salida->estado);
    igual(['cero_sid=; Path=/; Max-Age=0; HttpOnly; SameSite=Lax'], galletas($salida), 'el navegador la borra');
    $despues = pedir_con($servidor, '/quien', $id);
    igual('nadie', $despues->cuerpo);
    igual([], galletas($despues));
}

function prueba_ses_005_rotar_cambia_el_id_y_conserva_los_atributos(): void
{
    foreach (almacenes() as $nombre => $almacen) {
        $s = guardada($almacen);
        $vieja = $almacen->recuperar($s->id);
        $viejo = $s->id;
        $nuevo = $s->rotar();
        cierto($nuevo !== $viejo, "$nombre: cambia");
        igual($nuevo, $s->id, $nombre);
        igual('ana', $s->leer('quien'), $nombre);
        $s->poner('rol', 'admin');
        $s->guardar();
        igual('admin', $almacen->recuperar($nuevo)->leer('rol'), $nombre);
        igual('ana', $almacen->recuperar($nuevo)->leer('quien'), $nombre);
        igual(null, $almacen->recuperar($viejo), "$nombre: el viejo ya no abre nada");
        $vieja->poner('quien', 'intrusa');
        $vieja->guardar();
        igual(null, $almacen->recuperar($viejo), "$nombre: una vista vieja no lo resucita");
        igual('ana', $almacen->recuperar($nuevo)->leer('quien'), $nombre);
    }
}

function prueba_ses_005_rotar_reemite_la_cookie_una_vez(): void
{
    $servidor = con_sesiones();
    $viejo = id_emitido(pedir_con($servidor, '/entrar'));
    $nuevo = id_emitido(pedir_con($servidor, '/rotar', $viejo));
    cierto($viejo !== $nuevo, 'el id cambia');
    $despues = pedir_con($servidor, '/quien', $nuevo);
    igual(['ana', []], [$despues->cuerpo, galletas($despues)]);
    igual('nadie', pedir_con($servidor, '/quien', $viejo)->cuerpo);
}

function prueba_ses_005_rotar_y_fallar_no_cierra_la_sesion(): void
{
    foreach (almacenes() as $nombre => $almacen) {
        $servidor = con_sesiones($almacen);
        $id = id_emitido(pedir_con($servidor, '/entrar'));
        $fallida = pedir_con($servidor, '/rotar-y-falla', $id);
        igual([500, []], [$fallida->estado, galletas($fallida)], $nombre);
        igual('ana', pedir_con($servidor, '/quien', $id)->cuerpo, "$nombre: la cookie que tiene el cliente sigue valiendo");
    }
}

function prueba_ses_006_una_invalidada_no_se_rota(): void
{
    foreach (almacenes() as $nombre => $almacen) {
        $s = guardada($almacen);
        $id = $s->id;
        $s->invalidar();
        lanza(SesionInvalidada::class, fn() => $s->rotar(), $nombre);
        igual($id, $s->id, $nombre);
        $otra = guardada($almacen);
        $vista = $almacen->recuperar($otra->id);
        $otra->invalidar();
        $nuevo = $vista->rotar();
        $vista->guardar();
        igual(null, $almacen->recuperar($nuevo), "$nombre: borrada por otra vista, la rotación no la resucita");
        igual(null, $almacen->recuperar($otra->id), $nombre);
        igual(null, $vista->galleta(false), "$nombre: sin invalidar no se borra la cookie del cliente");
    }
}

function prueba_ses_007_dos_vistas_no_se_pisan(): void
{
    foreach (almacenes() as $nombre => $almacen) {
        $s = guardada($almacen, ['uno' => '1', 'dos' => '2']);
        $x = $almacen->recuperar($s->id);
        $y = $almacen->recuperar($s->id);
        $x->quitar('uno');
        $x->poner('x', 'si');
        $y->poner('tres', '3');
        $x->guardar();
        $y->guardar();
        $final = $almacen->recuperar($s->id);
        igual([null, '2', '3', 'si'], [$final->leer('uno'), $final->leer('dos'), $final->leer('tres'), $final->leer('x')], $nombre);
    }
}

function prueba_ses_007_conexiones_a_la_vez_no_se_pisan(): void
{
    $servidor = a_mano(<<<'PHP'
        Cero\servidor()
            ->get('/entrar', function (Cero\Sesion $s) { $s->poner('usuario', 'ana'); return 'dentro'; })
            ->get('/poner/{clave}', function (string $clave, Cero\Sesion $s) { $s->poner($clave, 'v'); return 'puesta'; })
            ->get('/todo', fn(Cero\Sesion $s) => $s->todos())
            ->escuchar((int) $argv[1]);
        PHP);
    try {
        $respuesta = hablar($servidor[1], "GET /entrar HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        preg_match('/Set-Cookie: cero_sid=([0-9a-f]{64});/', $respuesta, $m);
        $sockets = [];
        foreach (range(0, 7) as $i) {
            $sockets[$i] = conectar($servidor[1]);
        }
        foreach (range(0, 7) as $vuelta) {
            foreach ($sockets as $i => $s) {
                fwrite($s, "GET /poner/k{$i}_$vuelta HTTP/1.1\r\nHost: x\r\nCookie: cero_sid={$m[1]}\r\n\r\n");
            }
        }
        foreach ($sockets as $s) {
            fwrite($s, "GET /libre HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
            stream_get_contents($s);
            fclose($s);
        }
        $todo = hablar($servidor[1], "GET /todo HTTP/1.1\r\nHost: x\r\nCookie: cero_sid={$m[1]}\r\nConnection: close\r\n\r\n");
        $atributos = json_decode(substr($todo, strpos($todo, "\r\n\r\n") + 4), true);
        igual(65, count($atributos), 'las 64 claves y el usuario');
        igual('ana', $atributos['usuario']);
    } finally {
        parar($servidor);
    }
}

function prueba_ses_007_dos_procesos_sobre_la_tabla_no_se_pisan(): void
{
    $ruta = archivo_de_sesiones();
    $tabla = new Tabla($ruta);
    $id = guardada($tabla)->id;
    $cero = var_export(dirname(__DIR__) . '/cero.php', true);
    $inicio = microtime(true) + 0.5;
    $nulo = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $procesos = [];
    foreach (range(0, 3) as $n) {
        $codigo = "require $cero; \$t = new Cero\\Tabla('$ruta'); while (microtime(true) < $inicio) usleep(1000);"
            . " for (\$i = 0; \$i < 40; \$i++) { \$s = \$t->recuperar('$id'); usleep(200); \$s->poner(\"p{$n}_\$i\", 'v'); \$s->guardar(); }";
        $procesos[] = proc_open([PHP_BINARY, '-r', $codigo], [1 => ['file', $nulo, 'w'], 2 => ['pipe', 'w']], $tubos[$n]);
    }
    foreach ($procesos as $n => $proceso) {
        $error = stream_get_contents($tubos[$n][2]);
        igual(0, proc_close($proceso), "proceso $n: $error");
    }
    igual(161, count((array) $tabla->recuperar($id)->todos()), 'cuatro procesos por cuarenta escrituras, y la primera');
}

function prueba_ses_008_la_cookie_va_en_la_respuesta_que_crea_y_no_en_las_siguientes(): void
{
    $servidor = con_sesiones();
    $id = id_emitido(pedir_con($servidor, '/entrar'));
    $siguiente = pedir_con($servidor, '/quien', $id);
    igual('ana', $siguiente->cuerpo);
    igual([], galletas($siguiente));
    igual([], galletas(pedir_con($servidor, '/entrar', $id)));
}

function prueba_ses_008_una_peticion_que_no_abre_sesion_no_lleva_cookie(): void
{
    igual([], galletas(pedir_con(con_sesiones(), '/libre')));
    igual([], galletas(pedir_con(con_sesiones(), '/quien')));
}

function prueba_ses_008_una_sesion_sin_nada_no_ocupa_ni_lleva_cookie(): void
{
    $memoria = new Memoria();
    $servidor = con_sesiones($memoria);
    foreach (range(1, 100) as $i) {
        igual([], galletas(pedir_con($servidor, '/vacia')));
    }
    igual(0, $memoria->ocupado(), 'abrir sin escribir no guarda nada');
    $ruta = archivo_de_sesiones();
    $tabla = con_sesiones(new Tabla($ruta));
    pedir_con($tabla, '/vacia');
    igual(0, filas($ruta));
}

function prueba_ses_008_la_cookie_no_ensucia_una_respuesta_compartida(): void
{
    $fija = new Respuesta(200, [['X-Fija', '1']], 'fija');
    $servidor = con_sesiones()->get('/fija', function (Sesion $s) use ($fija) {
        $s->poner('visto', 'si');
        return $fija;
    });
    igual(1, count(galletas(pedir_con($servidor, '/fija'))));
    igual([['X-Fija', '1']], $fija->cabeceras);
}

function prueba_ses_009_httponly_samesite_y_secure_solo_si_la_conexion_es_segura(): void
{
    $servidor = con_sesiones();
    [$llana] = galletas(pedir_con($servidor, '/entrar'));
    [$segura] = galletas(pedir_con($servidor, '/entrar', segura: true));
    igual(1, preg_match('/^cero_sid=[0-9a-f]{64}; Path=\/; HttpOnly; SameSite=Lax$/', $llana), $llana);
    igual(1, preg_match('/^cero_sid=[0-9a-f]{64}; Path=\/; HttpOnly; SameSite=Lax; Secure$/', $segura), $segura);
    igual('cero_sid=abc; Path=/; HttpOnly; SameSite=Lax; Secure', galleta('abc', true));
}

function prueba_ses_010_cada_camino_de_salida_emite_la_cookie(): void
{
    $abrir = function (Peticion $p) {
        $p->abrirSesion()->poner('usuario', 'ana');
    };
    $servidor = con_sesiones()
        ->usar(fn(Peticion $p, callable $siguiente) => $siguiente($p)->con('X-Capa', 'si'))
        ->get('/abre-y-falla', function (Peticion $p) use ($abrir) {
            $abrir($p);
            throw new LengthException('sin datos');
        })
        ->get('/abre-y-rechaza', function (Peticion $p) use ($abrir) {
            $abrir($p);
            throw new Rechazo(409, 'ya existe');
        })
        ->manejar(LengthException::class, fn() => 'manejado')
        ->porDefecto(function (Peticion $p) use ($abrir) {
            $abrir($p);
            return 'por defecto';
        });
    $capa = servidor()->usar(function (Peticion $p, callable $siguiente) use ($abrir) {
        $abrir($p);
        return $siguiente($p);
    })->get('/quien', fn(?Sesion $s) => $s?->leer('usuario') ?? 'nadie');
    foreach (['HTTP/1.0', 'HTTP/1.1'] as $version) {
        foreach (['/entrar', '/no-enrutado', '/abre-y-falla', '/abre-y-rechaza'] as $camino) {
            $id = id_emitido(pedir_con($servidor, $camino, version: $version));
            igual('ana', pedir_con($servidor, '/quien', $id, $version)->cuerpo, "$version $camino");
        }
        $id = id_emitido(pedir_con($capa, '/nada', version: $version));
        igual('ana', pedir_con($capa, '/quien', $id, $version)->cuerpo, "$version middleware ante un 404");
    }
}

function prueba_ses_010_la_cookie_viaja_por_el_socket_en_http_1_0_y_1_1(): void
{
    $servidor = a_mano(<<<'PHP'
        Cero\servidor()
            ->get('/entrar', function (Cero\Sesion $s) { $s->poner('usuario', 'ana'); return 'dentro'; })
            ->get('/quien', fn(?Cero\Sesion $s) => $s?->leer('usuario') ?? 'nadie')
            ->escuchar((int) $argv[1]);
        PHP);
    try {
        foreach (['HTTP/1.0', 'HTTP/1.1'] as $version) {
            $respuesta = hablar($servidor[1], "GET /entrar $version\r\nHost: x\r\nConnection: close\r\n\r\n");
            cierto(str_starts_with($respuesta, 'HTTP/1.1 200'), $respuesta);
            igual(1, preg_match('/\r\nSet-Cookie: (cero_sid=[0-9a-f]{64}); Path=\/; HttpOnly; SameSite=Lax\r\n/', $respuesta, $m), "$version: $respuesta");
            $vuelta = hablar($servidor[1], "GET /quien $version\r\nHost: x\r\nCookie: {$m[1]}\r\nConnection: close\r\n\r\n");
            cierto(str_ends_with($vuelta, "\r\n\r\nana"), "$version: $vuelta");
            cierto(!str_contains($vuelta, 'Set-Cookie'), "$version: no se reemite");
        }
    } finally {
        parar($servidor);
    }
}

function prueba_ses_011_consultar_la_cookie_pendiente_la_consume(): void
{
    $s = guardada(new Memoria());
    $primera = $s->galleta(false);
    cierto(str_starts_with($primera, "cero_sid={$s->id};"), $primera);
    igual(null, $s->galleta(false), 'la segunda consulta ya no la da');
    $s->rotar();
    $s->guardar();
    cierto(str_starts_with($s->galleta(false), "cero_sid={$s->id};"), 'rotar la vuelve a dejar pendiente');
    igual(null, $s->galleta(false));
}

function prueba_ses_012_una_instancia_reconoce_la_sesion_de_otra(): void
{
    $ruta = archivo_de_sesiones();
    $una = con_sesiones(new Tabla($ruta));
    $otra = con_sesiones(new Tabla($ruta));
    $id = id_emitido(pedir_con($una, '/entrar'));
    $respuesta = pedir_con($otra, '/quien', $id);
    igual(['ana', []], [$respuesta->cuerpo, galletas($respuesta)]);
    $nuevo = id_emitido(pedir_con($otra, '/rotar', $id));
    igual('nadie', pedir_con($una, '/quien', $id)->cuerpo, 'la rotación se ve en la otra');
    igual('ana', pedir_con($una, '/quien', $nuevo)->cuerpo);
}

function prueba_ses_013_la_tabla_admite_otro_nombre_y_rechaza_uno_peligroso(): void
{
    $ruta = archivo_de_sesiones();
    $s = guardada(new Tabla($ruta, 'cuentas_web'));
    igual('ana', (new Tabla($ruta, 'cuentas_web'))->recuperar($s->id)->leer('quien'));
    igual(null, (new Tabla($ruta))->recuperar($s->id), 'otra tabla, otras sesiones');
    foreach (['x"; DROP TABLE t; --', 'sqlite_master', 'SQLITE_x', '1abc', '', "sesiones\n", str_repeat('a', 64)] as $malo) {
        lanza(InvalidArgumentException::class, fn() => new Tabla($ruta, $malo), var_export($malo, true));
    }
}

function prueba_sesion_caduca_por_inactividad(): void
{
    foreach (['memoria' => new Memoria(inactividad: 0.2), 'tabla' => new Tabla(archivo_de_sesiones(), inactividad: 0.2)] as $nombre => $almacen) {
        $id = guardada($almacen)->id;
        usleep(100000);
        cierto($almacen->recuperar($id) !== null, "$nombre: aún viva");
        usleep(300000);
        igual(null, $almacen->recuperar($id), $nombre);
    }
}

function prueba_sesion_caduca_por_vida_maxima_aunque_se_use(): void
{
    foreach (['memoria' => new Memoria(vida: 0.3), 'tabla' => new Tabla(archivo_de_sesiones(), vida: 0.3)] as $nombre => $almacen) {
        $id = guardada($almacen)->id;
        foreach (range(1, 4) as $i) {
            usleep(50000);
            $vista = $almacen->recuperar($id);
            $vista->poner("k$i", 'v');
            $vista->guardar();
        }
        usleep(150000);
        igual(null, $almacen->recuperar($id), $nombre);
        $rotada = guardada($almacen);
        usleep(200000);
        $nuevo = $rotada->rotar();
        $rotada->guardar();
        usleep(150000);
        igual(null, $almacen->recuperar($nuevo), "$nombre: rotar no alarga la vida");
    }
}

function prueba_sesion_plazos_invalidos_no_se_admiten(): void
{
    lanza(InvalidArgumentException::class, fn() => new Memoria(inactividad: 0));
    lanza(InvalidArgumentException::class, fn() => new Memoria(vida: -1));
    lanza(InvalidArgumentException::class, fn() => new Memoria(maximo: 0));
    lanza(InvalidArgumentException::class, fn() => new Tabla(archivo_de_sesiones(), inactividad: NAN));
}

function prueba_una_accion_que_falla_no_guarda_ni_emite_la_cookie(): void
{
    $servidor = con_sesiones()
        ->get('/abre-y-falla', function (Sesion $s) {
            $s->poner('usuario', 'eva');
            throw new RuntimeException('falla');
        });
    $id = id_emitido(pedir_con($servidor, '/entrar'));
    $nueva = pedir_con($servidor, '/abre-y-falla');
    $vieja = pedir_con($servidor, '/abre-y-falla', $id);
    igual([500, []], [$nueva->estado, galletas($nueva)]);
    igual([500, []], [$vieja->estado, galletas($vieja)]);
    igual('ana', pedir_con($servidor, '/quien', $id)->cuerpo);
}

function prueba_sesion_un_valor_que_no_es_utf8_se_rechaza_antes_de_guardar(): void
{
    foreach (almacenes() as $nombre => $almacen) {
        $s = guardada($almacen);
        lanza(InvalidArgumentException::class, fn() => $s->poner('n', "\xff"), "$nombre: valor");
        lanza(InvalidArgumentException::class, fn() => $s->poner("\xc3", 'v'), "$nombre: clave");
        $s->guardar();
        igual('ana', $almacen->recuperar($s->id)->leer('quien'), $nombre);
    }
    $servidor = con_sesiones()->get('/mal', function (Sesion $s) {
        $s->poner('n', "\xff");
        return 'no llega';
    });
    $respuesta = pedir_con($servidor, '/mal');
    igual([500, []], [$respuesta->estado, galletas($respuesta)]);
}

function prueba_sesion_una_clave_numerica_sigue_siendo_cadena(): void
{
    foreach (almacenes() as $nombre => $almacen) {
        $s = guardada($almacen, ['1' => 'a', '07' => 'b']);
        $vuelta = $almacen->recuperar($s->id);
        igual('a', $vuelta->leer('1'), $nombre);
        igual('{"1":"a","07":"b"}', json_encode($vuelta->todos()), $nombre);
        igual('{}', json_encode(nueva_sesion($almacen)->todos()), "$nombre: vacía es un objeto");
    }
}

function prueba_la_memoria_tiene_tope_de_sesiones_y_echa_la_menos_usada(): void
{
    $memoria = new Memoria(maximo: 3);
    [$a, $b, $c] = [guardada($memoria), guardada($memoria), guardada($memoria)];
    cierto($memoria->recuperar($a->id) !== null, 'a se usa');
    $d = guardada($memoria);
    igual(null, $memoria->recuperar($b->id), 'la menos usada se va');
    foreach ([$a, $c, $d] as $s) {
        cierto($memoria->recuperar($s->id) !== null, 'las demás siguen');
    }
    $servidor = con_sesiones(new Memoria(maximo: 10));
    foreach (range(1, 50) as $i) {
        id_emitido(pedir_con($servidor, '/entrar'));
    }
    id_emitido(pedir_con($servidor, '/entrar'));
}

function prueba_la_memoria_de_las_sesiones_cuenta_en_el_presupuesto_del_proceso(): void
{
    $memoria = new Memoria();
    $servidor = con_sesiones($memoria)->topes(memoria: 256 * 1024);
    $tope = $servidor->presupuesto();
    $primera = id_emitido(pedir_con($servidor, '/form'));
    foreach (range(1, 2000) as $i) {
        igual(200, pedir_con($servidor, '/form')->estado);
        cierto($memoria->ocupado() <= intdiv($tope, 2), "las sesiones no pasan de la mitad: {$memoria->ocupado()}");
    }
    igual($memoria->ocupado(), $servidor->enVuelo, 'lo que ocupan cuenta en el proceso');
    igual('nadie', pedir_con($servidor, '/quien', $primera)->cuerpo, 'la más vieja se echó');
    $ultima = id_emitido(pedir_con($servidor, '/entrar'));
    igual('ana', pedir_con($servidor, '/quien', $ultima)->cuerpo);
    $otro = con_sesiones(new Memoria())->topes(memoria: 256 * 1024);
    $ana = id_emitido(pedir_con($otro, '/entrar'));
    $otro->enVuelo = $otro->presupuesto() - 100;
    $llena = pedir_con($otro, '/form');
    igual([503, []], [$llena->estado, galletas($llena)], 'los cuerpos llenan el proceso: 503');
    igual('ana', pedir_con($otro, '/quien', $ana)->cuerpo, 'un 503 no echa a nadie');
}

function prueba_la_tabla_tiene_tope_y_echa_la_menos_usada(): void
{
    $ruta = archivo_de_sesiones();
    $tabla = new Tabla($ruta, maximo: 5);
    $ids = array_map(fn() => guardada($tabla)->id, range(1, 5));
    guardada($tabla);
    igual(5, filas($ruta));
    igual(null, $tabla->recuperar($ids[0]), 'la de tocada más vieja se va');
    cierto($tabla->recuperar($ids[4]) !== null, 'la más nueva sigue');
    $llena = new Tabla($ruta, maximo: 100);
    $inicio = microtime(true);
    $creadas = 0;
    while (microtime(true) - $inicio < 1) {
        guardada($llena);
        $creadas++;
        cierto(filas($ruta) <= 100, "no pasa del tope tras $creadas");
    }
    cierto($creadas > 200, "se siguen creando: $creadas");
    $otra = guardada($llena);
    $otra->invalidar();
    $ultimas = array_map(fn() => guardada($llena)->id, range(1, 99));
    igual(99, count(array_filter($ultimas, fn($id) => $llena->recuperar($id) !== null)), 'borrar descuenta del tope');
}

function prueba_ses_005_una_vista_vieja_tras_rotar_en_otro_proceso_no_borra_la_cookie_nueva(): void
{
    $ruta = archivo_de_sesiones();
    $s = guardada(new Tabla($ruta));
    $a = (new Tabla($ruta))->recuperar($s->id);
    $b = (new Tabla($ruta))->recuperar($s->id);
    $a->rotar();
    $a->guardar();
    cierto(str_starts_with($a->galleta(false), "cero_sid={$a->id};"), 'la rotada lleva la nueva');
    $b->poner('x', '1');
    $b->guardar();
    igual(null, $b->galleta(false), 'la vieja no manda Max-Age=0');
    igual(null, (new Tabla($ruta))->recuperar($a->id)->leer('x'), 'su escritura se pierde');
}

function prueba_la_tabla_barre_las_vencidas_por_lotes(): void
{
    $ruta = archivo_de_sesiones();
    $tabla = new Tabla($ruta, inactividad: 60);
    $base = new PDO("sqlite:$ruta");
    $base->exec('BEGIN');
    $alta = $base->prepare("INSERT INTO sesiones VALUES (?, '{}', ?, ?)");
    $viejo = microtime(true) - 3600;
    foreach (range(1, 2500) as $i) {
        $alta->execute([bin2hex(random_bytes(32)), $viejo, $viejo]);
    }
    $base->exec('COMMIT');
    $inicio = microtime(true);
    guardada($tabla);
    cierto(microtime(true) - $inicio < 0.5, 'una pasada está acotada');
    igual(1501, filas($ruta), 'mil por pasada');
    $plan = implode(' ', $base->query("EXPLAIN QUERY PLAN SELECT rowid FROM sesiones WHERE tocada < 1")->fetchAll(PDO::FETCH_COLUMN, 3));
    cierto(str_contains($plan, 'sesiones_tocada'), "usa el índice: $plan");
}
