<?php

use Cero\Acceso;
use Cero\Csrf;
use Cero\Aviso;
use Cero\MemoriaDeClaves;
use Cero\Peticion;
use Cero\Rechazo;
use Cero\Respuesta;
use Cero\Servidor;
use Cero\TablaDeClaves;
use function Cero\{cabeza, json, servidor};
use const Cero\{TOPE_AVISO, VIGENCIA};

const SECRETO_PRUEBA = 'secreto-de-prueba-de-avisos';

function firmar(string $cuerpo, ?int $t = null, string $secreto = SECRETO_PRUEBA): string
{
    $t ??= time();
    return "t=$t,v1=" . hash_hmac('sha256', "$t.$cuerpo", $secreto);
}

function con_avisos(array &$hechos, ?Closure $registro = null): Servidor
{
    return servidor()->registro($registro ?? fn() => null)
        ->aviso('/aviso', SECRETO_PRUEBA, function (Peticion $p) use (&$hechos) {
            $evento = $p->json();
            if ($evento->tipo === 'falla') {
                throw new RuntimeException('falla');
            }
            $hechos[] = $evento->id;
            return json(['id' => $evento->id]);
        });
}

function avisar_a(Servidor $servidor, string $cuerpo, ?string $firma = null, array $extra = []): Respuesta
{
    return pedir($servidor, 'POST', '/aviso', [['Content-Type', 'application/json'], ['Firma', $firma ?? firmar($cuerpo)], ...$extra], $cuerpo);
}

function evento_de_prueba(string $tipo = 'pago.aprobado'): string
{
    return json_encode(['id' => 'evt_' . bin2hex(random_bytes(8)), 'tipo' => $tipo]);
}

function prueba_pag_001_un_aviso_firmado_ejecuta_la_accion_una_vez(): void
{
    $hechos = [];
    $cuerpo = evento_de_prueba();
    $r = avisar_a(con_avisos($hechos), $cuerpo);
    igual(200, $r->estado, 'PAG-001');
    igual([json_decode($cuerpo)->id], $hechos, 'PAG-001: la acción corrió una vez');
}

function prueba_pag_002_la_firma_es_sobre_el_cuerpo_crudo(): void
{
    $hechos = [];
    $cuerpo = "{\n  \"tipo\" : \"pago\",\t\"nota\":\"cami\\u00f3n\",   \"id\":\"evt_crudo\"  }\n";
    igual(200, avisar_a(con_avisos($hechos), $cuerpo)->estado, 'PAG-002');
}

function prueba_pag_003_un_aviso_por_trozos_verifica_igual(): void
{
    $hechos = [];
    $cuerpo = evento_de_prueba();
    $mitad = intdiv(strlen($cuerpo), 2);
    $trozos = sprintf("%x\r\n%s\r\n%x\r\n%s\r\n0\r\n\r\n", $mitad, substr($cuerpo, 0, $mitad), strlen($cuerpo) - $mitad, substr($cuerpo, $mitad));
    $salida = hablarle(con_avisos($hechos), "POST /aviso HTTP/1.1\r\nHost: x\r\nFirma: " . firmar($cuerpo) . "\r\nTransfer-Encoding: chunked\r\n\r\n$trozos");
    cierto(str_starts_with($salida, 'HTTP/1.1 200'), "PAG-003: $salida");
}

function prueba_pag_004_sin_firma_o_ilegible_es_400(): void
{
    $hechos = [];
    $servidor = con_avisos($hechos);
    $cuerpo = evento_de_prueba();
    $t = time();
    $buena = hash_hmac('sha256', "$t.$cuerpo", SECRETO_PRUEBA);
    igual(400, pedir($servidor, 'POST', '/aviso', [], $cuerpo)->estado, 'PAG-004: sin cabecera');
    foreach (['basura', "v1=$buena", "t=$t", "t=$t,v0=$buena", "t={$t}a,v1=$buena", "t=+$t,v1=$buena", "t=$t,t=$t,v1=$buena"] as $valor) {
        igual(400, avisar_a($servidor, $cuerpo, $valor)->estado, "PAG-004: $valor");
    }
    igual(400, avisar_a($servidor, $cuerpo, null, [['Firma', firmar($cuerpo)]])->estado, 'PAG-004: dos cabeceras');
    igual([], $hechos, 'PAG-001: ningún rechazo ejecuta la acción');
}

