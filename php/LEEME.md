# Cero en PHP

Quinta implementación del contrato de [`spec/`](../spec). Como las demás, no es una traducción del
código de otro lenguaje: la referencia son los requisitos numerados, y el juez son los mismos
vectores de conformidad, bytes sobre un socket que no saben en qué lenguaje está escrito quien
responde.

**Estado: hitos 1, 2, 3 y 5.** HTTP/1.1, ruteo y despacho, sesiones y observabilidad. **23 de 23
vectores del banco**, 3 de 3 ataques de HTTP/1.1, 180 pruebas propias y 94 requisitos citados en
ellas.

| Hito | Qué cubre | Estado |
|---|---|---|
| 1 | HTTP/1.1, plazos y topes, ruteo y forma de la respuesta | 23 de 23 vectores · 3 de 3 ataques · `HTTP-001`–`HTTP-026`, `RUT-001`–`RUT-013`, `RUT-019`–`RUT-021`, `RUT-023`–`RUT-026` |
| 2 | Vinculación por tipo, descargas, middleware, manejadores de error, manejador por defecto y dependencias | `RUT-014`–`RUT-018`, `RUT-022`, `RUT-027`–`RUT-031`, `RUT-035` |
| 3 | Sesiones en memoria o en SQLite, rotación, caducidad y escrituras que no se pierden | `SES-001`–`SES-013` |
| 5 | Salud, registro por niveles, métricas de Prometheus y acceso en CLF | `OBS-001`–`OBS-023` |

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
- **Seguridad transversal** (`SEG-001`–`SEG-028`).
- **Más de un núcleo:** varios procesos con el mismo bucle, y medir si compensa.
- **Un solo archivo:** PHP trae `Phar`, que es a PHP lo que `zipapp` a Python.

## Hito 3: sesiones

`SES-001`–`SES-013`, en `pruebas/prueba_sesion.php`, que corre sola con `php pruebas/correr.php
pruebas/prueba_sesion.php`. `SES-011` y `SES-013` se retiran del contrato por no poderse observar
desde fuera; aquí se citan porque las pruebas sí los ven, como en Python.

```php
Servidor::vacio()
    ->sesiones(new Tabla(__DIR__ . '/sesiones.db'))
    ->post('/entrar', function (Sesion $s) {
        $s->rotar();
        $s->poner('usuario', 'ana');
        return 'dentro';
    })
    ->get('/yo', fn(?Sesion $s) => $s?->leer('usuario') ?? 'nadie')
    ->post('/salir', fn(?Sesion $s) => $s?->invalidar());
```

- **Pedirla.** Un parámetro `Sesion` la abre si no hay; `?Sesion` da la que trae la cookie o `null`.
  Desde la petición: `$p->sesion()` y `$p->abrirSesion()`. Una petición que no la pide no toca el
  almacén.
- **Nace al guardarse con algo dentro.** Abrir una sesión no escribe nada: la fila aparece cuando la
  respuesta sale y la sesión tiene al menos un atributo, y solo entonces va la cookie. Cien `GET`
  que abren una sesión y no escriben nada no ocupan memoria ni filas.
- **El identificador** son 32 octetos de `random_bytes` en hexadecimal, 64 caracteres. Se toma la
  primera `cero_sid` con esa forma exacta, con comillas o sin ellas; una mal formada se salta y no
  tapa a la siguiente, y nada más llega al almacén (`SES-001`, `SES-002`). Un choque se vuelve a
  sortear al guardar (`SES-003`).
- **Los atributos** son cadenas UTF-8: `poner`, `leer`, `quitar` y `todos`. Una clave o un valor que
  no es UTF-8 válido lanza `InvalidArgumentException` en `poner`, antes de tocar nada; sin manejador
  es un 500 normal y la sesión no se guarda. `todos()` devuelve un objeto, para que la clave `'1'`
  siga siendo la cadena `"1"` y una sesión vacía salga como `{}`. Se guardan en JSON, nunca con
  `serialize`.
