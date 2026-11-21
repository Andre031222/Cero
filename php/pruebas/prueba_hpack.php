<?php

use Cero\FalloH2;
use Cero\Hpack;
use Cero\Http2;

function hex(string $texto): string
{
    return hex2bin(preg_replace('/[^0-9a-f]/', '', $texto));
}

function codigo_de_fallo(callable $codigo): ?int
{
    try {
        $codigo();
    } catch (FalloH2 $fallo) {
        return $fallo->codigo;
    }
    return null;
}

function prueba_hpack_el_codigo_de_huffman_es_un_prefijo_completo(): void
{
    $constante = fn(string $nombre) => (new ReflectionClassConstant(Hpack::class, $nombre))->getValue();
    igual(1.0, array_sum(array_map(fn($l) => 2 ** -$l, $constante('LARGO'))), 'suma de Kraft');
    $estatica = $constante('ESTATICA');
    igual(61, count($estatica));
    igual([':authority', ''], $estatica[0]);
    igual(['www-authenticate', ''], $estatica[60]);
}

function prueba_hpack_c2_representaciones_sueltas(): void
{
    $d = new Hpack();
    igual([['custom-key', 'custom-header']], $d->decodificar(hex('400a 6375 7374 6f6d 2d6b 6579 0d63 7573 746f 6d2d 6865 6164 6572')), 'C.2.1');
    igual(55, $d->ocupado);
    $d = new Hpack();
    igual([[':path', '/sample/path']], $d->decodificar(hex('040c 2f73 616d 706c 652f 7061 7468')), 'C.2.2');
    igual([], $d->tabla, 'sin indexar no toca la tabla');
    igual([['password', 'secret']], $d->decodificar(hex('1008 7061 7373 776f 7264 0673 6563 7265 74')), 'C.2.3');
    igual([], $d->tabla);
    igual([[':method', 'GET']], $d->decodificar(hex('82')), 'C.2.4');
}

function prueba_hpack_c3_peticiones_encadenadas_sin_huffman(): void
{
    $d = new Hpack();
    $base = [[':method', 'GET'], [':scheme', 'http'], [':path', '/'], [':authority', 'www.example.com']];
    igual($base, $d->decodificar(hex('8286 8441 0f77 7777 2e65 7861 6d70 6c65 2e63 6f6d')), 'C.3.1');
    igual(57, $d->ocupado);
    igual([...$base, ['cache-control', 'no-cache']], $d->decodificar(hex('8286 84be 5808 6e6f 2d63 6163 6865')), 'C.3.2');
    igual(110, $d->ocupado);
    $tres = $d->decodificar(hex('8287 85bf 400a 6375 7374 6f6d 2d6b 6579 0c63 7573 746f 6d2d 7661 6c75 65'));
    igual([[':method', 'GET'], [':scheme', 'https'], [':path', '/index.html'], [':authority', 'www.example.com'], ['custom-key', 'custom-value']], $tres, 'C.3.3');
    igual(164, $d->ocupado);
    igual(3, count($d->tabla));
}

function prueba_hpack_c4_peticiones_encadenadas_con_huffman(): void
{
    $d = new Hpack();
    igual([':authority', 'www.example.com'], $d->decodificar(hex('8286 8441 8cf1 e3c2 e5f2 3a6b a0ab 90f4 ff'))[3], 'C.4.1');
    igual(['cache-control', 'no-cache'], $d->decodificar(hex('8286 84be 5886 a8eb 1064 9cbf'))[4], 'C.4.2');
    igual(['custom-key', 'custom-value'], $d->decodificar(hex('8287 85bf 4088 25a8 49e9 5ba9 7d7f 8925 a849 e95b b8e8 b4bf'))[4], 'C.4.3');
    igual(164, $d->ocupado);
    igual(hex('f1e3 c2e5 f23a 6ba0 ab90 f4ff'), Hpack::comprimir('www.example.com'), 'comprimir es la inversa');
}

function prueba_hpack_c5_respuestas_con_tabla_pequena_desalojan(): void
{
    $d = new Hpack(256);
    $uno = $d->decodificar(hex('4803 3330 3258 0770 7269 7661 7465 611d 4d6f 6e2c 2032 3120 4f63 7420 3230 3133 2032 303a 3133 3a32 3120 474d 546e 1768 7474 7073 3a2f 2f77 7777 2e65 7861 6d70 6c65 2e63 6f6d'));
    igual([[':status', '302'], ['cache-control', 'private'], ['date', 'Mon, 21 Oct 2013 20:13:21 GMT'], ['location', 'https://www.example.com']], $uno, 'C.5.1');
    igual(222, $d->ocupado);
    igual([':status', '307'], $d->decodificar(hex('4803 3330 37c1 c0bf'))[0], 'C.5.2');
    igual(222, $d->ocupado, 'entra una y sale otra');
    $tres = $d->decodificar(hex('88c1 611d 4d6f 6e2c 2032 3120 4f63 7420 3230 3133 2032 303a 3133 3a32 3220 474d 54c0 5a04 677a 6970 7738 666f 6f3d 4153 444a 4b48 514b 425a 584f 5157 454f 5049 5541 5851 5745 4f49 553b 206d 6178 2d61 6765 3d33 3630 303b 2076 6572 7369 6f6e 3d31'));
    igual(['set-cookie', 'foo=ASDJKHQKBZXOQWEOPIUAXQWEOIU; max-age=3600; version=1'], $tres[5], 'C.5.3');
    igual(215, $d->ocupado);
    igual(3, count($d->tabla));
}