function prueba_pag_005_firma_mala_o_cuerpo_alterado_es_401_con_www_authenticate(): void
{
    $hechos = [];
    $servidor = con_avisos($hechos);
    $cuerpo = evento_de_prueba();
    $r = avisar_a($servidor, $cuerpo, firmar($cuerpo, null, 'otro-secreto-de-16-octetos'));
    igual(401, $r->estado, 'PAG-005: otro secreto');
    igual('Firma', cabecera($r, 'WWW-Authenticate'), 'PAG-005');
    igual(401, avisar_a($servidor, str_replace('aprobado', 'aprobadO', $cuerpo), firmar($cuerpo))->estado, 'PAG-005: un octeto cambiado');
    igual([], $hechos, 'PAG-001');
}

function prueba_pag_006_basta_un_v1_y_v0_no_cuenta(): void
{
    $hechos = [];
    $servidor = con_avisos($hechos);
    $cuerpo = evento_de_prueba();
    $t = time();
    $buena = hash_hmac('sha256', "$t.$cuerpo", SECRETO_PRUEBA);
    igual(200, avisar_a($servidor, $cuerpo, "t=$t,v1=" . str_repeat('0', 64) . ",v0=$buena,v1=$buena")->estado, 'PAG-006: el segundo v1');
    $otro = evento_de_prueba();
    $suya = hash_hmac('sha256', "$t.$otro", SECRETO_PRUEBA);
    igual(400, avisar_a($servidor, $otro, "t=$t,v0=$suya,v2=$suya")->estado, 'PAG-006: v0 y v2 no son v1');
}

function prueba_pag_007_se_comparan_los_octetos_y_no_el_texto(): void
{
    $hechos = [];
    $servidor = con_avisos($hechos);
    $cuerpo = evento_de_prueba();
    $t = time();
    $hex = hash_hmac('sha256', "$t.$cuerpo", SECRETO_PRUEBA);
    igual(200, avisar_a($servidor, $cuerpo, "t=$t,v1=" . strtoupper($hex))->estado, 'PAG-007: el hexadecimal en mayúsculas es la misma firma');
    $otro = evento_de_prueba();
    $corta = substr(hash_hmac('sha256', "$t.$otro", SECRETO_PRUEBA), 0, 63);
    igual(401, avisar_a($servidor, $otro, "t=$t,v1=$corta")->estado, 'PAG-007: una firma recortada no es un prefijo válido');
}

function prueba_pag_008_la_tolerancia_vale_hacia_atras_y_hacia_delante(): void
{
    $hechos = [];
    $servidor = con_avisos($hechos);
    foreach ([-600 => 401, 600 => 401, -240 => 200, 240 => 200] as $desvio => $esperado) {
        $cuerpo = evento_de_prueba();
        igual($esperado, avisar_a($servidor, $cuerpo, firmar($cuerpo, time() + $desvio))->estado, "PAG-008: $desvio s");
    }
    $corta = servidor()->registro(fn() => null)->aviso('/aviso', SECRETO_PRUEBA, fn() => 'ok', tolerancia: 30);
    $cuerpo = evento_de_prueba();
    igual(401, avisar_a($corta, $cuerpo, firmar($cuerpo, time() - 60))->estado, 'PAG-008: la tolerancia se configura');
}

function prueba_pag_009_el_mismo_aviso_dos_veces_corre_una(): void
{
    $hechos = [];
    $servidor = con_avisos($hechos);
    $cuerpo = evento_de_prueba();
    $firma = firmar($cuerpo);
    igual(200, avisar_a($servidor, $cuerpo, $firma)->estado, 'PAG-009');
    igual(200, avisar_a($servidor, $cuerpo, $firma)->estado, 'PAG-009: la repetición es 2xx');
    igual(1, count($hechos), 'PAG-009: la acción corrió una vez');
}