- **Invalidar** borra la fila en el acto; leer, escribir o rotar después lanza `SesionInvalidada`, y
  otra vista que guarde más tarde no la resucita: se entera de que murió (`SES-004`, `SES-006`). La
  respuesta lleva la cookie vacía con `Max-Age=0`, para que el navegador la olvide.
- **Rotar** solo sortea el identificador nuevo. El cambio de fila ocurre al guardar, junto con los
  atributos; en `Tabla`, dentro del mismo `BEGIN IMMEDIATE`. El viejo deja de abrir nada, también
  para una vista que se guarde después, y la cookie se reemite una sola vez (`SES-005`). Si la acción
  falla sin manejador, o si guardar falla, el cambio de identificador se pierde con lo demás y la
  cookie que tiene el cliente sigue valiendo: un error no cierra la sesión de nadie. Rotar no alarga
  la vida. Una vista vieja que guarda después de que otra petición, u otro proceso, rotó la sesión
  pierde su escritura: la fila ya no está con ese identificador. No manda `Max-Age=0`, que en el
  navegador borraría la cookie nueva; esa cookie solo sale tras un `invalidar()`.
- **Caduca** por inactividad (30 min) y por vida máxima desde que nació (12 h), lo primero que
  llegue: `new Memoria(inactividad: 1800, vida: 43200)`, igual en `Tabla`. Un plazo o un tope de 0,
  negativo o `NAN` es `InvalidArgumentException`.
- **La cookie** es `cero_sid=…; Path=/; HttpOnly; SameSite=Lax`, y `; Secure` cuando y solo cuando
  `$peticion->segura` (`SES-009`). Este servidor todavía no habla TLS, así que por el socket nunca
  es segura; la regla se prueba fijando `segura` a mano. Va en la respuesta que crea o rota la
  sesión, no en las siguientes, y se añade sobre una copia: una `Respuesta` compartida no se ensucia
  (`SES-008`). Pedirla la consume: una segunda consulta ya no la da (`SES-011`).

**Un solo punto de salida (`SES-010`).** La sesión se guarda y la cookie se añade en
`Servidor::responder`, después del middleware, del manejador de error y del manejador por defecto, y
antes de que la respuesta llegue a ningún protocolo. Es la misma función por la que tiene que pasar
HTTP/2, así que la cookie no depende de la versión. Probado con HTTP/1.0 y HTTP/1.1, por
`responder` y por el socket; **sobre h2 no está probado**, porque h2 se está escribiendo aparte. Una
acción que falla sin manejador (500) no guarda nada ni emite la cookie; un `Rechazo` o un error que
un manejador atiende, sí, porque la acción terminó de decidir lo que respondía.

**Escrituras a la vez (`SES-007`).** El almacén no guarda la sesión entera: guarda los cambios, clave
por clave, sobre lo que haya en ese momento. Con `Memoria` no hay más: el bucle es un solo proceso y
una acción corre entera antes de la siguiente, así que entre leer los atributos y fundir los cambios
nadie más escribe; lo que sí puede pasar es que dos vistas de la misma sesión se guarden en otro
orden, y eso es lo que se prueba, también con ocho conexiones canalizando a la vez. Con `Tabla` sí
hay otros procesos: `guardar` abre `BEGIN IMMEDIATE`, relee la fila, funde y escribe, y la base está
en WAL. La prueba lanza cuatro procesos que escriben cuarenta claves cada uno sobre la misma sesión
a la vez y comprueba las 160; con un `guardar` que escribe la vista entera quedan 40.

**`Memoria` y el presupuesto del proceso.** Las sesiones viven en el mismo proceso que los cuerpos,
así que cuentan en el mismo presupuesto (`topes(memoria:)`, la mitad de `memory_limit` por omisión).
Cada sesión cuenta 1 KiB fijo, y cada atributo 96 octetos más lo que miden su clave y su valor: más
de lo que PHP 8.5 gasta de verdad (medido: 876 octetos una sesión con un atributo de 72). Las
sesiones no pasan de la mitad del presupuesto: para entrar, una nueva echa a la menos usada. Si aun
así no cabe, porque los cuerpos ocupan lo demás, esa petición recibe 503 y no se echa a nadie. Hay
además un tope de 100 000 sesiones (`maximo:`), con la misma regla. Las vencidas por inactividad se
barren por delante, a lo sumo una vez por segundo, y cada barrido cuesta lo que barre.

