# Cero en PHP

Quinta implementación del contrato de [`spec/`](../spec). Como las demás, no es una traducción del
código de otro lenguaje: la referencia son los requisitos numerados, y el juez son los mismos
vectores de conformidad, bytes sobre un socket que no saben en qué lenguaje está escrito quien
responde.

**Estado: hito 2.** HTTP/1.1, ruteo y despacho. **23 de 23 vectores del banco**, 3 de 3 ataques
de HTTP/1.1, 96 pruebas propias y 58 requisitos citados en ellas.

| Hito | Qué cubre | Estado |
|---|---|---|
| 1 | HTTP/1.1, plazos y topes, ruteo y forma de la respuesta | 23 de 23 vectores · 3 de 3 ataques · `HTTP-001`–`HTTP-026`, `RUT-001`–`RUT-013`, `RUT-019`–`RUT-021`, `RUT-023`–`RUT-026` |
| 2 | Vinculación por tipo, descargas, middleware, manejadores de error, manejador por defecto y dependencias | `RUT-014`–`RUT-018`, `RUT-022`, `RUT-027`–`RUT-031`, `RUT-035` |

Solo PHP 8.5 en la línea de órdenes y lo que trae dentro (`json`, `pcre`, los *streams*). Ni
Composer, ni PHPUnit, ni php-fpm, ni Apache, ni `php -S`: Cero trae su propio servidor, como en los
otros lenguajes.

## Empezar en PHP

Con el repositorio clonado, la carpeta `php/` es todo el framework. `cero.php` carga sus ocho
archivos:

```php
<?php

require __DIR__ . '/../../php/cero.php';

use Cero\Peticion;
use Cero\Respuesta;
use Cero\Servidor;

Servidor::vacio()
    ->get('/', fn() => ['hola' => 'mundo'])
    ->get('/saludo/{nombre}', fn(Peticion $p) => ['saludo' => 'hola, ' . $p->variable('nombre')])
    ->post('/eco', fn(Peticion $p) => Respuesta::json($p->json()))
    ->escuchar((int) (getenv('PUERTO') ?: 8080));
```

```bash
php app.php
curl 127.0.0.1:8080/saludo/ana     # {"saludo":"hola, ana"}
```

`get`, `post`, `put`, `delete` y `patch` registran la ruta en una línea; `ruta($verbo, $patron,
$accion)` sirve para cualquier otro verbo. Un patrón mal escrito lanza `InvalidArgumentException`
al registrarlo, no al resolver (`RUT-006`, `RUT-007`). El ejemplo completo, con su prueba de punta a
punta y la memoria medida, está en [`ejemplos/php`](../ejemplos/php).

Una acción recibe la `Peticion` y devuelve:

| Devuelve | Sale como |
|---|---|
| una cadena | `text/plain; charset=utf-8` |
| un array o un objeto | JSON (`RUT-019`) |
| `null` | 204 (`RUT-020`) |
| una `Respuesta` | tal cual: `Respuesta::json`, `Respuesta::texto`, `Respuesta::redirigir` (`RUT-021`) o `new Respuesta($estado, $cabeceras, $cuerpo)` |

`$p->json()` lee el cuerpo con los objetos como `stdClass`, para que `{}` vuelva como `{}` y no como
`[]`; un JSON mal formado responde 400. Lanzar `new Rechazo(409, 'ya existe')` responde ese estado
con ese mensaje (`RUT-026`). Cualquier otra excepción responde 500 con `error interno en GET
/camino`, sin el mensaje de la excepción, que va al registro (`RUT-024`, `RUT-025`); el registro es
`STDERR` salvo que se pase otro con `->registro(fn(string $linea) => ...)`.

`escuchar` atiende solo en `127.0.0.1` salvo que se pida otra cosa con `->direccion('0.0.0.0')`.
Un puerto ocupado es una `RuntimeException` que lo dice.

## Despacho: tipos, middleware y errores

Una acción declara lo que necesita y Cero se lo da. La vinculación se arma una sola vez, al
registrar la ruta, con reflexión; un tipo que no se puede vincular falla ahí, no en cada petición.

