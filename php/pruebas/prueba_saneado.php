<?php

use function Cero\sanear_html;
use function Cero\sanear_nombre;
use function Cero\sanear_texto;

const ATAQUES = [
    '<script>alert(1)</script>',
    '<SCRIPT SRC=//x.pe/a.js></SCRIPT>',
    '<script>alert(1)',
    '<scr<script>ipt>alert(1)</script>',
    '<img src=x onerror=alert(1)>',
    '<img/onerror=alert(1) src=x>',
    '<IMG SRC=x OnErRoR=alert(1)>',
    '<svg onload=alert(1)>',
    '<body onload=alert(1)>',
    '<a href="javascript:alert(1)">x</a>',
    "<a href=\" JaVa\tScRiPt:alert(1)\">x</a>",
    '<a href="&#106;avascript:alert(1)">x</a>',
    '<a href="&#106avascript:alert(1)">x</a>',
    '<a href="java&#x0A;script:alert(1)">x</a>',
    '<a href="javascript&colon;alert(1)">x</a>',
    '<a href=javascript:alert(1)>x</a>',
    '<a href="https://ok.pe" href="javascript:alert(1)">x</a>',
    '<iframe srcdoc="<script>alert(1)</script>"></iframe>',
    '<iframe><iframe></iframe><script>alert(1)</script></iframe>',
    "<style>@import 'javascript:alert(1)';</style>",
    '<object data="javascript:alert(1)"></object>',
    '<embed src="javascript:alert(1)">',
    '<noscript><p title="</noscript><img src=x onerror=alert(1)>"></noscript>',
    '<math><a xlink:href="javascript:alert(1)">x</a></math>',
    '<div style="background:url(javascript:alert(1))">x</div>',
    '<!--<script>alert(1)</script>-->',
    '<!--><script>alert(1)</script>',
    '<b onclick=alert(1)',
    '<svg><style><img src=x onerror=alert(1)></style></svg>',
    '<form><math><mtext></form><form><mglyph><style></math><img src onerror=alert(1)>',
    '<<b></b>script>alert(1)<<b></b>/script>',
    '<<b>img src=x onerror=alert(1)>',
    '<<script>script>alert(1)<</script>/script>',
    '&lt;script&gt;alert(1)&lt;/script&gt;',
    '<a title="x" onmouseover="alert(1)">x</a>',
    '<p/onclick=alert(1)>x</p>',
    "<b\x00 onclick=alert(1)>x</b>",
    '<a href="x" title=\'"><script>alert(1)</script>\'>x</a>',
];

const PERMITIDAS = ['p', 'b', 'i', 'em', 'strong', 'a', 'ul', 'ol', 'li', 'br', 'code', 'pre', 'blockquote', 'div', 'span'];

function etiquetas_de(string $html): array
{
    preg_match_all('/<\/?([a-zA-Z][^\s\/>]*)([^>]*)>/', $html, $m, PREG_SET_ORDER);
    return array_map(fn($e) => [strtolower($e[1]), $e[2]], $m);
}

function prueba_seg_023_elimina_script_style_e_iframe(): void
{
    igual('hola  mundo', sanear_html('hola <script>alert(1)</script> mundo'));
    igual('ab', sanear_html('a<style>body{}</style>b'));
    igual('ab', sanear_html('a<iframe src=x></iframe>b'));
    igual('ab', sanear_html('a<SCRIPT>x</ScRiPt >b'));
}

function prueba_seg_023_elimina_manejadores_y_javascript(): void
{
    igual('<div>x</div>', sanear_html('<div onclick="malo()">x</div>'));
    igual('<a>x</a>', sanear_html('<a href="javascript:malo()">x</a>'));
}