El precio de echar a la menos usada en vez de rechazar: quien cree sesiones a gran ritmo empuja
fuera a las inactivas de otros, que tendrán que volver a entrar. Rechazar era peor: llenar el tope
costaba dos segundos, y después nadie nuevo podía entrar en media hora. Medido en esta máquina
(macOS, PHP 8.5.10, `memory_limit` de 128 MiB): 100 000 `GET` canalizados sin cookie a una ruta que
guarda 64 hexadecimales responden todos 200 en 2,4 s y el proceso queda en 23 MB; seis subidas de
10 MiB a la vez después, tres se atienden y tres reciben 503, y el proceso sigue atendiendo. Antes de
contar las sesiones, la misma secuencia lo mataba con «Allowed memory size exhausted».

**`Tabla`** usa SQLite por PDO, que viene con PHP pero es una extensión: si falta `pdo_sqlite`, el
constructor lo dice. Varias instancias sobre el mismo archivo se reconocen las sesiones (`SES-012`).
El nombre de la tabla se configura (`SES-013`) y se valida con una expresión anclada, porque va
dentro del SQL. Hay índices sobre `tocada` y `creada`. Al crear una sesión, a lo sumo una vez por
minuto, se borran hasta mil vencidas y se cuentan las filas; si había más vencidas, la pasada
siguiente llega al segundo. Entre pasadas, el proceso lleva la cuenta con lo que inserta y lo que
borra, sin `count(*)`. El tope de filas (`maximo:`, un millón) es un tope: cada sesión nueva que no
cabe echa, en la misma transacción que la inserta, justo las que sobran, de las de `tocada` más
vieja. Con `maximo: 100` y doce mil sesiones nuevas por segundo durante 3 s, la tabla se queda en
100 filas. Lo que este proceso no ve son las filas que insertan otros entre dos cuentas: con varios
procesos, la tabla se puede pasar por lo que crean los demás en un minuto, hasta la cuenta
siguiente. Medido con un millón de filas vencidas: una pasada tarda 43 ms y la escritura siguiente
0,16 ms. Una espera por el candado de SQLite (hasta 10 s) detiene el bucle entero, como cualquier
otra E/S de una acción.

**Lo que falta del hito:** TLS, y con él una cookie `Secure` que salga por el socket; probar la
cookie sobre h2 cuando exista; un almacén compartido entre máquinas, que con `Almacen` es una clase
de tres métodos.

## Observabilidad

`spec/observabilidad.md` pide salud, un log con niveles, métricas y un log de acceso
(`OBS-001`–`OBS-023`), y deja el formato libre. Como en Python, aquí el formato no es libre: las
métricas van en **texto de Prometheus 0.0.4**, el acceso en el **Common Log Format de NCSA**, y los
nombres de las series son los de Python, para que un mismo juez lea los dos. Todo está en
`cero/Observabilidad.php`; `Servidor` y `Conexion` solo llaman a `observar()` con la respuesta que
sale. Son 46 pruebas en `pruebas/prueba_observabilidad.php`, que citan los 23 requisitos.

```php
$salud = (new Salud(plazo: 2, reposo: 10, vigencia: 5))->comprobacion('bd', fn(float $plazo) => $bd->ping($plazo));
$metricas = new Metricas(ignoradas: ['/salud', '/metricas']);
Servidor::vacio()
    ->get('/salud/vida', $salud->vivo(...))
    ->get('/salud/lista', $salud->listo(...))
    ->get('/metricas', $metricas->exponer(...))
    ->metricas($metricas)
    ->acceso(new Acceso('acceso.log', ignoradas: ['/salud']))
    ->registro(new Registro('app.log', 'AVISO'));
```