```php
Servidor::vacio()
    ->usar(fn(Peticion $p, callable $siguiente) => $siguiente($p)->con('X-Capa', 'si'))
    ->get('/usuarios/{id}', fn(int $id, int $pagina = 1) => ['id' => $id, 'pagina' => $pagina])
    ->get('/yo', fn(#[Cabecera('X-Cuenta')] ?string $cuenta) => ['cuenta' => $cuenta])
    ->post('/altas', fn(Alta $alta) => ['nombre' => $alta->nombre])
    ->manejar(NoEncontrado::class, fn(NoEncontrado $e) => Respuesta::json(['error' => $e->getMessage()], 404))
    ->porDefecto(fn(Peticion $p) => Respuesta::texto('la aplicación de una sola página'));
```

- **Variables de ruta** (`{id}`): se convierten al tipo declarado, `int`, `float`, `bool` o
  `string`. Lo que no convierte —`abc`, `1.5` para un `int`, `1e999`, cifras de ancho completo— es
  400 (`RUT-014`, `RUT-015`).
- **Consulta:** un parámetro escalar que no es variable de ruta se lee de la consulta. Ausente toma
  su defecto; ausente y sin defecto es 400, salvo que admita `null`. `?filtro=` llega como cadena
  vacía, distinta de ausente (`RUT-016`).
- **Cuerpo JSON:** un parámetro de una clase se construye con el JSON del cuerpo, por los nombres
  del constructor. Los tipos se comprueban: un `int` no acepta `"30"` ni `true`, un campo que no
  admite `null` no lo acepta, un `float` acepta enteros. Falta un campo sin defecto, un tipo que no
  cuadra o un anidamiento de más de 64 niveles: 400 con el nombre del campo (`RUT-017`). Un campo
  con defecto lo puede fijar el cliente: para la entrada conviene una clase aparte.
- **Cabeceras:** `#[Cabecera('X-Nombre')]`; ausente queda en `null` (`RUT-018`).
- **La petición:** un parámetro `Peticion` la recibe tal cual.
- **Descargas:** `Respuesta::descarga($contenido, $nombre)` quita rutas, comillas, `;`, controles
  y caracteres de formato del nombre, y pone `filename*` en UTF-8 si hace falta (`RUT-022`).
  `Respuesta::redirigir` codifica lo que no es ASCII visible, así que no se puede inyectar una
  cabecera por `Location`.
- **Middleware:** `usar(fn(Peticion $p, callable $siguiente))` envuelve en el orden en que se
  declara, también los 404 (`RUT-028`, `RUT-029`). Un `Rechazo` lanzado ahí conserva su estado.
- **Errores:** `manejar(Clase::class, $manejador)` fija estado y cuerpo para esa excepción y sus
  hijas (`RUT-027`). Un manejador corre a lo sumo una vez; si falla, 500 sin su mensaje.
- **Por defecto:** `porDefecto` atiende lo no enrutado y pasa por el middleware, pero un verbo no
  admitido sigue siendo 405 (`RUT-030`, `RUT-031`).
- **Dependencias:** `Dependencias` registra fábricas, da una sola instancia por tipo, resuelve
  también por un contrato que el tipo implemente y detecta un ciclo con la cadena entera
  (`RUT-035`). De `RUT-032` a `RUT-034`, `RUT-036` y `RUT-037` no se citan: se retiran del contrato
  por no poderse observar desde fuera, igual que en C++ y Python.

## La decisión de concurrencia: un proceso, un bucle y `stream_select`

PHP en la línea de órdenes no tiene hilos. La extensión `parallel` pide un PHP compilado con ZTS y
no viene con el lenguaje, y php-fpm reparte peticiones entre procesos que mueren al terminar cada
una, que es justo lo contrario de un servidor propio. Quedaban tres caminos:

1. **Un proceso por conexión con `pcntl_fork`.** `pcntl` está en este PHP, pero no en Windows ni en
   todas las compilaciones, y cada conexión muda costaría un proceso entero, con su `fork` y su
   tabla de páginas.
2. **Varios procesos que comparten el oyente**, cada uno con su bucle. Es el camino para usar más de
   un núcleo, y también pide `pcntl`.
3. **Un solo proceso con un bucle de eventos** sobre `stream_socket_server` y `stream_select`, que
   son del núcleo de PHP y están en todas partes.