function prueba_pag_010_la_memoria_de_avisos_olvida_lo_vencido(): void
{
    $aviso = new Aviso(SECRETO_PRUEBA, fn() => 'ok', 'Firma', 1, TOPE_AVISO);
    $recibir = function (string $cuerpo) use ($aviso) {
        [$p] = cabeza("POST /aviso HTTP/1.1\r\nHost: x\r\nFirma: " . firmar($cuerpo) . "\r\n\r\n");
        $p->cuerpo = $cuerpo;
        return $aviso->recibir($p)->estado;
    };
    $vistos = fn() => count($this->vistos);
    igual(200, $recibir(evento_de_prueba()), 'PAG-010');
    igual(1, $vistos->call($aviso), 'PAG-010: recordado');
    sleep(3);
    igual(200, $recibir(evento_de_prueba()), 'PAG-010');
    igual(1, $vistos->call($aviso), 'PAG-010: el vencido se olvidó');
}

function prueba_pag_011_un_aviso_de_mas_de_1_mib_es_413_sin_leer_el_cuerpo(): void
{
    $hechos = [];
    $servidor = con_avisos($hechos);
    $grande = str_repeat('a', TOPE_AVISO + 1);
    igual(413, avisar_a($servidor, $grande, 'no se mira')->estado, 'PAG-011');
    $salida = hablarle($servidor, "POST /aviso HTTP/1.1\r\nHost: x\r\nFirma: t=1,v1=" . str_repeat('0', 64) . "\r\nContent-Length: " . (TOPE_AVISO + 1) . "\r\n\r\n");
    cierto(str_starts_with($salida, 'HTTP/1.1 413'), "PAG-011: sin esperar el cuerpo: $salida");
}

function prueba_pag_012_firmado_pero_no_json_es_400(): void
{
    $hechos = [];
    igual(400, avisar_a(con_avisos($hechos), 'tipo=pago&id=1')->estado, 'PAG-012');
    igual([], $hechos, 'PAG-012');
}

function prueba_pag_013_si_la_accion_falla_es_500_y_el_reintento_vuelve_a_correr(): void
{
    $veces = 0;
    $servidor = servidor()->registro(fn() => null)->aviso('/aviso', SECRETO_PRUEBA, function () use (&$veces) {
        $veces++;
        throw new RuntimeException('falla');
    });
    $cuerpo = evento_de_prueba();
    $firma = firmar($cuerpo);
    igual(500, avisar_a($servidor, $cuerpo, $firma)->estado, 'PAG-013');
    igual(500, avisar_a($servidor, $cuerpo, $firma)->estado, 'PAG-013: el reintento');
    igual(2, $veces, 'PAG-013: la acción corrió las dos veces');
    $cuatro = servidor()->registro(fn() => null)->aviso('/aviso', SECRETO_PRUEBA, fn() => new Respuesta(204));
    igual(204, avisar_a($cuatro, $cuerpo, $firma)->estado, 'PAG-013: un 2xx de la acción se respeta');
}

function prueba_pag_014_un_aviso_no_pide_csrf_ni_abre_sesion(): void
{
    $hechos = [];
    $servidor = con_avisos($hechos)->csrf(new Csrf());
    $r = avisar_a($servidor, evento_de_prueba());
    igual(200, $r->estado, 'PAG-014: sin token CSRF');
    igual(null, cabecera($r, 'Set-Cookie'), 'PAG-014: sin Set-Cookie');
}

function prueba_pag_015_un_secreto_corto_falla_al_registrar(): void
{
    lanza(InvalidArgumentException::class, fn() => servidor()->aviso('/aviso', '', fn() => 'ok'), 'PAG-015: vacío');
    lanza(InvalidArgumentException::class, fn() => servidor()->aviso('/aviso', str_repeat('x', 15), fn() => 'ok'), 'PAG-015: 15 octetos');
    servidor()->aviso('/aviso', str_repeat('x', 16), fn() => 'ok');
}

function prueba_pag_016_los_401_no_dan_pistas(): void
{
    $hechos = [];
    $servidor = con_avisos($hechos);
    $cuerpo = evento_de_prueba();
    $t = time();
    $esperada = hash_hmac('sha256', "$t.$cuerpo", SECRETO_PRUEBA);
    $a = avisar_a($servidor, $cuerpo, "t=$t,v1=" . str_repeat('0', 64));
    $b = avisar_a($servidor, $cuerpo, firmar($cuerpo, $t - 600));
    igual($a->cuerpo, $b->cuerpo, 'PAG-016: los dos 401 dicen lo mismo');
    foreach ([$a, $b] as $r) {
        $todo = $r->cuerpo . json_encode($r->cabeceras);
        cierto(!str_contains($todo, $esperada) && !str_contains($todo, SECRETO_PRUEBA), 'PAG-016: ni la firma ni el secreto');
    }
}