function prueba_seg_023_ninguna_variante_deja_algo_ejecutable(): void
{
    foreach (ATAQUES as $ataque) {
        $limpio = sanear_html($ataque);
        cierto(!preg_match('/<(?!\/?(?:' . implode('|', PERMITIDAS) . ')[\s>])/i', $limpio), "solo etiquetas de la lista: $ataque => $limpio");
        foreach (etiquetas_de($limpio) as [$etiqueta, $atributos]) {
            preg_match_all('/\s([^\s=]+)="([^"]*)"/', $atributos, $pares, PREG_SET_ORDER);
            igual(trim($atributos), implode(' ', array_map(fn($p) => trim($p[0]), $pares)), "atributos bien formados: $limpio");
            foreach ($pares as [, $nombre, $valor]) {
                cierto($etiqueta === 'a' && in_array($nombre, ['href', 'title'], true), "atributo $nombre en $etiqueta: $limpio");
                $crudo = preg_replace('/[\x00-\x20]/', '', html_entity_decode($valor, ENT_QUOTES | ENT_HTML5));
                $esquema = preg_match('/^([a-z][a-z0-9+.-]*):/i', $crudo, $e) ? strtolower($e[1]) : null;
                cierto($nombre !== 'href' || in_array($esquema, [null, 'http', 'https', 'mailto'], true), "href inocuo: $limpio");
            }
        }
    }
}

function prueba_seg_023_solo_pasa_lo_que_esta_en_la_lista(): void
{
    foreach ([
        '<form action="https://evil.pe"><input type=password name=clave></form>' => ['<form', '<input', 'action=', 'name='],
        '<img name=getElementById src=x>' => ['<img', 'name='],
        '<p id=config class=x>hola</p>' => ['id=', 'class='],
        '<div style="position:fixed">x</div>' => ['style='],
        '<a href="data:text/html;base64,PHNjcmlwdD4=">x</a>' => ['data:', 'href='],
        '<a href="vbscript:msgbox(1)">x</a>' => ['vbscript', 'href='],
        '<template><p>dentro</p></template>' => ['<template', 'dentro'],
        '<math><mi>secreto</mi></math>' => ['<math', 'secreto'],
    ] as $abuso => $rastros) {
        $limpio = strtolower(sanear_html($abuso));
        foreach ($rastros as $rastro) {
            cierto(!str_contains($limpio, $rastro), "$abuso deja $rastro: $limpio");
        }
    }
}

function prueba_seg_024_conserva_el_marcado_inocuo(): void
{
    foreach ([
        '<p><b>hola</b></p>',
        '<ul><li>uno</li><li><i>dos</i></li></ul>',
        '<a href="https://x.pe/?a=1&amp;b=2" title="t">enlace</a>',
        'uno<br>dos',
        '<blockquote><p><em>a</em> <strong>b</strong></p></blockquote>',
        '<pre><code>x = 1</code></pre>',
        '<ol><li>uno</li></ol><div><span>x</span></div>',
        'a &amp; b &lt; c',
        'texto sin marcado, con ñ y acentos: é',
    ] as $inocuo) {
        igual($inocuo, sanear_html($inocuo));
    }
}

function prueba_seg_024_los_enlaces_seguros_se_quedan(): void
{
    foreach (['https://x.pe/a', 'http://x.pe', 'mailto:ana@x.pe', '/relativo', 'otra.html', '#ancla', '?q=1:2'] as $destino) {
        igual("<a href=\"$destino\">x</a>", sanear_html("<a href=\"$destino\">x</a>"));
    }
}

function prueba_seg_024_una_comilla_suelta_no_se_lleva_el_resto(): void
{
    igual('<a href="/o&apos;neil">link</a> <p>resto</p>', sanear_html("<a href=/o'neil>link</a> <p>resto</p>"));
    igual('<p>Hola</p><p>mundo</p>', sanear_html('<p class=x"y>Hola</p><p>mundo</p>'));
    igual('<b>x</b>y', sanear_html('<b "a" \'b\'>x</b>y'));
}

function prueba_seg_024_una_etiqueta_con_demasiados_atributos_se_quita_y_su_texto_se_queda(): void
{
    $atributos = fn(int $n) => implode(' ', array_map(fn($i) => "data-a$i=\"v\"", range(1, $n)));
    igual('<div>32</div>', sanear_html('<div ' . $atributos(32) . '>32</div>'));
    igual('100<p>sigue</p>', sanear_html('<div ' . $atributos(100) . '>100</div><p>sigue</p>'));
    $limpio = sanear_html('<b ' . str_repeat('"a" ', 70) . '><script>alert(1)</script>x</b>');
    cierto(!str_contains($limpio, 'a&quot;') && !str_contains($limpio, '"a"') && !str_contains($limpio, 'alert'), "sin rastro de la etiqueta: $limpio");
}