Se eligió el tercero. Cada conexión es un objeto `Conexion` con su búfer de entrada, su salida
pendiente y sus dos relojes, lectura y escritura. El bucle (`Servidor::vuelta`) solo mueve octetos:
espera con `stream_select` hasta que haya algo que leer o escribir o hasta el plazo más próximo,
escribe lo que el socket acepte, lee lo que haya y se lo da a la conexión. Todo lo demás —el parser,
los plazos, el 100-continue, las peticiones canalizadas— vive en `Conexion` y se prueba sin socket:
las pruebas le dan octetos y una hora inventada y miran lo que sale.

**El precio:** la acción corre dentro del bucle. Mientras una acción espera a una base de datos, el
proceso no atiende a nadie más. Para lo que el hito 1 tiene —responder JSON con lo que trae la
petición— no importa; para una aplicación con E/S lenta sí: medido, una acción con `sleep(3)`
retrasa 2,9 s un `GET /` que no tiene nada que ver. La respuesta es el camino 2: varios procesos con
el mismo bucle. Es una pregunta abierta, para medir, no una promesa. Por lo mismo no hay plazo para
la acción: PHP no puede interrumpirla sin matar el proceso entero.

`stream_select` está hecho sobre `select()`, que no ve descriptores por encima de 1024, y basta uno
solo en el conjunto para que falle siempre. No alcanza con contar conexiones: una aplicación que
tiene abiertos archivos o conexiones a la base de datos empuja los números hacia arriba. Por eso cada
conexión aceptada se prueba sola con un `stream_select` que no espera: si no se ve, recibe 503 y se
cierra antes de entrar al bucle. Si el oyente mismo no se ve, `escuchar` no arranca y lo dice. Y si
aun así `stream_select` falla, el bucle cierra las conexiones que no se ven y las vencidas, y sigue.
`maximoConexiones` sigue sin admitir más de 1000. En macOS el límite blando es 256 descriptores; si se
acaban, `accept` falla, el oyente se deja de mirar una décima de segundo y se vuelve a intentar.
La prueba lo arranca con `ulimit -n 40` y le abre 60 conexiones: al soltarlas vuelve a atender. En
macOS no se ha visto que el oyente haga girar el bucle sin la pausa; la pausa está por Linux, donde
no se ha medido todavía.

## Plazos y topes

| Límite | Defecto | Qué corta |
|---|---|---|
| `maximoConexiones` | 256 | la siguiente recibe 503 y se cierra |
| `plazoCabecera` | 10 s | la línea de petición y las cabeceras, en total: 408. Una conexión que no manda nada se cierra sin responder |
| `plazoCuerpo` | 60 s | el cuerpo entero, en total: 408 |
| `espera` | 30 s | sin que el cliente acepte un solo octeto de la respuesta: se cierra |
| `inactividad` | 10 s | keep-alive sin una petición nueva: se cierra sin responder (`HTTP-024`) |
| `limiteCuerpo` | 10 MiB | 413 y cierre, sin que corra la acción ni se espere al cuerpo (`HTTP-026`) |
| `memoria` | la mitad de `memory_limit`, o 512 MiB si es `-1` | 503 y cierre al cuerpo que ya no cabe en el proceso |

```php
Servidor::vacio()->plazos(espera: 30, inactividad: 10, cabecera: 10, cuerpo: 60)->topes(cuerpo: 10 << 20, conexiones: 256, memoria: 64 << 20);
```

Un valor de 0 o negativo en cualquiera es una `InvalidArgumentException` en `escuchar`, antes de
abrir el puerto (`HTTP-025`). `php conforme.php <puerto> <plazo en ms>` usa ese plazo como
`espera` y el doble como `inactividad`, que es como lo arranca `ataques.py`, y con 0 o negativo sale
con 2 sin llegar a escuchar.

La línea de petición y cada cabecera tienen un tope de 8 KiB, hay como mucho 100 cabeceras y la
cabeza entera no pasa de 64 KiB; pasarse es 431 (`HTTP-023`). Una línea de petición que no termina
recibe el 431 en cuanto pasa de 8 KiB, sin esperar al resto.