function con_cobros(int &$cobros, ?Cero\Claves $claves = null): Servidor
{
    $servidor = servidor()->registro(fn() => null)
        ->post('/cobro', function (Peticion $p) use (&$cobros) {
            $cobro = $p->json();
            $cobros++;
            if (!empty($cobro->falla)) {
                throw new RuntimeException('falla');
            }
            return json(['cobro' => $cobros, 'monto' => $cobro->monto]);
        })
        ->patch('/cobro', function () use (&$cobros) {
            return json(['cobro' => ++$cobros]);
        })
        ->get('/cobro', fn() => 'lista');
    return $claves === null ? $servidor->idempotente() : $servidor->idempotente($claves);
}

function cobrar_a(Servidor $servidor, ?string $clave, string $cuerpo, string $identidad = 'Bearer a', string $verbo = 'POST', array $extra = []): Respuesta
{
    $cabeceras = [['Content-Type', 'application/json'], ['Authorization', $identidad], ...$extra];
    if ($clave !== null) {
        $cabeceras[] = ['Idempotency-Key', $clave];
    }
    return pedir($servidor, $verbo, '/cobro', $cabeceras, $cuerpo);
}

function prueba_pag_017_en_get_la_clave_se_ignora(): void
{
    $cobros = 0;
    igual(200, cobrar_a(con_cobros($cobros), 'no vale: espacios', '', 'Bearer a', 'GET')->estado, 'PAG-017');
}

function prueba_pag_018_sin_clave_la_accion_corre_cada_vez(): void
{
    $cobros = 0;
    $servidor = con_cobros($cobros);
    cobrar_a($servidor, null, '{"monto":1}');
    cobrar_a($servidor, null, '{"monto":1}');
    igual(2, $cobros, 'PAG-018');
}

function prueba_pag_019_la_clave_se_valida_y_las_comillas_no_cuentan(): void
{
    $cobros = 0;
    $servidor = con_cobros($cobros);
    foreach (['', str_repeat('a', 256), 'a b', "a\xc3\xb1", 'a/b'] as $mala) {
        igual(400, cobrar_a($servidor, $mala, '{"monto":1}')->estado, "PAG-019: '$mala'");
    }
    igual(400, cobrar_a($servidor, 'k1', '{"monto":1}', 'Bearer a', 'POST', [['Idempotency-Key', 'k2']])->estado, 'PAG-019: dos cabeceras');
    igual(0, $cobros, 'PAG-019: ninguna corrió');
    igual(200, cobrar_a($servidor, str_repeat('b', 255), '{"monto":1}')->estado, 'PAG-019: 255 caracteres');
    igual(200, cobrar_a($servidor, '"A-z_0.9:x"', '{"monto":1}')->estado, 'PAG-019');
    igual('true', cabecera(cobrar_a($servidor, 'A-z_0.9:x', '{"monto":1}'), 'Idempotent-Replayed'), 'PAG-019: entre comillas es la misma');
}

function prueba_pag_020_la_misma_clave_recibe_la_primera_respuesta(): void
{
    $cobros = 0;
    $servidor = con_cobros($cobros);
    $a = cobrar_a($servidor, 'k', '{"monto":20}');
    $b = cobrar_a($servidor, 'k', '{"monto":20}');
    igual([$a->estado, $a->cuerpo, cabecera($a, 'Content-Type')], [$b->estado, $b->cuerpo, cabecera($b, 'Content-Type')], 'PAG-020');
    igual(null, cabecera($a, 'Idempotent-Replayed'), 'PAG-020: la primera no la lleva');
    igual('true', cabecera($b, 'Idempotent-Replayed'), 'PAG-020');
    igual(1, $cobros, 'PAG-020: la acción corrió una vez');
    cobrar_a($servidor, 'p', '{}', 'Bearer a', 'PATCH');
    igual('true', cabecera(cobrar_a($servidor, 'p', '{}', 'Bearer a', 'PATCH'), 'Idempotent-Replayed'), 'PAG-020: también en PATCH');
}