| Pieza | Por defecto | Requisitos |
|---|---|---|
| `Salud` | la monta la aplicación, en las rutas que quiera; pública | `OBS-001`–`OBS-007` |
| `Registro` | encendido: `STDERR`, nivel `INFO` | `OBS-008`–`OBS-011` |
| `Metricas` | apagadas | `OBS-013`–`OBS-018` |
| `Acceso` | apagado; `new Acceso()` sin destino escribe en `STDOUT` | `OBS-019`–`OBS-023` |
| el estado que se anota | el que sale, en `Conexion::despachar` | `OBS-012` |

`Registro` y `Acceso` reciben como destino un camino de archivo (se abre una vez, en modo `a`; si no
se puede, `RuntimeException` al construir), un flujo abierto, una función que recibe la línea, o
nada; cualquier otra cosa —un número, un array, un objeto que no se puede llamar, un flujo ya
cerrado— es `InvalidArgumentException` al construir, no un registro mudo. `->registro(fn(string $linea) => ...)` sigue valiendo y envuelve la función en un `Registro`.
`conforme.php` toma los destinos del entorno, como el de Python: `CERO_CONF_ACCESO` (si no está,
`STDOUT`), `CERO_CONF_LOG` (si no, `STDERR`), `CERO_CONF_NIVEL` y `CERO_CONF_SALUD_PUBLICA=1`; su
salud es privada salvo con esa variable, porque el banco tiene que ver el detalle y escucha solo en
`127.0.0.1`. Monta
`/salud/vida`, `/salud/lista`, `/metricas`, `/registrar` y
`POST /control/salud/{n}?estado=mal|lanza|bien` para mover sus dos comprobaciones de juguete.

**Salud.** `vivo()` responde `{"estado":"vivo","activo_ms":…}` con `hrtime`; no conoce las
comprobaciones, así que no puede fallar por ellas (`OBS-001`, `OBS-003`). `listo()` las corre en
orden y responde 200 o 503. Devolver algo falso, olvidar el `return` o lanzar cualquier `Throwable`,
también un `TypeError`, es «mal» y da 503, nunca 500 (`OBS-005`).

**La salud es pública por defecto.** El cuerpo es solo `{"estado":"listo"}` o
`{"estado":"no listo"}`, con el mismo código, sin el mensaje del fallo, sin el nombre de la
comprobación y sin la lista (`OBS-006`, `OBS-007`). El endpoint escucha en el mismo puerto que la
aplicación, y el mensaje de una excepción de la base de datos suele llevar su dirección interna: es
el riesgo que `OBS-006` nombra. El detalle, `{"estado":…,"comprobaciones":{"bd":"bien","disco":"mal:
RuntimeException: …"}}` (`OBS-002`, `OBS-004`), se pide a sabiendas con `new Salud(publico: false)`,
para un puerto o una red que solo vea el supervisor.

**El plazo de la salud, en un solo proceso.** Aquí no hay hilo al que mandar una comprobación lenta:
corre dentro del bucle, y mientras corre **nadie más es atendido, tampoco `vivo`**. Una base de
datos colgada convertiría un `listo` lento en un `vivo` sin respuesta, y el supervisor reiniciaría
por lo que solo era la base de datos, que es justo lo que el contrato quiere evitar. PHP no puede
interrumpir una llamada bloqueante sin matar el proceso, así que lo que se hace es acotar el daño:

- Cada comprobación **recibe los segundos que le quedan** de `plazo` (2 s por defecto), y es ella
  quien se los tiene que pasar a su cliente: `PDO::ATTR_TIMEOUT`, `stream_set_timeout`,
  `default_socket_timeout`. Una comprobación sin plazo propio puede colgar el proceso entero, y
  Cero no lo puede impedir.
- La que vuelve después del plazo cuenta como `mal: tardó 3.1 s, más que el plazo de 2 s`, aunque
  haya dicho que sí; las que quedan sin tiempo no se corren y cuentan como mal.
