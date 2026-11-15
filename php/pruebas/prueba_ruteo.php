<?php

use Cero\NoPermitido;
use Cero\Patron;
use Cero\Router;

function accion(string $nombre): Closure
{
    return fn() => $nombre;
}

function usuarios(): Router
{
    return (new Router())
        ->agregar('GET', '/usuarios', accion('lista'))
        ->agregar('GET', '/usuarios/nuevo', accion('form'))
        ->agregar('GET', '/usuarios/{id}', accion('uno'))
        ->agregar('GET', '/usuarios/{id}/posts/{slug}', accion('post'))
        ->agregar('POST', '/usuarios', accion('creado'))
        ->agregar('DELETE', '/usuarios/{id}', accion('borrado'));
}

function prueba_rut_001_mismo_numero_de_segmentos(): void
{
    igual([], (new Patron('/'))->casar('/'));
    igual(null, (new Patron('/'))->casar('/a'));
    $patron = new Patron('/usuarios/{id}');
    cierto($patron->casar('/usuarios/7') !== null, 'casa con dos segmentos');
    igual(null, $patron->casar('/usuarios/7/x'), 'con uno de más');
    igual(null, $patron->casar('/usuarios'), 'con uno de menos');
    igual(null, $patron->casar('/clientes/7'), 'con otro literal');
}

function prueba_rut_002_variable_por_su_nombre(): void
{
    igual(['id' => '7'], (new Patron('/usuarios/{id}'))->casar('/usuarios/7'));
}

function prueba_rut_003_varias_variables(): void
{
    igual(['x' => '1', 'y' => '2'], (new Patron('/a/{x}/b/{y}'))->casar('/a/1/b/2'));
}

function prueba_rut_004_barra_final(): void
{
    $patron = new Patron('/a/{n}');
    igual($patron->casar('/a/7'), $patron->casar('/a/7/'));
    igual(['n' => '7'], (new Patron('/a/{n}/'))->casar('/a/7'));
}

function prueba_rut_005_comodin_final(): void
{
    $patron = new Patron('/estaticos/*');
    igual('css/a.css', $patron->casar('/estaticos/css/a.css')['*']);
    igual('a.css', $patron->casar('/estaticos/a.css')['*']);
    igual(null, $patron->casar('/estaticos'), 'el comodín pide al menos un segmento');
}

function prueba_rut_006_comodin_en_medio_falla_al_construir(): void
{
    lanza(InvalidArgumentException::class, fn() => new Patron('/a/*/b'));
    lanza(InvalidArgumentException::class, fn() => (new Router())->agregar('GET', '/a/*/b', accion('x')), 'al registrar');
}

function prueba_rut_007_patron_mal_formado_falla_al_construir(): void
{
    foreach (['/a/{id', '/a/id}', '/a/{}', '/a/{i{d}', 'sin-barra', '/a//b'] as $malo) {
        lanza(InvalidArgumentException::class, fn() => new Patron($malo), $malo);
    }
}

function prueba_rut_008_literal_gana_a_variable(): void
{
    $router = usuarios();
    igual('form', ($router->resolver('GET', '/usuarios/nuevo')->accion)());
    igual('uno', ($router->resolver('GET', '/usuarios/otro')->accion)());
    $alreves = (new Router())->agregar('GET', '/u/{id}', accion('uno'))->agregar('GET', '/u/nuevo', accion('form'));
    igual('form', ($alreves->resolver('GET', '/u/nuevo')->accion)(), 'el orden de registro no importa');
    $comodin = (new Router())->agregar('GET', '/a/*', accion('resto'))->agregar('GET', '/a/b/{c}', accion('c'));
    igual('c', ($comodin->resolver('GET', '/a/b/x')->accion)(), 'el literal del segundo segmento pesa más que el comodín');
}

function prueba_rut_008_el_literal_de_otro_verbo_no_tapa_la_variable(): void
{
    $router = (new Router())->agregar('GET', '/u/{id}', accion('uno'))->agregar('DELETE', '/u/nuevo', accion('borrar'));
    igual('uno', ($router->resolver('GET', '/u/nuevo')->accion)());
}

function prueba_rut_009_sin_ruta_y_verbo_no_admitido_se_distinguen(): void
{
    $router = usuarios();
    igual(null, $router->resolver('GET', '/nada'));
    cierto($router->resolver('PUT', '/usuarios') instanceof NoPermitido, 'PUT /usuarios es 405');
}

function prueba_rut_010_enumera_los_verbos_admitidos(): void
{
    igual(['DELETE', 'GET', 'HEAD'], usuarios()->resolver('PUT', '/usuarios/7')->verbos);
}

function prueba_rut_011_head_se_resuelve_contra_get(): void
{
    $resuelto = usuarios()->resolver('HEAD', '/usuarios/7');
    igual('uno', ($resuelto->accion)());
    igual(['id' => '7'], $resuelto->variables);
}

function prueba_ruta_duplicada_falla_al_registrar(): void
{
    lanza(InvalidArgumentException::class, fn() => usuarios()->agregar('GET', '/usuarios/{id}/', accion('x')));
}