function prueba_pag_021_la_misma_clave_con_otra_huella_es_422(): void
{
    $cobros = 0;
    $servidor = con_cobros($cobros);
    $a = cobrar_a($servidor, 'k', '{"monto":30}');
    igual(422, cobrar_a($servidor, 'k', '{"monto":31}')->estado, 'PAG-021: otro cuerpo');
    igual(422, pedir($servidor, 'POST', '/cobro?x=1', [['Authorization', 'Bearer a'], ['Idempotency-Key', 'k']], '{"monto":30}')->estado, 'PAG-021: otra consulta');
    igual($a->cuerpo, cobrar_a($servidor, 'k', '{"monto":30}')->cuerpo, 'PAG-021: lo guardado sigue');
    igual(1, $cobros, 'PAG-021');
}

function prueba_pag_022_la_misma_clave_por_otra_conexion_espera_y_recibe_la_repeticion(): void
{
    $servidor = conforme();
    try {
        $puerto = $servidor[1];
        $clave = 'cero-' . bin2hex(random_bytes(8));
        $cuerpo = '{"monto":40,"espera":500}';
        $pedido = "POST /pagos/cobro HTTP/1.1\r\nHost: x\r\nConnection: close\r\nAuthorization: Bearer a\r\nIdempotency-Key: $clave\r\nContent-Length: " . strlen($cuerpo) . "\r\n\r\n$cuerpo";
        $primera = conectar($puerto);
        fwrite($primera, $pedido);
        usleep(100000);
        $segunda = hablar($puerto, $pedido);
        cierto(str_starts_with(stream_get_contents($primera), 'HTTP/1.1 200'), 'PAG-022: la primera termina');
        cierto(str_starts_with($segunda, 'HTTP/1.1 200') && str_contains($segunda, 'Idempotent-Replayed: true'), "PAG-022: la segunda recibe la repetición: $segunda");
        $cuenta = json_decode(explode("\r\n\r\n", hablar($puerto, "GET /pagos/cuenta HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n"), 2)[1]);
        igual(1, $cuenta->cobros, 'PAG-022: la acción corrió una vez');
    } finally {
        parar($servidor);
    }
}

function prueba_pag_023_la_clave_vale_dentro_de_la_identidad(): void
{
    $cobros = 0;
    $servidor = con_cobros($cobros);
    cobrar_a($servidor, 'k', '{"monto":50}', 'Bearer a');
    $b = cobrar_a($servidor, 'k', '{"monto":50}', 'Bearer b');
    igual(null, cabecera($b, 'Idempotent-Replayed'), 'PAG-023: otro Authorization');
    $c = cobrar_a($servidor, 'k', '{"monto":50}', 'Bearer a', 'POST', [['Cookie', 'cero_sid=' . str_repeat('a', 64)]]);
    igual(null, cabecera($c, 'Idempotent-Replayed'), 'PAG-023: otra cookie de sesión');
    $d = cobrar_a($servidor, 'k', '{"monto":50}', 'Bearer a', 'POST', [['Cookie', 'preferencia=1'], ['Cookie', 'cero_sid=' . str_repeat('b', 64)]]);
    igual(null, cabecera($d, 'Idempotent-Replayed'), 'PAG-023: la sesión cuenta aunque llegue en otro campo Cookie');
    $e = cobrar_a($servidor, 'k', '{"monto":50}', 'Bearer a', 'POST', [['Cookie', 'preferencia=1'], ['Cookie', 'cero_sid=' . str_repeat('b', 64)]]);
    igual('true', cabecera($e, 'Idempotent-Replayed'), 'PAG-023: la misma identidad repite');
    igual(4, $cobros, 'PAG-023');
}