La memoria de **una conexión** está acotada por esos topes: mientras hay una respuesta pendiente, la
conexión no lee la siguiente petición, así que un cliente que canaliza sin leer no acumula
respuestas, y el socket le hace esperar. Un cuerpo por trozos se va decodificando según llega, sin
guardar los octetos crudos, y la memoria crece con lo que llega, no con lo que se anuncia.

La memoria del **proceso** necesita su propio tope, porque todas las conexiones viven en uno solo y
PHP lo mata sin remedio al pasar `memory_limit` (128 MiB por defecto en la línea de órdenes). Cada
conexión lleva la cuenta de lo que ocupa —lo que lleva leído, el cuerpo que anunció y lo que le
falta enviar— y un cuerpo que no cabe en el presupuesto recibe 503 en vez de tumbar a todos. El
cuerpo anunciado cuenta desde que se anuncia, aunque no haya llegado: así el presupuesto no se puede
desbordar, a cambio de que un cliente que anuncia y no manda ocupe su parte hasta `plazoCuerpo`.
Medido con 16 subidas de 10 MiB a la vez y `memory_limit` de 128 MiB: 6 se atienden, 10 reciben
503, el proceso queda en 91 MB y sigue respondiendo; antes de este tope moría a la décima.

La respuesta se escribe por partes, sin copiar el cuerpo junto a la cabecera. `espera` vuelve a
empezar cada 16 KiB enviados, no en cada escritura, así que un cliente que lee muy despacio sí puede
tener abierta una respuesta grande; es lo mismo que hace Java, que pone el plazo por escritura.

Una respuesta final con un estado fuera de 200–599, o una cabecera con un carácter de control que no
sea el tabulador, no se envía: la conexión recibe 500 con la ruta y se cierra.

Al rechazar una petición —400, 408, 413, 431, 501, 505— la respuesta lleva `Connection: close`, se
cierra la mitad de escritura y se descarta lo que el cliente siga mandando durante un segundo,
para que el cierre no llegue como un RST que se lleve la respuesta por delante.

## Las pruebas y el banco

No hay PHPUnit: `pruebas/correr.php` carga los `prueba_*.php`, corre cada función que empieza por
`prueba_` y cuenta. El ID del requisito va en el nombre de la función, por ejemplo
`prueba_rut_008_literal_gana_a_variable`, y `./cero verificar` cuenta los IDs distintos que
aparecen en `pruebas/`.

```bash
cd php
php pruebas/correr.php                       # las 96 pruebas propias
php conforme.php 8777 &                      # el servidor del banco
python3 ../spec/banco/correr.py 127.0.0.1 8777
python3 ../spec/banco/ataques.py --solo-http1 php conforme.php
```

`prueba_socket.php` arranca `conforme.php` en un proceso aparte y le habla por un socket de
`127.0.0.1`: un cliente que corta a mitad de una respuesta de 8 MiB, 50 conexiones mudas que no
retrasan a la siguiente, un cliente que no lee, el tope de conexiones, el puerto ocupado y los
descriptores agotados. Las demás llaman a `Conexion` y a `Servidor::responder` sin socket.

`ataques.py` corre los tres vectores de HTTP/1.1 (`HTTP-024` a `HTTP-026`) y marca los ocho de
HTTP/2 como «n/a»: esta implementación no habla h2, y h2spec tampoco aplica.

## Lo que falta

- **HTTP/2**, y con él `H2-001`–`H2-055`.
- **Sesiones** (`SES-001`–`SES-013`), **seguridad transversal** (`SEG-001`–`SEG-028`) y
  **observabilidad** (`OBS-001`–`OBS-023`).
- **Del ruteo:** la conversión de variables al tipo de la acción y su 400 (`RUT-014`, `RUT-015`),
  los defectos y las cabeceras vinculadas (`RUT-016`–`RUT-018`), el nombre de descarga saneado
  (`RUT-022`), el manejador de error (`RUT-027`), el middleware y el manejador por defecto
  (`RUT-028`–`RUT-031`) y el contenedor de dependencias (`RUT-032`–`RUT-037`).
- **Más de un núcleo:** varios procesos con el mismo bucle, y medir si compensa.
- **Un solo archivo:** PHP trae `Phar`, que es a PHP lo que `zipapp` a Python.