- **El resultado vale `vigencia` segundos** (5 por defecto), salga bien o mal: las sondas que
  llegan dentro de ese tiempo reciben la misma respuesta sin correr nada. Sin esto, cualquier
  cliente retenía el bucle a voluntad: con una comprobación de 1,9 s, dentro del plazo, cinco
  `/salud/lista` a la vez hacían esperar 9,5 s a un `vivo`; ahora la espera es la de una sola
  pasada, 1,9 s (abajo, cómo se midió).
- La que se pasó del plazo **reposa** `reposo` segundos (10 por defecto): pasada la vigencia, las
  sondas la siguen dando por mal sin volver a correrla.

Así, una pasada por las comprobaciones dura como mucho `plazo` más lo que se pase la que no respeta
el suyo, y hay **a lo sumo una pasada cada `vigencia` segundos**, la manden uno o mil clientes. Esa
pasada sí bloquea el bucle entero, `vivo` incluido; para sondas frecuentes contra dependencias
lentas, la salida es la de varios procesos, que sigue en «Lo que falta».

```bash
php -r 'require "php/cero.php"; $s = (new Cero\Salud())->comprobacion("bd", function () { usleep(1900000); return true; }); Cero\Servidor::vacio()->get("/vida", $s->vivo(...))->get("/lista", $s->listo(...))->escuchar(18950);' &
```

Un cliente abre cinco conexiones con `GET /lista`, espera 50 ms y mide `GET /vida`: 9,47 s antes de
la vigencia y 1,85 s con ella, en el Apple M1 Pro de abajo.

**Registro.** `$registro->escribir('AVISO', 'pagos', 'cobro {} de {}', [42, 'ana'], $fallo)` da
`2026-11-20T21:02:04.123+00:00 AVISO pagos cobro 42 de ana | DomainException: sin saldo en
pagos.php:12` (`OBS-008`, `OBS-010`). Los niveles son `TRAZA`, `DEPURA`, `INFO`, `AVISO`, `ERROR` y
`NADA`, que calla todo; uno que no está en la lista es `InvalidArgumentException`, no un silencio
(`OBS-009`). `interpolar` parte la plantilla por `{}` antes de sustituir: con valores de menos queda
el marcador, los de más se ignoran, y un valor que contiene `{}` no se vuelve a interpolar. Nunca
lanza: un `__toString` que lanza deja `<Clase ilegible>`, un objeto sin él `<Clase>`, un array va
como JSON y uno que no se puede codificar, como `<array>` (`OBS-011`).