function prueba_pag_024_un_5xx_libera_la_clave_y_lo_que_da_la_accion_la_gasta(): void
{
    $cobros = 0;
    $servidor = con_cobros($cobros);
    igual(500, cobrar_a($servidor, 'k', '{"monto":60,"falla":true}')->estado, 'PAG-024');
    igual(500, cobrar_a($servidor, 'k', '{"monto":60,"falla":true}')->estado, 'PAG-024: otra vez');
    igual(2, $cobros, 'PAG-024: corrió las dos veces');
    igual(400, cobrar_a($servidor, 'j', '{no es json')->estado, 'PAG-024: JSON roto');
    igual('true', cabecera(cobrar_a($servidor, 'j', '{no es json'), 'Idempotent-Replayed'), 'PAG-024: el 400 de la acción se guarda');
    igual(422, cobrar_a($servidor, 'j', '{"monto":70}')->estado, 'PAG-024: y gasta la clave');
    $veces = 0;
    $pago = servidor()->registro(fn() => null)->idempotente()->post('/pago', function () use (&$veces) {
        $veces++;
        throw new Rechazo(402, 'cobrado, pero sin saldo para el envío');
    });
    foreach ([1, 2, 3] as $_) {
        igual(402, pedir($pago, 'POST', '/pago', [['Idempotency-Key', 'cobro-402']], '{}')->estado, 'PAG-024: un Rechazo de la acción');
    }
    igual(1, $veces, 'PAG-024: un Rechazo después de cobrar no vuelve a cobrar');
    $csrf = con_cobros($cobros)->csrf(new Csrf(['/libre']));
    igual(403, cobrar_a($csrf, 'h', '{"monto":1}')->estado, 'PAG-024: un 403 de CSRF, antes de la acción');
    $claves = new MemoriaDeClaves();
    $antes = con_cobros($cobros, $claves)->csrf(new Csrf());
    cobrar_a($antes, 'h', '{"monto":1}');
    igual(null, $claves->tomar(hash('sha256', "Bearer a\n\nh"), 'x', microtime(true)), 'PAG-024: el 403 no tomó la clave');
}

function prueba_pag_025_lo_guardado_dura_24_h(): void
{
    $claves = new MemoriaDeClaves();
    $t = 1000.0;
    igual(null, $claves->tomar('k', 'h', $t), 'PAG-025');
    $claves->guardar('k', [200, [], 'uno'], $t + VIGENCIA);
    igual(['h', [200, [], 'uno']], $claves->tomar('k', 'h', $t + VIGENCIA - 1), 'PAG-025: dentro de las 24 h');
    igual(null, $claves->tomar('k', 'h', $t + VIGENCIA + 2), 'PAG-025: después es nueva');
}

function prueba_pag_026_el_almacen_en_tabla_vale_entre_instancias(): void
{
    $archivo = tempnam(sys_get_temp_dir(), 'cero-claves-');
    register_shutdown_function(fn() => array_map(fn($f) => @unlink($f), [$archivo, "$archivo-wal", "$archivo-shm"]));
    $a = new TablaDeClaves($archivo);
    $b = new TablaDeClaves($archivo);
    $t = microtime(true);
    igual(null, $a->tomar('k', 'h', $t), 'PAG-026: insertar si no existe');
    igual(['h', null], $b->tomar('k', 'h', $t), 'PAG-026: la otra instancia la ve en curso');
    $a->guardar('k', [201, [['Content-Type', 'text/plain']], 'hecho'], $t + VIGENCIA);
    igual(['h', [201, [['Content-Type', 'text/plain']], 'hecho']], $b->tomar('k', 'h', $t), 'PAG-026: y la respuesta');
    $a->soltar('k');
    igual(null, $b->tomar('k', 'h', $t), 'PAG-026: soltada');
    $cobros = 0;
    $servidor = con_cobros($cobros, new TablaDeClaves($archivo));
    cobrar_a($servidor, 'z', '{"monto":1}');
    $otro = con_cobros($cobros, new TablaDeClaves($archivo));
    igual('true', cabecera(cobrar_a($otro, 'z', '{"monto":1}'), 'Idempotent-Replayed'), 'PAG-026: la repetición vale en otro servidor');
    igual(1, $cobros, 'PAG-026');
}

