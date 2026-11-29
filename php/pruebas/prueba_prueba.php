<?php

use Cero\Peticion;
use Cero\Servidor;
use Cero\Sesion;
use function Cero\{json, prueba, servidor};

function app_de_prueba(): Servidor
{
    return servidor()->registro(fn() => null)
        ->get('/', fn() => ['hola' => 'mundo', 'lista' => [1, 2.5, ['x' => 'y']]])
        ->post('/eco', fn(Peticion $p) => json($p->json(), 201))
        ->post('/form', fn(Peticion $p) => \Cero\de_formulario($p->cuerpo, 'nombre') ?? 'sin nombre')
        ->get('/cabecera', fn(Peticion $p) => $p->cabecera('x-quien') ?? 'nadie')
        ->get('/entrar', function (Sesion $s) {
            $s->poner('usuario', 'ana');
            return 'dentro';
        })
        ->get('/quien', fn(?Sesion $s) => $s?->leer('usuario') ?? 'nadie')
        ->get('/salir', fn(?Sesion $s) => $s?->invalidar())
        ->get('/falla', fn() => throw new RuntimeException('secreto'));
}

function prueba_cliente_lee_estado_cabeceras_y_json(): void
{
    $r = prueba(app_de_prueba())->get('/');
    igual(200, $r->estado());
    igual('application/json', $r->cabecera('Content-Type'));
    igual('mundo', $r->json('hola'));
    igual('y', $r->json('lista.2.x'));
    igual(null, $r->json('no.esta'));
    $r->es(200)->tipo('application/json')->contiene('mundo')->vale('lista.0', 1)->vale('lista.1', 2.5)->vale('lista.0', 1.0);
}

function prueba_cliente_manda_json_formulario_y_cabeceras(): void
{
    $cliente = prueba(app_de_prueba());
    $cliente->post('/eco', ['a' => 'ñ', 'b' => [1]])->es(201)->vale('a', 'ñ')->vale('b.0', 1);
    $cliente->formulario('/form', ['nombre' => 'ana maría'])->es(200)->contiene('ana maría');
    $cliente->cabecera('X-Quien', 'luis')->get('/cabecera')->contiene('luis');
    $cliente->get('/nada')->es(404);
    $cliente->get('/falla')->es(500)->contiene('error interno en GET /falla');
}

function prueba_cliente_lee_un_estatico_grande_entero(): void
{
    $carpeta = sys_get_temp_dir() . '/cero-prueba-' . bin2hex(random_bytes(4));
    mkdir($carpeta);
    $contenido = random_bytes(300000);
    file_put_contents("$carpeta/a.bin", $contenido);
    try {
        $r = prueba(servidor()->estaticos('/s', $carpeta))->get('/s/a.bin')->es(200);
        igual($contenido, $r->cuerpo(), 'el cuerpo llega entero');
    } finally {
        unlink("$carpeta/a.bin");
        rmdir($carpeta);
    }
}

function prueba_cliente_guarda_la_galleta_de_sesion_entre_peticiones(): void
{
    $cliente = prueba(app_de_prueba());
    $cliente->get('/quien')->contiene('nadie');
    $cliente->get('/entrar')->fija('cero_sid');
    cierto($cliente->galleta('cero_sid') !== null, 'el cliente guarda la galleta');
    $cliente->get('/quien')->contiene('ana');
    $cliente->get('/salir')->es(204);
    igual(null, $cliente->galleta('cero_sid'), 'Max-Age=0 borra la galleta');
    $cliente->get('/quien')->contiene('nadie');
}

function prueba_cliente_falla_con_un_mensaje_que_dice_que_paso(): void
{
    $r = prueba(app_de_prueba())->get('/nada');
    foreach ([
        fn() => $r->es(200),
        fn() => $r->tipo('application/json'),
        fn() => $r->trae('X-No', 'si'),
        fn() => $r->contiene('mundo'),
        fn() => $r->vale('a', 1),
        fn() => $r->fija('cero_sid'),
    ] as $afirmacion) {
        try {
            $afirmacion();
            throw new Fallo('la afirmación tenía que fallar');
        } catch (AssertionError $fallo) {
            cierto(str_starts_with($fallo->getMessage(), 'GET /nada: se esperaba '), $fallo->getMessage());
            cierto(str_contains($fallo->getMessage(), 'estado: 404'), 'el mensaje lleva el estado');
        }
    }
    lanza(AssertionError::class, fn() => prueba(app_de_prueba())->get('/')->vale('hola.x', 1), 'un camino que se sale del JSON');
}