La línea se escapa entera antes de escribirse: la barra `\` sale como `\\`, y cada octeto de un
carácter de control (C0, `DEL` y C1, de U+0080 a U+009F), de formato (`\p{Cf}`: U+202E, que da la
vuelta al texto, U+200B, U+FEFF…), de separador de línea o de párrafo (U+2028, U+2029) o de UTF-8
mal formado sale como `\xNN`. Así un valor no puede fabricar una línea `ERROR` falsa con un salto
de línea, ni mandar secuencias a la terminal con un `ESC`, ni disfrazar el texto con un carácter
bidireccional, y un `\x0a` escrito tal cual se lee `\\x0a`, distinto del salto escapado. El resto
del UTF-8 válido —`ñ`, `é`, los acentos— sale como está. Las excepciones no controladas y las respuestas
imposibles de enviar van a este registro con nivel `ERROR` y origen `cero`; la línea ya no empieza
por `cero:` como en el hito 2.

**Métricas.** `cero_requests_total`, `cero_request_errors_total` y `cero_request_duration_ms` (un
`summary` con cuantiles 0.5, 0.95 y 0.99, `_sum` y `_count`) van por `ruta`; los totales, en
`cero_all_requests_total` y `cero_all_request_errors_total`, y además `cero_uptime_ms`. Error es todo
4xx o 5xx, el 404 incluido (`OBS-013`, `OBS-016`, `OBS-018`).

La etiqueta `ruta` es el **patrón** que casó, no el camino (`OBS-014`). Todo lo que no casó —un 404
a cualquier camino, un 405, `OPTIONS *`, lo que atiende `porDefecto`, lo que un middleware corta
antes del router, un rechazo del parser, también al leer la cabeza— va a **una sola serie**, `ruta="(sin ruta)"`. Java tuvo
aquí un fallo: usaba el camino cuando no había ruta, y cada 404 distinto creaba una serie. La prueba
manda 50 caminos inexistentes, un 405 y un `OPTIONS *` y exige una sola serie. El número de series
lo fija la aplicación al declarar sus rutas, no quien manda peticiones.

Los cuantiles son de las **últimas 1024 duraciones** de cada ruta, por rango más cercano y con
enteros; `_sum` y `_count` son de toda la vida del proceso (`OBS-015`). La memoria es 1024 números
por patrón. La duración va desde que se leyó la cabecera hasta que la cabeza de la respuesta está
serializada, con `hrtime`: incluye el cuerpo de la petición, el middleware y la acción, no el envío.

Las rutas ignoradas (`OBS-017`, `OBS-023`) se declaran por prefijo y casan **por segmento
completo**, con la misma función que parte los caminos del router: ignorar `/salud` ignora
`/salud/vida` y no `/saludable`. Se compilan a una sola expresión regular al construir; ignorar la
raíz no se deja construir.

**El log de acceso.**

```
- - - [20/Nov/2026:21:02:04 +0000] "GET /rut/a/9?k=v HTTP/1.1" 200 3
```

Una línea por petición con verbo, destino y estado (`OBS-019`), los octetos del cuerpo o `-` si no
hubo (un `HEAD`, un 204), la fecha en UTC con los meses en inglés, y las comillas, las barras y todo
octeto fuera de lo imprimible escapados como hace Apache. Se anotan los errores, las excepciones
y **todo rechazo del parser** (`OBS-022`). Si la cabeza ya se había leído entera (400 de encuadre,
408 en el cuerpo, 413, 417, 503 por memoria) la línea lleva la petición. Si el rechazo llegó
leyéndola —sin `Host`, una cabecera plegada, una cabeza de 70 KB (431), una versión desconocida
(505), una cabeza que vence con 408— la petición no existe todavía y la línea lleva `"-"`, como hace
Apache, con el estado que salió:

```
- - - [20/Nov/2026:21:02:04 +0000] "-" 431 24
```

No se copia nada de la cabeza rechazada: ni su línea ni sus cabeceras llegan al log, que es lo que
un atacante querría meter ahí. Cuesta lo mismo que una petición normal, una línea y una cuenta en
`(sin ruta)`, y cada rechazo cierra la conexión, así que inundar el log con rechazos cuesta una
conexión por línea. Lo único que no se anota es el 503 por falta de cupo al aceptar, que llega antes
de que haya una conexión que lo cuente.

**Datos personales.** El contrato y `CONTRIBUIR.md` tiran en dos direcciones; donde el contrato
habla, se sigue el contrato:

- **La consulta** se guarda, porque `OBS-020` lo exige con un DEBE.
- **El usuario** se guarda si la aplicación lo pone en `$peticion->usuario` (Cero no tiene
  autenticación); si no, `-` (`OBS-021`).
- **La IP del cliente no se guarda por defecto.** El contrato no la menciona y es dato personal
  (Ley 29733, RGPD), así que `%h` es `-` salvo con `new Acceso(cliente: true)`. CLF admite `-` en
  cualquier campo, y la IP solo se le pide al sistema cuando la opción está puesta. En esto PHP se
  aparta de Python, que sí la guarda.
- `new Acceso(personales: false)` quita la consulta y el usuario: la línea lleva el camino y `-`.

Python llegó a la misma lectura y la dejó anotada: se espera que `OBS-020` y `OBS-021` cambien a
«ocultos por defecto», y entonces cambia el defecto de `personales` y nada más.

**`OBS-012`: el estado que sale.** Una acción que devuelve `new Respuesta(200, [['X-Vista', "a\nb"]])`
no se puede enviar, y `Conexion` la cambia por un 500. `observar()` se llama **después** de ese
cambio, con la respuesta que de verdad sale, así que el acceso y las métricas dicen 500.

**Observar nunca rompe lo observado.** Si el destino falla —una función que lanza, un recurso
cerrado, el disco lleno— la línea se pierde y nada más: `Sumidero` atrapa `Throwable` y calla los
avisos. La prueba lo hace con una función que lanza y con un recurso ya cerrado, como registro y
como acceso a la vez, y exige el 200 y el 500 de siempre con su cuerpo. Antes de este hito una
función de registro que lanzaba salía de `responder`, y el bucle, al anotar ese fallo con la misma
función, la volvía a lanzar fuera de `escuchar`: se llevaba el proceso entero.

Lo que esto **no** cubre: un destino que **bloquea**. Si `STDOUT` es una tubería cuyo lector se
detuvo, `fwrite` espera, y con él todo el bucle. Un archivo o una terminal no bloquean así; si el
log va a otro proceso, que sea uno que lea siempre, o mejor un archivo.

**El acceso se escribe al final de cada vuelta del bucle**, no línea a línea: las líneas de todas
las conexiones atendidas en una vuelta salen en un solo `fwrite` (o antes, si pasan de 64 KiB). La
respuesta se manda a partir de la vuelta siguiente, así que cuando el cliente la tiene, la línea ya
está en el archivo. Las del `Registro` sí se escriben una por una: son pocas, y una línea de error no
debe quedarse en un búfer si el proceso muere. Un destino que es una `Closure` recibe cada línea en
el momento.

**Lo que cuesta.** Medido en un Apple M1 Pro con macOS 26.6.2 y PHP 8.5.10: el `conforme.php` de
antes de este hito contra el de ahora, con métricas y acceso a un archivo encendidos, en cuatro
rondas alternadas.

```bash
ab -q -k -c 32 -n 100000 http://127.0.0.1:<puerto>/rut/a/7
```

| | ronda 1 | ronda 2 | ronda 3 | ronda 4 | media |
|---|---|---|---|---|---|
| antes | 44 416 | 46 006 | 41 181 | 41 282 | 43 221 pet/s |
| métricas y acceso a archivo | 41 178 | 39 879 | 36 842 | 37 130 | 38 757 pet/s |

Un 10 % menos con todo encendido. Sin socket, dándole a una `Conexion` 200 000 peticiones
`GET /rut/a/7` seguidas, el coste por petición es 7,0 µs sin nada configurado frente a 6,9–7,4 µs
antes (los ganchos vacíos no se distinguen del ruido), +0,4 µs con métricas y +1,0 µs con acceso a
archivo:

```php
$s = Cero\Servidor::vacio()->get('/rut/a/{x}', fn(string $x) => "x=$x")->metricas(new Cero\Metricas())->acceso(new Cero\Acceso('/tmp/a.log'));
$c = new Cero\Conexion($s, 0.0);
$t = hrtime(true);
for ($i = 0; $i < 200000; $i++) {
    $c->recibir("GET /rut/a/7 HTTP/1.1\r\nHost: x\r\n\r\n", 0.0);
    while ($c->pendiente()) {
        $c->escrito(strlen($c->porcion(PHP_INT_MAX)), 0.0);
    }
}
printf("%.2f µs/petición\n", (hrtime(true) - $t) / 1e3 / 200000);
```

La primera versión escribía cada línea con su propio `fwrite` y formateaba la fecha en cada una:
costaba +4,5 µs y un 25 % de caudal bajo `ab`. Juntar las líneas por vuelta, guardar la fecha por
segundo, compilar las rutas ignoradas a una expresión y no pasar por `preg_replace_callback` cuando
no hay nada que escapar lo dejó en lo de arriba.

**Lo que no está:**

- **Identificador de petición.** El contrato no lo pide, y `CONTRIBUIR.md` manda escribir el
  requisito antes que el código; queda propuesto para `spec/observabilidad.md`.
- **Trazado distribuido**, que el contrato deja para otro bloque.
- **Las métricas son de un proceso.** Con varios procesos, cada uno tendrá las suyas.