function prueba_seg_024_de_la_etiqueta_peligrosa_solo_quita_lo_peligroso(): void
{
    igual('<p>hola</p>', sanear_html('<p onclick="x()" class="c">hola</p>'));
    igual('t<p>x</p>', sanear_html('<section><h1>t</h1><p>x</p></section>'));
    igual('<a title="t">y</a>', sanear_html('<a href="javascript:x()" title="t">y</a>'));
    igual('<b>x</b>', sanear_html('<B>x</B>'));
}

function prueba_seg_024_la_salida_siempre_esta_equilibrada(): void
{
    igual('<b>sin cerrar</b>', sanear_html('<b>sin cerrar'));
    igual('<div><p><a href="/x">y</a></p></div>', sanear_html('<div><p><a href="/x">y'));
    igual('<b></b>suelto', sanear_html('<b/>suelto'));
    igual('hola', sanear_html('</div>hola</p>'));
    igual('<b><i>x</i></b>y', sanear_html('<b><i>x</b>y</i>'));
    foreach ([...ATAQUES, '<p><b>a<i>b</p>c</b>', '</a></a><a>'] as $entrada) {
        $pila = [];
        $limpio = sanear_html($entrada);
        preg_match_all('/<(\/?)([a-z]+)/', $limpio, $m, PREG_SET_ORDER);
        foreach ($m as [, $cierre, $etiqueta]) {
            if ($etiqueta === 'br') {
                continue;
            }
            if ($cierre === '') {
                $pila[] = $etiqueta;
            } else {
                igual($etiqueta, array_pop($pila), "cierre en orden: $limpio");
            }
        }
        igual([], $pila, "todo cerrado: $limpio");
    }
}

function prueba_seg_024_la_profundidad_tiene_tope(): void
{
    $salida = sanear_html(str_repeat('<div>', 1000) . 'x' . str_repeat('</div>', 1000));
    cierto(substr_count($salida, '<div>') <= 100, 'como mucho cien niveles');
    igual(substr_count($salida, '<div>'), substr_count($salida, '</div>'));
    cierto(str_contains($salida, 'x'), 'el texto se queda');
}

function prueba_seg_023_una_entrada_hostil_de_un_mega_es_lineal(): void
{
    $medir = function (string $entrada): float {
        $inicio = hrtime(true);
        sanear_html($entrada);
        return (hrtime(true) - $inicio) / 1e9;
    };
    foreach ([
        'abiertas y cierres cruzados' => fn($n) => str_repeat('<b>', $n) . str_repeat('</i>', intdiv($n, 2)),
        'anidado' => fn($n) => str_repeat('<div>', $n) . str_repeat('</div>', $n),
        'menores sueltos' => fn($n) => str_repeat('<a<', $n),
        'comillas sin cerrar' => fn($n) => str_repeat('<a title="', $n),
        'comentarios sin cerrar' => fn($n) => str_repeat('<!--', $n),
        'scripts sin cerrar' => fn($n) => str_repeat('<script>', $n),
        'cierres de más' => fn($n) => '<b>' . str_repeat('</b></i>', $n),
    ] as $que => $hacer) {
        $chico = $medir($hacer(20000));
        $grande = $medir($hacer(200000));
        cierto($grande < 1.5, "$que: {$grande} s");
        cierto($grande < 25 * max($chico, 0.002), "$que: diez veces más entrada cuesta {$chico} s frente a {$grande} s");
    }
}

function prueba_seg_023_un_comentario_o_un_texto_enorme_no_agotan_pcre(): void
{
    igual('a', sanear_html('a<!--' . str_repeat('x', 4 << 20)));
    igual('ab', sanear_html('a<!--' . str_repeat('-', 4 << 20) . '-->b'));
    igual(4 << 20, strlen(sanear_html(str_repeat('x', 4 << 20))));
    cierto(str_ends_with(sanear_html('<a title="' . str_repeat('x', 4 << 20) . '">y'), 'xxx">y</a>'), 'un atributo de 4 MiB');
}

function prueba_seg_023_una_etiqueta_enorme_no_se_lleva_el_resto(): void
{
    $limpio = sanear_html('<p>antes</p><b ' . str_repeat('"a"', 500000) . '><p>después</p>');
    cierto(str_starts_with($limpio, '<p>antes</p>'), 'lo de antes se queda');
    cierto(str_contains($limpio, '<p>después</p>'), 'lo de después también');
    cierto(!preg_match('/<(?!\/?(p|b)>)/', $limpio), "y no deja marcado: " . substr($limpio, 0, 80));
}