function prueba_hpack_c6_respuestas_con_huffman_y_desalojo(): void
{
    $d = new Hpack(256);
    $d->decodificar(hex('4882 6402 5885 aec3 771a 4b61 96d0 7abe 9410 54d4 44a8 2005 9504 0b81 66e0 82a6 2d1b ff6e 919d 29ad 1718 63c7 8f0b 97c8 e9ae 82ae 43d3'));
    igual(222, $d->ocupado, 'C.6.1');
    $d->decodificar(hex('4883 640e ffc1 c0bf'));
    igual(222, $d->ocupado, 'C.6.2');
    $tres = $d->decodificar(hex('88c1 6196 d07a be94 1054 d444 a820 0595 040b 8166 e084 a62d 1bff c05a 839b d9ab 77ad 94e7 821d d7f2 e6c7 b335 dfdf cd5b 3960 d5af 2708 7f36 72c1 ab27 0fb5 291f 9587 3160 65c0 03ed 4ee5 b106 3d50 07'));
    igual(['set-cookie', 'foo=ASDJKHQKBZXOQWEOPIUAXQWEOIU; max-age=3600; version=1'], $tres[5], 'C.6.3');
    igual(215, $d->ocupado);
}

function prueba_hpack_lo_codificado_se_decodifica_igual(): void
{
    $campos = [[':status', '200'], [':status', '413'], ['content-type', 'text/plain; charset=utf-8'], ['x-propia', str_repeat('ñ', 200)], ['', '']];
    igual($campos, (new Hpack())->decodificar(Hpack::codificar($campos)));
    igual("\x08\x03413", Hpack::codificar([[':status', '413']]), ':status sin índice exacto va con nombre indexado y sin indexar');
}

function prueba_h2_015_indice_fuera_de_la_tabla(): void
{
    igual(Http2::COMPRESION, codigo_de_fallo(fn() => (new Hpack())->decodificar("\xbe")));
    igual(Http2::COMPRESION, codigo_de_fallo(fn() => (new Hpack())->decodificar("\x80")), 'el índice 0 tampoco vale');
    igual(Http2::COMPRESION, codigo_de_fallo(fn() => (new Hpack())->decodificar("\x7e\x01a")), 'ni como nombre de un literal');
}

function prueba_h2_016_eos_dentro_de_una_cadena(): void
{
    igual(Http2::COMPRESION, codigo_de_fallo(fn() => (new Hpack())->decodificar("\x00\x81a\x84\xff\xff\xff\xff")), 'EOS');
    igual(Http2::COMPRESION, codigo_de_fallo(fn() => Hpack::descomprimir("\xf1\xe3\xc2\xe5\xf2\x3a\x6b\xa0\xab\x90\xf4\xff\xff")), 'relleno de ocho bits');
    igual(Http2::COMPRESION, codigo_de_fallo(fn() => Hpack::descomprimir("\x00")), 'relleno de ceros');
}

function prueba_h2_039_la_lista_que_se_expande_al_descomprimirse(): void
{
    $bloque = "\x40\x03big\x7f\xe9\x06" . str_repeat('a', 1000) . str_repeat("\xbe", 100);
    igual(Http2::CALMA, codigo_de_fallo(fn() => (new Hpack(4096, 2048))->decodificar($bloque)));
}

function prueba_h2_050_mas_de_256_campos_con_cookies_partidas(): void
{
    $bloque = fn(int $campos) => "\x40\x06cookie\x03a=1" . str_repeat("\xbe", $campos - 1);
    igual(Hpack::CAMPOS, count((new Hpack(4096, 1 << 20))->decodificar($bloque(256))), '256 sí');
    igual(Http2::CALMA, codigo_de_fallo(fn() => (new Hpack(4096, 1 << 20))->decodificar($bloque(257))), '257 no');
}

function prueba_h2_051_el_tope_de_lista_se_mira_campo_a_campo(): void
{
    $d = new Hpack(4096, 3 * 34);
    igual(3, count($d->decodificar("\x40\x01a\x01b\xbe\xbe")), 'lo anunciado cabe');
    igual(Http2::CALMA, codigo_de_fallo(fn() => $d->decodificar("\xbe\xbe\xbe\xbe")), 'un campo más no');
}

function prueba_hpack_las_actualizaciones_de_tabla_tienen_su_sitio_y_su_tope(): void
{
    igual([[':method', 'GET']], (new Hpack())->decodificar("\x20\x82"), 'al principio sí');
    igual([[':method', 'GET']], (new Hpack())->decodificar("\x20\x3f\xe1\x1f\x82"), 'varias seguidas también');
    igual(Http2::COMPRESION, codigo_de_fallo(fn() => (new Hpack(256))->decodificar("\x3f\xe1\x1f")), '4096 > 256');
    igual(Http2::COMPRESION, codigo_de_fallo(fn() => (new Hpack())->decodificar("\x82\x20")), 'al final no');
    $d = new Hpack();
    $d->decodificar(hex('8286 8441 0f77 7777 2e65 7861 6d70 6c65 2e63 6f6d'));
    $d->decodificar("\x20");
    igual([0, []], [$d->ocupado, $d->tabla], 'reducir a 0 desaloja en el acto');
}

function prueba_hpack_un_entero_o_una_cadena_cortados_no_cuelgan(): void
{
    igual(Http2::COMPRESION, codigo_de_fallo(fn() => (new Hpack())->decodificar("\x7f" . str_repeat("\xff", 20))));
    igual(Http2::COMPRESION, codigo_de_fallo(fn() => (new Hpack())->decodificar("\x7f")));
    igual(Http2::COMPRESION, codigo_de_fallo(fn() => (new Hpack())->decodificar("\x00\x05ab")));
    igual(Http2::COMPRESION, codigo_de_fallo(fn() => (new Hpack())->decodificar("\x00")));
}