function prueba_pag_027_lleno_es_503_sin_olvidar_claves_vivas(): void
{
    $cobros = 0;
    $servidor = con_cobros($cobros, new MemoriaDeClaves(maximo: 2));
    cobrar_a($servidor, 'a', '{"monto":1}');
    cobrar_a($servidor, 'b', '{"monto":1}');
    $r = cobrar_a($servidor, 'c', '{"monto":1}');
    igual(503, $r->estado, 'PAG-027');
    cierto(cabecera($r, 'Retry-After') !== null, 'PAG-027: con Retry-After');
    igual('true', cabecera(cobrar_a($servidor, 'a', '{"monto":1}'), 'Idempotent-Replayed'), 'PAG-027: la vieja sigue');
    igual(2, $cobros, 'PAG-027');
    lanza(Rechazo::class, fn() => (new MemoriaDeClaves(tope: 10))->tomar('k', 'h', 1.0), 'PAG-027: tope de octetos');
    igual(503, cobrar_a($servidor, 'd', '{"monto":1}')->estado, 'PAG-027');
    igual(2, $cobros, 'PAG-027: lleno, la acción no corre');
}

function prueba_pag_028_ni_firmas_ni_credenciales_ni_cuerpos_en_el_log(): void
{
    $log = '';
    $anotar = function (...$todo) use (&$log) {
        $log .= json_encode($todo);
    };
    $hechos = [];
    $servidor = con_avisos($hechos, $anotar)->acceso(new Acceso($anotar))->idempotente()
        ->post('/cobro', fn() => throw new RuntimeException('falla'));
    $cuerpo = evento_de_prueba('falla');
    $firma = firmar($cuerpo);
    avisar_a($servidor, $cuerpo, $firma, [['Cookie', 'cero_sid=galleta-secreta']]);
    pedir($servidor, 'POST', '/cobro', [['Authorization', 'Bearer credencial-secreta'], ['Idempotency-Key', 'clave-de-prueba']], '{"tarjeta":"cuerpo-secreto"}');
    cierto($log !== '', 'PAG-028: hubo log');
    foreach ([substr($firma, -64), 'galleta-secreta', 'credencial-secreta', 'cuerpo-secreto', json_decode($cuerpo)->id] as $nada) {
        cierto(!str_contains($log, $nada), "PAG-028: el log no tiene $nada");
    }
}

function prueba_pag_029_el_secreto_no_sale_ni_cuando_la_accion_falla(): void
{
    $log = '';
    $hechos = [];
    $servidor = con_avisos($hechos, function (...$todo) use (&$log) {
        $log .= json_encode($todo);
    });
    $r = avisar_a($servidor, evento_de_prueba('falla'));
    igual(500, $r->estado, 'PAG-029');
    cierto(!str_contains($r->cuerpo . json_encode($r->cabeceras) . $log, SECRETO_PRUEBA), 'PAG-029: ni en la respuesta ni en el log');
}

function prueba_pag_030_una_respuesta_de_mas_de_1_mib_no_se_guarda_y_la_clave_queda_usada(): void
{
    $log = '';
    $veces = 0;
    $servidor = servidor()->registro(function (...$todo) use (&$log) {
        $log .= json_encode($todo);
    })->idempotente()->post('/grande', function () use (&$veces) {
        $veces++;
        return str_repeat('x', (1 << 20) + 1);
    });
    $pedir = fn() => pedir($servidor, 'POST', '/grande', [['Idempotency-Key', 'clave-grande']], 'cuerpo');
    igual((1 << 20) + 1, strlen($pedir()->cuerpo), 'PAG-030: se entrega igual');
    igual(409, $pedir()->estado, 'PAG-030: repetirla da 409');
    igual(1, $veces, 'PAG-030: la acción no corre dos veces');
    cierto(str_contains($log, 'no se guarda') && !str_contains($log, 'clave-grande'), "PAG-030: aviso en el log sin la clave: $log");
}

function prueba_pag_026_en_curso_vence_pronto_y_lo_vencido_no_se_repite(): void
{
    $archivo = tempnam(sys_get_temp_dir(), 'cero-claves-');
    register_shutdown_function(fn() => array_map(fn($f) => @unlink($f), [$archivo, "$archivo-wal", "$archivo-shm"]));
    $tabla = new TablaDeClaves($archivo);
    $t = 1000.0;
    igual(null, $tabla->tomar('caida', 'h', $t), 'PAG-026');
    igual(['h', null], $tabla->tomar('caida', 'h', $t + 30), 'PAG-026: en curso');
    igual(null, $tabla->tomar('caida', 'h', $t + 3600), 'PAG-026: una caída no bloquea la clave 24 h');
    $tabla->guardar('caida', [200, [], 'hecho'], $t + 3600 + VIGENCIA);
    igual(['h', [200, [], 'hecho']], $tabla->tomar('caida', 'h', $t + 7200), 'PAG-025: guardada dura 24 h');
    igual(null, $tabla->tomar('caida', 'h', $t + 3600 + VIGENCIA + 1), 'PAG-025: vencida no se repite aunque nadie la haya barrido');
    $memoria = new MemoriaDeClaves();
    igual(null, $memoria->tomar('caida', 'h', $t), 'PAG-026');
    igual(null, $memoria->tomar('caida', 'h', $t + 3600), 'PAG-026: también en memoria');
}