function prueba_seg_023_el_cierre_de_script_es_el_nombre_entero(): void
{
    igual('', sanear_html('<script>a</scriptx>evil()</script>'));
    igual('b', sanear_html('<script>a</script >b'));
    igual('b', sanear_html('<style>a</STYLE/>b'));
    igual('', sanear_texto('<script>a</scriptx>evil()'));
    $inicio = hrtime(true);
    sanear_html('<script>' . str_repeat('</scriptx', 500000));
    cierto((hrtime(true) - $inicio) / 1e9 < 1, 'buscar el cierre sigue siendo lineal');
}

function prueba_seg_025_quita_toda_etiqueta(): void
{
    igual('hola mundo', sanear_texto('<p>hola <b>mundo</b></p>'));
}

function prueba_seg_025_no_deja_rastro_de_script(): void
{
    igual('texto', sanear_texto('<script>alert(1)</script>texto'));
    igual('ad', sanear_texto('a<style>b{}</style><iframe>c</iframe>d'));
    igual('antes', sanear_texto('antes<script>alert(1)'));
}

function prueba_seg_025_ninguna_variante_deja_etiquetas(): void
{
    foreach (ATAQUES as $ataque) {
        cierto(!str_contains(sanear_texto($ataque), '<'), "sin '<': $ataque");
    }
}

function prueba_seg_025_lo_que_queda_no_se_vuelve_a_juntar_en_etiquetas(): void
{
    igual('&lt;script&gt;alert(1)&lt;/script&gt;', sanear_texto('<<b></b>script>alert(1)<<b></b>/script>'));
    igual('&lt;script&gt;x&lt;/script&gt;', sanear_texto('&lt;script&gt;x&lt;/script&gt;'));
    igual('a &amp; b &gt; c', sanear_texto('a &amp; b > c'));
}

function prueba_seg_026_quita_rutas_y_separadores_de_los_dos_sistemas(): void
{
    igual('passwd', sanear_nombre('../../etc/passwd'));
    igual('a.txt', sanear_nombre('C:\\temp\\a.txt'));
    igual('a.dll', sanear_nombre('..\\..\\windows/system32\\a.dll'));
    igual('archivo', sanear_nombre('/etc/'));
}

function prueba_seg_026_nunca_devuelve_un_nombre_vacio(): void
{
    foreach (['', '...', '..', '.', '/', '\\', '   ', "\0", '../', "\xff\xfe"] as $nombre) {
        igual('archivo', sanear_nombre($nombre), bin2hex($nombre));
    }
}

function prueba_seg_026_limpia_lo_raro_y_deja_lo_normal(): void
{
    igual('in_forme_rm_-rf.pdf', sanear_nombre('in forme;rm -rf.pdf'));
    igual('informe_2026.pdf', sanear_nombre('informe_2026.pdf'));
    igual('a.txt_oculto', sanear_nombre('a.txt:oculto'));
    igual('bashrc', sanear_nombre('.bashrc'));
    igual('a_o.txt', sanear_nombre('año.txt'));
    igual(255, strlen(sanear_nombre(str_repeat('a', 1000) . '.pdf')));
    igual('año_informe.csv', sanear_nombre('año informe.csv', true), 'con unicode se quedan las letras');
    $largo = sanear_nombre(str_repeat('ñ', 300), true);
    cierto(strlen($largo) <= 255 && preg_match('//u', $largo) === 1, 'el corte no parte un carácter');
    igual('a_b.txt', sanear_nombre("a\xffb.txt", true), 'un nombre que no es UTF-8 cae a ASCII');
    igual('archivo.pdf', sanear_nombre('日本語.pdf'), 'sin nada en ASCII queda la extensión');
    igual('日本語.pdf', sanear_nombre('日本語.pdf', true));
}

function prueba_seg_026_nombres_reservados_de_windows(): void
{
    igual('_CON', sanear_nombre('CON'));
    igual('_nul.txt', sanear_nombre('nul.txt'));
    igual('_com1.log', sanear_nombre('com1.log'));
    igual('console.txt', sanear_nombre('console.txt'));
}