function prueba_pag_021_la_huella_no_confunde_camino_y_consulta(): void
{
    $cobros = 0;
    $servidor = con_cobros($cobros)->post('/cobro/x', fn() => 'otra');
    pedir($servidor, 'POST', '/cobro?a=1', [['Idempotency-Key', 'h']], '{"monto":1}');
    igual(422, pedir($servidor, 'POST', '/cobro/x', [['Idempotency-Key', 'h']], '{"monto":1}')->estado, 'PAG-021: otro camino');
}

function prueba_pag_011_el_tope_vale_para_el_patron_del_aviso(): void
{
    $servidor = servidor()->registro(fn() => null)->aviso('/avisos/{proveedor}', SECRETO_PRUEBA, fn(string $proveedor) => $proveedor, tope: 100);
    $salida = hablarle($servidor, "POST /avisos/culqi HTTP/1.1\r\nHost: x\r\nContent-Length: 101\r\n\r\n");
    cierto(str_starts_with($salida, 'HTTP/1.1 413'), "PAG-011: $salida");
    $cuerpo = '{"id":"evt"}';
    igual('culqi', avisar_a_camino($servidor, '/avisos/culqi', $cuerpo)->cuerpo, 'PAG-011: debajo del tope pasa');
}

function avisar_a_camino(Servidor $servidor, string $camino, string $cuerpo): Respuesta
{
    return pedir($servidor, 'POST', $camino, [['Firma', firmar($cuerpo)]], $cuerpo);
}

function prueba_pag_031_si_la_respuesta_no_se_puede_formar_la_clave_queda_usada(): void
{
    $veces = 0;
    $servidor = servidor()->registro(fn() => null)->idempotente()->post('/nan', function () use (&$veces) {
        $veces++;
        return ['monto' => NAN];
    });
    igual(500, pedir($servidor, 'POST', '/nan', [['Idempotency-Key', 'n']], '{}')->estado, 'PAG-031');
    igual(409, pedir($servidor, 'POST', '/nan', [['Idempotency-Key', 'n']], '{}')->estado, 'PAG-031: repetirla da 409');
    igual(1, $veces, 'PAG-031: la acción no vuelve a correr');
}

function prueba_pag_032_un_aviso_no_pasa_por_idempotente(): void
{
    $hechos = [];
    $servidor = con_avisos($hechos)->idempotente();
    $cuerpo = evento_de_prueba();
    igual(401, avisar_a($servidor, $cuerpo, 't=' . time() . ',v1=' . str_repeat('0', 64), [['Idempotency-Key', 'k']])->estado, 'PAG-032');
    $r = avisar_a($servidor, $cuerpo, null, [['Idempotency-Key', 'k']]);
    igual(200, $r->estado, 'PAG-032: el 401 no quedó guardado');
    igual(null, cabecera($r, 'Idempotent-Replayed'), 'PAG-032');
}

function prueba_pag_033_set_cookie_no_se_guarda_ni_se_repite(): void
{
    $servidor = servidor()->registro(fn() => null)->idempotente()
        ->post('/galleta', fn() => new Respuesta(200, [['Set-Cookie', 'preferencia=1'], ['Content-Type', 'text/plain']], 'hecho'));
    igual('preferencia=1', cabecera(pedir($servidor, 'POST', '/galleta', [['Idempotency-Key', 'g']], ''), 'Set-Cookie'), 'PAG-033: la primera lo lleva');
    $r = pedir($servidor, 'POST', '/galleta', [['Idempotency-Key', 'g']], '');
    igual(['true', null], [cabecera($r, 'Idempotent-Replayed'), cabecera($r, 'Set-Cookie')], 'PAG-033: la repetición sale sin él');
}
