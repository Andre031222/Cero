# Cero en PHP

Quinta implementación del contrato de [`spec/`](../spec). Como las demás, no es una traducción del
código de otro lenguaje: la referencia son los requisitos numerados, y el juez son los mismos
vectores de conformidad, bytes sobre un socket que no saben en qué lenguaje está escrito quien
responde.

**Estado: completa.** HTTP/1.1 y HTTP/2, en claro y sobre TLS, ruteo y despacho, sesiones,
seguridad transversal, observabilidad, estáticos, subidas y gzip, WebSocket y eventos del servidor,
y una capa de datos sobre PDO.
**27 de 27 vectores del banco**, 23 de 23 ataques, h2spec 145 de 146 en claro y 146 de 146 sobre
TLS, 517 pruebas propias y 191 requisitos citados en ellas, todos los aplicables. El framework
son 27 archivos y 6 382 líneas en `cero/`; las pruebas, 24 archivos y 7 184 líneas en
`pruebas/` (`wc -l cero/*.php pruebas/*.php`).

| Hito | Qué cubre | Estado |
|---|---|---|
| 1 | HTTP/1.1, plazos y topes, ruteo y forma de la respuesta | 23 de 23 vectores · 14 de 14 ataques · `HTTP-001`–`HTTP-033`, `RUT-001`–`RUT-013`, `RUT-019`–`RUT-021`, `RUT-023`–`RUT-026` |
| 2 | Vinculación por tipo, descargas, middleware, manejadores de error, manejador por defecto y dependencias | `RUT-014`–`RUT-018`, `RUT-022`, `RUT-027`–`RUT-031`, `RUT-035` |
| 3 | Sesiones en memoria o en SQLite, rotación, caducidad y escrituras que no se pierden | `SES-001`–`SES-013` |
| 4 | Cabeceras de seguridad, CORS, CSRF, límite de peticiones, saneado y validación | `SEG-001`–`SEG-028` |
| 5 | Salud, registro por niveles, métricas de Prometheus y acceso en CLF | `OBS-001`–`OBS-023` |
| datos | `Db` sobre PDO, transacciones con puntos de guardado, `Repositorio` y `Migraciones`, probados en SQLite, PostgreSQL 16 y MySQL 8 | sin requisitos en `spec/` |
| h2 | HTTP/2 por conocimiento previo y por `Upgrade: h2c`, HPACK y sus topes | 8 de 8 ataques · h2spec 145 de 146 · `H2-001`–`H2-061` |
| tls | HTTPS con TLS 1.2 y 1.3, h2 por ALPN y certificado que se cambia sin reiniciar | h2spec 146 de 146 sobre TLS · `SES-009` y `SEG-005` por el socket |
| 6 | Estáticos con rangos y validadores, subidas `multipart/form-data` y gzip, en los dos protocolos | 31 pruebas · sin requisitos numerados todavía: ver [Estáticos, subidas y gzip](#estáticos-subidas-y-gzip) |
| pagos | Avisos firmados con HMAC-SHA256 e idempotencia con `Idempotency-Key`, en memoria o en SQLite | 34 de 34 vectores de `pagos.py` · `PAG-001`–`PAG-033` |
| 7 | WebSocket (RFC 6455), también sobre TLS, y eventos del servidor por HTTP/1.1 y HTTP/2, con una sola cola de salida | 182 de 182 casos al estilo Autobahn · sin requisitos numerados todavía |

Solo PHP 8.5 en la línea de órdenes y lo que trae dentro (`json`, `pcre`, los *streams*, y
`openssl` para TLS). Ni
Composer, ni PHPUnit, ni php-fpm, ni Apache, ni `php -S`: Cero trae su propio servidor, como en los
otros lenguajes.

## Empezar en PHP

```bash
cero new mi-api --lenguaje php
cd mi-api
git clone --depth 1 --filter=blob:none --sparse https://github.com/Andre031222/Cero vendor/cero && git -C vendor/cero sparse-checkout set php
php app.php
```

`cero new` copia [`ejemplos/php`](../ejemplos/php) y apunta su `require` a
`vendor/cero/php/cero.php`; el `git clone` trae solo la carpeta `php/`, que es todo el framework.
`cero.php` carga sus archivos. En el repositorio, el ejemplo los carga desde `../../php`:

```php
<?php

require __DIR__ . '/../../php/cero.php';

use Cero\Peticion;
use function Cero\{json, servidor};

servidor()
    ->get('/', fn() => ['hola' => 'mundo'])
    ->get('/saludo/{nombre}', fn(string $nombre) => ['saludo' => "hola, $nombre"])
    ->post('/eco', fn(Peticion $p) => json($p->json()))
    ->escuchar();
```

```bash
php app.php
curl 127.0.0.1:8080/saludo/ana     # {"saludo":"hola, ana"}
```

Lo que arma la aplicación son funciones del espacio `Cero`, no métodos estáticos: `servidor()`,
`json()`, `texto()`, `redirigir()`, `descarga()`, `respuesta()`, `prueba()`, `nueva_sesion()` y
`difundir()`. Se traen con `use function Cero\{...}`, y las clases que se escriben como tipo,
`Peticion` o `Sesion`, con `use`.

`get`, `post`, `put`, `delete` y `patch` registran la ruta en una línea. Un patrón mal escrito
lanza `InvalidArgumentException` al registrarlo, no al resolver (`RUT-006`, `RUT-007`). El ejemplo
completo, con su prueba de punta a punta y la memoria medida, está en [`ejemplos/php`](../ejemplos/php).

Una acción pide lo que necesita por el nombre y el tipo de sus parámetros: `fn(string $nombre)`
recibe la variable `{nombre}` de la ruta, y `fn(Peticion $p)`, la petición entera (ver
[Despacho](#despacho-tipos-middleware-y-errores)). Devuelve:

| Devuelve | Sale como |
|---|---|
| una cadena | `text/plain; charset=utf-8` |
| un array o un objeto | JSON (`RUT-019`) |
| `null` | 204 (`RUT-020`) |
| una `Respuesta` | tal cual: `json`, `texto`, `redirigir` (`RUT-021`) o `new Respuesta($estado, $cabeceras, $cuerpo)` |

`$p->json()` lee el cuerpo con los objetos como `stdClass`, para que `{}` vuelva como `{}` y no como
`[]`; un JSON mal formado responde 400. El eco lo envuelve en `json()` porque devuelve cualquier JSON,
también `"hola"` o `null`, que sueltos saldrían como texto y como 204. Lanzar `new Rechazo(409, 'ya
existe')` responde ese estado con ese mensaje (`RUT-026`). Cualquier otra excepción responde 500 con `error interno en GET
/camino`, sin el mensaje de la excepción, que va al registro (`RUT-024`, `RUT-025`); el registro es
`STDERR` salvo que se pase otro con `->registro(fn(string $linea) => ...)`.

`escuchar()` toma el puerto de la variable `PUERTO`, o 8080 si no está, y atiende solo en
`127.0.0.1` salvo que se pida otra cosa con `->direccion('0.0.0.0')`. `escuchar(9000)` fija el
puerto sin mirar el entorno. Un `PUERTO` que no son solo dígitos con un valor de 1 a 65535, también el vacío, es una
`InvalidArgumentException`, y un puerto ocupado, una `RuntimeException` que lo dice.

## Parada

Con `SIGTERM`, que es lo que mandan `docker stop`, systemd y Kubernetes, `escuchar()` deja de aceptar,
termina las peticiones que estaba leyendo o atendiendo y vuelve; un guion que acaba ahí sale con 0
(`HTTP-032`). La aplicación no escribe nada. El margen es de 10 s y se cambia con
`->plazos(apagado: 30)`; lo que siga a medias al agotarse se corta, y el proceso sale igual con 0.

- **HTTP/1.1:** una conexión sin petición se cierra, y la última respuesta lleva `Connection: close`.
- **HTTP/2:** sale un GOAWAY sin error, los flujos abiertos terminan y los nuevos reciben
  `REFUSED_STREAM`, que el cliente puede repetir en otro servidor.
- **WebSocket y eventos:** no tienen un final al que esperar. El WebSocket recibe el cierre 1001, los
  eventos terminan, y `alCerrar` corre en los dos.

Dentro de una acción la señal solo se anota: con un solo proceso, una acción que tarda más que el
margen retrasa la salida hasta que acaba.

La señal la recibe `pcntl`, que viene con PHP pero no siempre activada: la imagen oficial de Docker
pide `docker-php-ext-install pcntl`, y en Windows no existe. Sin ella el servidor atiende igual, pero
`SIGTERM` lo mata en el acto, corta lo que esté a medias y no cumple `HTTP-032`; fuera de Windows lo
avisa en el registro al arrancar.

## Despacho: tipos, middleware y errores

Una acción declara lo que necesita y Cero se lo da. La vinculación se arma una sola vez, al
registrar la ruta, con reflexión; un tipo que no se puede vincular falla ahí, no en cada petición.

```php
servidor()
    ->usar(fn(Peticion $p, callable $siguiente) => $siguiente($p)->con('X-Capa', 'si'))
    ->get('/usuarios/{id}', fn(int $id, int $pagina = 1) => ['id' => $id, 'pagina' => $pagina])
    ->get('/yo', fn(#[Cabecera('X-Cuenta')] ?string $cuenta) => ['cuenta' => $cuenta])
    ->post('/altas', fn(Alta $alta) => ['nombre' => $alta->nombre])
    ->manejar(fn(NoEncontrado $e) => json(['error' => $e->getMessage()], 404))
    ->porDefecto(fn(Peticion $p) => texto('la aplicación de una sola página'));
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
- **Descargas:** `descarga($contenido, $nombre)` sanea el nombre con `sanear_nombre`,
  la misma de [Seguridad](#seguridad): en `filename*` se quedan las letras y las cifras de cualquier
  alfabeto, y en `filename` va la versión ASCII (`RUT-022`).
  `redirigir` codifica lo que no es ASCII visible, así que no se puede inyectar una
  cabecera por `Location`.
- **Middleware:** `usar(fn(Peticion $p, callable $siguiente))` envuelve en el orden en que se
  declara, también los 404 (`RUT-028`, `RUT-029`). Un `Rechazo` lanzado ahí conserva su estado.
- **Errores:** `manejar(fn(NoEncontrado $e) => ...)` fija estado y cuerpo para la excepción que
  declara su primer parámetro y sus hijas (`RUT-027`); sin ese tipo no se deja registrar. Un
  manejador corre a lo sumo una vez; si falla, 500 sin su mensaje.
- **Por defecto:** `porDefecto` atiende lo no enrutado y pasa por el middleware, pero un verbo no
  admitido sigue siendo 405 (`RUT-030`, `RUT-031`).
- **Dependencias:** `Dependencias` registra fábricas, da una sola instancia por tipo, resuelve
  también por un contrato que el tipo implemente y detecta un ciclo con la cadena entera
  (`RUT-035`). De `RUT-032` a `RUT-034`, `RUT-036` y `RUT-037` no se citan: se retiran del contrato
  por no poderse observar desde fuera, igual que en C++ y Python.

## Un proceso, un bucle y `stream_select`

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
pendiente y sus dos relojes, lectura y escritura. El bucle (`$servidor->vuelta`) solo mueve octetos:
espera con `stream_select` hasta que haya algo que leer o escribir o hasta el plazo más próximo,
escribe lo que el socket acepte, lee lo que haya y se lo da a la conexión. Todo lo demás —el parser,
los plazos, el 100-continue, las peticiones canalizadas— vive en `Conexion` y se prueba sin socket:
las pruebas le dan octetos y una hora inventada y miran lo que sale.

**El precio:** la acción corre dentro del bucle. Mientras una acción espera a una base de datos, el
proceso no atiende a nadie más. Para responder JSON con lo que trae la petición no importa; para una
aplicación con E/S lenta sí: medido, una acción con `sleep(3)` retrasa 2,9 s un `GET /` que no tiene
nada que ver. La respuesta es el camino 2, varios procesos con el mismo bucle, que sigue en
[Lo que falta](#lo-que-falta). Por lo mismo no hay plazo para la acción: PHP no puede interrumpirla
sin matar el proceso entero. Vale igual para HTTP/2, para la salud y para la espera por el candado
de SQLite.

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

| Límite | Se fija con | Defecto | Qué corta |
|---|---|---|---|
| `maximoConexiones` | `topes(conexiones:)` | 256 | la siguiente recibe 503 y se cierra |
| `plazoCabecera` | `plazos(cabecera:)` | 10 s | la línea de petición y las cabeceras, en total: 408. Una conexión que no manda nada se cierra sin responder |
| `plazoCuerpo` | `plazos(cuerpo:)` | 60 s | el cuerpo entero, en total: 408 |
| `espera` | `plazos(espera:)` | 30 s | lo que tiene una respuesta para avanzar 1 MiB, o lo que le falte: si no, se corta con un RST (`HTTP-030`), para lo que hace falta la extensión `sockets`; sin ella es un cierre normal |
| `inactividad` | `plazos(inactividad:)` | 10 s | keep-alive sin una petición nueva: se cierra sin responder (`HTTP-024`) |
| `apagado` | `plazos(apagado:)` | 10 s | al recibir `SIGTERM`, lo que siga a medias: ver [Parada](#parada) |
| `limiteCuerpo` | `topes(cuerpo:)` | 10 MiB | 413 y cierre, sin que corra la acción ni se espere al cuerpo (`HTTP-026`) |
| `memoria` | `topes(memoria:)` | la mitad de `memory_limit`, o 512 MiB si es `-1` | 503 y cierre al cuerpo que ya no cabe en el proceso |
| `respuestasEnVuelo` | `topes(respuestas:)` | 32 MiB | en HTTP/2, lo que una conexión retiene sin enviar: ver [Topes](#topes) |

```php
servidor()->plazos(espera: 30, inactividad: 10, cabecera: 10, cuerpo: 60)->topes(cuerpo: 10 << 20, conexiones: 256, memoria: 64 << 20);
```

Los límites se leen como propiedades, `$servidor->limiteCuerpo`, pero solo se cambian con `plazos` y
`topes`.

Un valor de 0 o negativo en cualquiera es una `InvalidArgumentException` en `escuchar`, antes de
abrir el puerto (`HTTP-025`). `php conforme.php <puerto> <plazo en ms>` usa ese plazo como
`espera` y el doble como `inactividad`, que es como lo arranca `ataques.py`, y con 0 o negativo sale
con 2 sin llegar a escuchar. Sin argumentos llama a `escuchar()` y toma el puerto de `PUERTO` (`HTTP-031`).

La línea de petición y cada cabecera tienen un tope de 8 KiB, hay como mucho 100 cabeceras y la
cabeza entera no pasa de 64 KiB; pasarse es 431 (`HTTP-023`). Una línea de petición que no termina
recibe el 431 en cuanto pasa de 8 KiB, sin esperar al resto.

El cuerpo ocupa lo que llega, no lo que se anuncia (`HTTP-027`): el `Content-Length` y el tamaño de
cada trozo solo se comparan con `limiteCuerpo`, ni se reservan ni cuentan en el presupuesto, y los
datos de los trozos se suman a una sola cadena, sin nada aparte por trozo.

La memoria de **una conexión** está acotada por esos topes: mientras hay una respuesta pendiente, la
conexión no lee la siguiente petición, así que un cliente que canaliza sin leer no acumula
respuestas, y el socket le hace esperar. Un cuerpo por trozos se va decodificando según llega, sin
guardar los octetos crudos, y la memoria crece con lo que llega, no con lo que se anuncia.

La memoria del **proceso** necesita su propio tope, porque todas las conexiones viven en uno solo y
PHP lo mata sin remedio al pasar `memory_limit` (128 MiB por defecto en la línea de órdenes). Cada
conexión lleva la cuenta de lo que ocupa —lo que lleva leído y la respuesta entera hasta que
termina de salir— y un cuerpo o una respuesta que no caben en el presupuesto
reciben 503 en vez de tumbar a todos; la respuesta, además, con cierre. El presupuesto mira también
el montón real, que tiene que quedar por debajo de ¾ de `memory_limit`: ver [HTTP/2](#http2). Lo
anunciado no cuenta hasta que llega (`HTTP-027`). Antes contaba desde que se anunciaba, y 12
conexiones que anunciaban 10 MiB y mandaban un octeto dejaban sin sitio a cualquier otra subida
hasta `plazoCuerpo`; ahora el 503 sale cuando lo que de verdad llega no cabe.
Medido con 16 subidas de 10 MiB a la vez y `memory_limit` de 128 MiB: 6 se atienden, 10 reciben
503, el proceso queda en 91 MB y sigue respondiendo; sin este tope moría a la décima. Esa cifra es
de antes de contar también las respuestas y el montón real.

La respuesta se escribe por partes, sin copiar el cuerpo junto a la cabecera. `espera` vuelve a
empezar cada 1 MiB enviado, no en cada escritura, así que quien lee despacio no sostiene una respuesta
grande (`HTTP-030`): con los 30 s por defecto el ritmo mínimo es de unos 35 KiB/s. Medido con un plazo
de 1 s y un cliente que lee `/descarga` a 500 KiB/s: se corta a los 2,9 s, y antes, con 16 KiB, la
conexión seguía abierta a los 10 s. En HTTP/2 el ritmo se pide a cada flujo, y el que no llega recibe
`RST_STREAM`; quien pide muchas respuestas grandes a la vez por una línea lenta tiene que subir
`espera`. En WebSocket y en los eventos, lo que falta es lo que hay en la cola.

Una respuesta final con un estado fuera de 200–599, o una cabecera con un carácter de control que no
sea el tabulador, no se envía: la conexión recibe 500 con la ruta y se cierra. Es la misma regla de
caracteres de control (`CONTROL`) que se aplica a las cabeceras que llegan.

Al rechazar una petición —400, 408, 413, 431, 501, 505— la respuesta lleva `Connection: close`, se
cierra la mitad de escritura y se descarta lo que el cliente siga mandando durante un segundo,
para que el cierre no llegue como un RST que se lleve la respuesta por delante.

## HTTP/2

h2c por conocimiento previo y por `Upgrade: h2c`, en el mismo puerto y el mismo bucle que HTTP/1.1.
La aplicación no se entera: recibe la misma `Peticion`, con `version` en `HTTP/2`, y su respuesta
pasa por el mismo `$servidor->responder`, así que el ruteo, el middleware, los manejadores de error
y el manejador por defecto se comportan igual en los dos protocolos.

| Juez | Resultado |
|---|---|
| h2spec 2.6 | **146 tests, 145 passed, 0 skipped, 1 failed**, el mismo que Java, Rust y C++ |
| `ataques.py` sin `--solo-http1` | **23 de 23**, los nueve de HTTP/2 y los catorce de HTTP/1.1 |
| banco | 23 de 23, sin cambios |
| requisitos | `H2-001`–`H2-061`, los 61: `H2-001`–`H2-055` en `prueba_http2.php` y `prueba_hpack.php`, `H2-056`–`H2-061` en `prueba_h2c.php` y `H2-059` también en `prueba_tls.php` |

El que falla es `3.5.2`, «Sends invalid connection preface», y no se va a arreglar, como en los
demás lenguajes: en un puerto compartido con HTTP/1.1, `INVALID CONNECTION PREFACE` es una línea de
petición, y aquí recibe 400 porque `PREFACE` no es una versión. Contestar con un GOAWAY binario a
quien habla HTTP/1.1 sería peor.

```bash
cd php
php pruebas/correr.php pruebas/prueba_http2.php pruebas/prueba_hpack.php pruebas/prueba_h2c.php
php conforme.php 8777 &
h2spec -h 127.0.0.1 -p 8777 --timeout 5
python3 ../spec/banco/ataques.py php conforme.php
curl --http2-prior-knowledge 127.0.0.1:8777/rut/a/7     # x=7
curl --http2 127.0.0.1:8777/rut/a/7                     # x=7, tras un 101
```

### Las dos puertas

- **Conocimiento previo.** `Conexion` mira los primeros 24 octetos de la conexión, y solo esos:
  a mitad de una conexión HTTP/1.1, `PRI * HTTP/2.0` es una petición más y recibe 505 (RFC 9113
  §3.4). Si son el preámbulo, se releva en un `Http2` con lo que ya llevaba leído; si son el
  principio del preámbulo, espera al resto, porque `PRI * HTTP/2.0` también es una línea de
  petición HTTP/1.1 bien escrita; si se apartan, sigue en HTTP/1.1 (`H2-001`).
- **`Upgrade: h2c`.** Solo desde `HTTP/1.1` (`H2-057`), con un `Upgrade` que, juntas todas sus
  líneas, es `h2c` y nada más, sin distinguir mayúsculas (`h2c, websocket` no vale), `Connection`
  con `Upgrade` y `HTTP2-Settings`, y **un solo** `HTTP2-Settings`, no vacío, en base64url sin
  relleno que decodifica a un múltiplo de seis (`H2-058`). Si falta algo, la cabecera se repite, lleva `=` o un último grupo de
  un solo carácter, o el cuerpo pasa de 65 535 octetos, la ventana inicial de un flujo (`H2-060`),
  no hay ascenso: la petición se atiende en HTTP/1.1, con su cuerpo entero. El cuerpo se lee entero
  en HTTP/1.1, con `Content-Length` o por trozos, antes de cambiar, y la petición pasa a ser el
  flujo 1, ya cerrado por el cliente, sin `Connection`, `Upgrade`, `HTTP2-Settings` ni
  `Transfer-Encoding`. Sale `101`, los `SETTINGS` del servidor y la respuesta del flujo 1, y lo que
  llegó detrás en la misma escritura, preámbulo y tramas, se lee como HTTP/2 (`H2-056`); después
  se espera el preámbulo, y uno malo recibe GOAWAY `PROTOCOL_ERROR`. Un `HTTP2-Settings` bien
  formado con un ajuste imposible (`ENABLE_PUSH` 2, una ventana inicial de más de 2^31-1, un
  `MAX_FRAME_SIZE` fuera de rango) sí asciende, como si fuera una trama SETTINGS: `101`, los
  `SETTINGS` del servidor y, cuando llega el preámbulo, GOAWAY `PROTOCOL_ERROR`, sin correr la
  acción (`H2-061`).
  Tampoco hay ascenso si la conexión tiene algo pendiente de mandar, que solo pasa con un
  `100 Continue` que el cliente aún no ha leído.
- **ALPN sobre TLS**, en [TLS](#tls). Sobre TLS no hay ni conocimiento previo ni `Upgrade: h2c`
  (`H2-059`).

### La acción bloquea el bucle, también en HTTP/2

Con más fuerza que en HTTP/1.1, porque cabe más de una petición en una conexión: la acción de un
flujo corre dentro del bucle en cuanto llega su `END_STREAM`, y hasta que vuelve no se atiende
ningún otro flujo ni ninguna otra conexión. Medido con `curl --http2-prior-knowledge -Z` contra una
acción que hace `sleep(1)` y un `GET /` por la misma conexión: el `GET /` tarda **1,00 s**.
`H2-029` se cumple en el transporte —las respuestas salen entrelazadas por turnos, y una de 1 MiB no
hace esperar a una de dos octetos pedida después—, no en la ejecución.

### Control de flujo

- **De entrada:** la ventana de la conexión y la de cada flujo empiezan en 65 535 y se reponen
  cuando bajan de la mitad, con un `WINDOW_UPDATE` por la diferencia, en vez de uno por trama: un
  DATA de un octeto no compra dos `WINDOW_UPDATE` de trece. Lo que llega a un flujo cerrado también
  devuelve su ventana a la conexión, o un 413 dejaría sin crédito las subidas siguientes (`H2-055`).
- **De salida:** la ventana de la conexión empieza en 65 535 y la de cada flujo en la que anuncia el
  cliente; un cambio de `SETTINGS_INITIAL_WINDOW_SIZE` mueve las de los flujos abiertos, aunque
  queden en negativo (`H2-031`, `H2-040`, `H2-041`). El cuerpo de cada respuesta espera en su flujo y
  pasa a la cola del socket por tramas, por turnos entre flujos, mientras haya crédito y la cola
  tenga menos de 128 KiB. Si la cola pasa de 512 KiB —un cliente que manda PING y no lee los ACK—,
  se deja de leer de ese socket hasta que baje, y `espera` lo cierra si no lee nada.

### Topes

| Tope | Valor | Qué pasa al pasarlo |
|---|---|---|
| trama | 16 KiB (`SETTINGS_MAX_FRAME_SIZE`) | GOAWAY `FRAME_SIZE_ERROR` (`H2-014`) |
| lista de cabeceras | 16 KiB decodificados (`SETTINGS_MAX_HEADER_LIST_SIZE`) | GOAWAY `ENHANCE_YOUR_CALM`, mirado campo a campo (`H2-039`, `H2-051`) |
| campos por bloque | 256, cada `cookie` partida cuenta uno | GOAWAY `ENHANCE_YOUR_CALM` (`H2-050`) |
| bloque comprimido | 64 KiB entre HEADERS y CONTINUATION | GOAWAY `ENHANCE_YOUR_CALM` (`H2-036`) |
| bloque abierto | `plazoCabecera`, 10 s | GOAWAY `ENHANCE_YOUR_CALM`: un CONTINUATION por goteo no lo alarga |
| flujos vivos | 128, también los que esperan respuesta | RST `REFUSED_STREAM`, con su bloque decodificado igual para no descolocar HPACK (`H2-046`) |
| RST_STREAM recibidos | 200 por conexión | GOAWAY `ENHANCE_YOUR_CALM` (`H2-037`) |
| control sin abrir flujos | 1 000 SETTINGS, PING, PRIORITY o WINDOW_UPDATE sin ningún flujo vivo; un flujo rechazado no reinicia la cuenta | GOAWAY `ENHANCE_YOUR_CALM` (`H2-038`) |
| tramas vacías | 100 DATA, HEADERS o CONTINUATION sin carga ni fin | GOAWAY `ENHANCE_YOUR_CALM` |
| RST que mandamos | 1 000 por conexión, también los `REFUSED_STREAM`; sin contar los plazos | GOAWAY `ENHANCE_YOUR_CALM` |
| una respuesta que no avanza | `espera`, por cada 1 MiB o lo que le falte, no por octeto | RST `CANCEL` (`H2-052`, `HTTP-030`) |
| inactividad | `inactividad`; solo HEADERS, CONTINUATION y DATA la reinician, y no corre mientras haya una respuesta en marcha | GOAWAY `NO_ERROR` (`H2-053`) |
| respuestas en vuelo | `respuestasEnVuelo`, 32 MiB por conexión; una sola respuesta lo puede pasar | GOAWAY `ENHANCE_YOUR_CALM` (`H2-054`) |
| cuerpo | `limiteCuerpo`, 10 MiB | 413 y RST `NO_ERROR`, antes de la acción si se anuncia (`H2-055`) |
| cuerpo a medias | `plazoCuerpo`, 60 s | 408 y RST `NO_ERROR` |
| memoria del proceso | `presupuesto()`, y el montón real por debajo de ¾ de `memory_limit` | 503 y RST `NO_ERROR` al cuerpo que no cabe; 503 a la respuesta que no cabe, y en HTTP/1.1 además cierre |

Los ajustes del cliente no mueven ninguno: valen para lo que él recibe (`H2-042`). Un SETTINGS
con el mismo ajuste repetido vale por el último y mueve las ventanas una sola vez: aplicarlos
uno a uno dejaba a 2 730 entradas por trama recorrer 128 flujos cada una. El presupuesto
de respuestas se cambia con `->topes(respuestas: 64 << 20)` y se valida en `escuchar`
como los demás.

### Memoria y CPU

- **La memoria cuenta en el mismo presupuesto del proceso** que HTTP/1.1 y las sesiones: lo que
  queda por leer de la entrada, el bloque de cabeceras a medias, la tabla de HPACK, los cuerpos que
  se van recibiendo, cada cuerpo de respuesta entero mientras no termina de salir y la cola del
  socket. Al cerrar, se suelta todo.
- **Una respuesta se cuenta antes de guardarla**, en los dos protocolos: si no cabe, sale 503 en
  su lugar. La excepción de `H2-054` —una respuesta sola puede pasar los 32 MiB de la conexión—
  vale solo si cabe en el proceso. Antes de este tope, dos conexiones con la ventana a 0 y 31
  `GET /grande` cada una, o 120 clientes HTTP/1.1 que no leían `/grande`, tumbaban el proceso.
- **El presupuesto lógico no basta.** El asignador de PHP pone cada cadena de algo más de 1 MiB en
  un bloque propio de 2 MiB, así que 62 MiB contados eran 124 MiB de verdad y el proceso moría
  igual. Por eso, además del presupuesto, el montón real (`memory_get_usage(true)`) tiene que quedar
  por debajo de ¾ de `memory_limit`: con 120 clientes lentos que retienen `/grande`, una petición
  nueva recibe 503 en vez de tumbar a todos. La lectura es la de ese momento: la respuesta que se
  está mirando ya está dentro y no se suma otra vez, así que una de 60 MiB con 128 MiB de límite
  sale. PHP no devuelve al sistema los bloques pequeños que se sueltan, así que el montón se
  quedaba alto después de una carga de muchas cabeceras y todo recibía 503 con cero conexiones
  abiertas; cuando la lectura pasa del techo se llama a `gc_mem_caches()`, a lo sumo cada 100 ms,
  y se vuelve a mirar.
- **Cada lista de cabeceras decodificada cuenta** mientras su flujo espera el cuerpo: sus octetos
  más 448 por campo, que es lo que cuesta en PHP 8.5 el par de cadenas dentro de su array (medido:
  480 B por campo en una lista de 250 campos de 32 octetos). Un flujo cuya lista no cabe se
  rechaza con `REFUSED_STREAM`. Antes, 13 conexiones con 128 flujos de 250 campos sin cuerpo
  tumbaban el proceso.
- **Un cuerpo de subida también** está entero en memoria: 128 flujos de hasta 10 MiB son 1,28 GB
  anunciables por una sola conexión, y lo que los para es el presupuesto del proceso, con 503.
- **La acción construye la respuesta antes de que se pueda contar.** El tope decide si se guarda,
  no si se crea: una acción que pide 32 MiB con el proceso casi lleno todavía puede pasar de
  `memory_limit`. El cuarto que queda libre por encima del montón está para eso.
- **Medido** en un Apple M1 Pro con macOS 26.6 y PHP 8.5.10, `curl` 8.7.1 por `127.0.0.1`, con
  `conforme.php`: descargar 32 MiB tarda 15 ms en h2 y 14 ms en HTTP/1.1 (tres corridas de cada,
  `curl -o /dev/null -w %{time_total}`); subir 8 MiB a `/eco` en h2, 17 ms; el proceso queda en
  29 MB de RSS después de esas descargas y de 100 peticiones en paralelo por una conexión.
  Decodificar un bloque Huffman de 60 KB tarda 2,5 ms con la tabla de saltos y 13,8 ms bit a bit,
  y un flujo rechazado cuenta contra los 1 000 RST, así que una conexión no puede pedir más de
  unos 2,5 s de decodificación antes del GOAWAY.

### Lo que se lee y se descarta

- **PUSH_PROMISE**: se anuncia deshabilitado; uno del cliente es `PROTOCOL_ERROR` (`H2-009`).
- **PRIORITY**: se lee, se comprueba su forma y se descarta (RFC 9113 §5.3). Los turnos de
  escritura son iguales para todos los flujos.
- **Trailers**: se decodifican y no llegan a la aplicación (`H2-035`), igual que en HTTP/1.1.
- **El GOAWAY del cliente** se comprueba y no cambia nada: se siguen atendiendo sus flujos.
- **Medio cierre del cliente**: si cierra su mitad de escritura, se manda lo que ya estaba en la
  cola del socket y se cierra; los cuerpos que esperaban crédito se descartan.

## TLS

```php
servidor()
    ->tls('/etc/cero/certificado.pem', '/etc/cero/clave.pem')
    ->get('/', fn() => 'hola')
    ->escuchar(8443);
```

Hace falta la extensión `openssl`, que viene con PHP casi siempre (`php -m | grep openssl`). Está
probado con PHP 8.5.10 y OpenSSL 3.6.3 (`php -r 'echo OPENSSL_VERSION_TEXT;'`).

**En el mismo bucle.** El oyente sigue siendo `tcp://`, no `ssl://`, porque `ssl://` hace el saludo
dentro de `stream_socket_accept` y bloquea. Cada conexión aceptada empieza como un `Saludo`, que
llama a `stream_socket_enable_crypto` con el socket en modo no bloqueante cada vez que
`stream_select` dice que hay algo que leer. Si devuelve `0`, faltan octetos y se espera; si
devuelve `false`, se cierra; si termina, mira qué protocolo eligió ALPN y pone en su lugar un
`Http2` o una `Conexion`, en el mismo turno, que lee lo que ya hubiera llegado.

- **Plazo y tope.** El saludo entero tiene `plazoCabecera` (10 s) contado desde que se acepta, y
  no se alarga con cada octeto: un cliente mudo y uno que manda el ClientHello octeto a octeto se
  cierran a los 10 s. Ese plazo sigue corriendo para la cabecera de la primera petición: saludar a
  los 9 s y mandar la cabecera octeto a octeto no da 10 s más. Es lo mismo que en claro, donde la
  primera cabecera también cuenta desde que se acepta y solo las siguientes, desde su primer octeto.
  Un saludo a medias ocupa un sitio de `maximoConexiones`, como cualquier conexión. Con el tope lleno, en TLS se cierra sin el `503`, que saldría en claro.
- **Versiones y cifrados.** TLS 1.2 y 1.3, nada más viejo. Para 1.2, `ECDHE+AESGCM:ECDHE+CHACHA20`:
  secreto hacia adelante y cifrado autenticado, ninguno de la lista negra de HTTP/2 (RFC 9113
  §9.2.2); los de 1.3 son los de OpenSSL. Sin compresión (CRIME) y sin certificado de cliente.
- **ALPN.** Se anuncian `h2` y `http/1.1`, en ese orden. PHP sí elige protocolo del lado del
  servidor (`alpn_protocols` en el contexto) y dice cuál quedó en
  `stream_get_meta_data($socket)['crypto']['alpn_protocol']`. Con `h2`, la conexión es un `Http2`
  desde el primer octeto; con `http/1.1` o sin ALPN, una `Conexion`.
- **Ni `Upgrade: h2c` ni conocimiento previo sobre TLS.** `h2c` es HTTP/2 en claro (RFC 7540 §3.3);
  para h2 sobre TLS está ALPN. El `Upgrade` se ignora y la petición se atiende en HTTP/1.1, y el
  preámbulo es una petición más, que recibe `505`.
- **`Peticion->segura`** vale `true`: la cookie de sesión sale `Secure` (`SES-009`) y sale HSTS
  (`SEG-005`). En claro sigue en `false`.
- **Un registro partido no es un cierre.** Si un registro TLS llega en dos paquetes, `fread`
  devuelve `''` sin que el otro lado haya cerrado. Por eso `$servidor->atender` mira `feof` antes de
  dar la conexión por terminada; en claro, un `''` tras `stream_select` ya era el fin, y `feof` lo
  confirma.

**El certificado se cambia sin reiniciar, y sin código.** PHP crea un contexto de OpenSSL por
conexión y lee `local_cert` y `local_pk` del disco en cada saludo: basta con cambiar los archivos,
sin señal ni reinicio. Las conexiones abiertas siguen con el viejo; la siguiente ya lleva el nuevo.
Hay que cambiarlos con `rename`, que es atómico (certbot lo hace con enlaces): copiar encima deja un
instante en que un saludo lee medio archivo, o el certificado nuevo con la clave vieja, y ese saludo
falla. El precio es leer dos PEM por conexión nueva.

**Un par malo no arranca.** `validar()`, que corre `escuchar`, lanza `InvalidArgumentException`
con la ruta si el certificado no existe, no es PEM o ya venció, si la clave no existe, no es PEM o
lleva contraseña, si no son pareja, o si la clave es RSA de menos de 2048 bits o EC de menos de
256: OpenSSL 3 las rechaza en cada saludo con su nivel de seguridad por omisión, y el servidor
arrancaría para cortar todas las conexiones sin decir por qué. Si la clave la pueden leer otros
usuarios del sistema, `escuchar` lo avisa en el registro, con nivel `AVISO`, y arranca igual. `conforme.php` lo dice en una línea (`cero no arranca: la clave
… no corresponde al certificado …`) y sale con 2.

`conforme.php` habla TLS si se le dan `CERO_CONF_CERTIFICADO` y `CERO_CONF_CLAVE`:

```bash
cd php
openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:P-256 -nodes -days 2 -subj /CN=localhost \
    -keyout /tmp/cero.key -out /tmp/cero.crt
CERO_CONF_CERTIFICADO=/tmp/cero.crt CERO_CONF_CLAVE=/tmp/cero.key php conforme.php 8443 &
h2spec -t -k -h 127.0.0.1 -p 8443 --timeout 5        # 146 tests, 146 passed
curl -k --http2 https://127.0.0.1:8443/rut/a/7       # x=7, por h2
curl -k --http1.1 -I https://127.0.0.1:8443/         # con Strict-Transport-Security
```

h2spec da 146 de 146 sobre TLS: el `3.5.2` que en claro no se va a arreglar aquí sí pasa, porque
una conexión que eligió `h2` por ALPN no puede ser HTTP/1.1 y un preámbulo malo recibe GOAWAY.

`prueba_tls.php` genera dos certificados con `openssl req` en una carpeta temporal y arranca el
servidor en otro proceso: una petición por TLS con su cookie `Secure` y su HSTS, TLS 1.0 y 1.1
rechazados por versión (`openssl s_client -tls1_1`), h2 y http/1.1 por ALPN con `curl`, `Upgrade:
h2c` y preámbulo ignorados, 4 MiB por HTTP/1.1 y por h2, dos peticiones en un mismo registro, un
registro partido en dos paquetes, HTTP en claro al puerto TLS (se cierra enseguida y el servidor
sigue), un cliente mudo y otro que saluda octeto a octeto (llenan el tope y se cierran al plazo), el
plazo de la primera cabecera que sigue al del saludo, el cambio de certificado con `rename`, los
seis pares malos (incluidos uno RSA de 1024 bits y uno vencido) y el aviso por la clave legible.

Caudal con `ab -k -c 32 -n 50000`, `conforme.php`, en el Apple M1 Pro con macOS 26.6.2, PHP 8.5.10
y OpenSSL 3.6.3, en la misma corrida: en claro, 30 200 y 31 100 pet/s; sobre TLS 1.2
(`ECDHE-ECDSA-AES256-GCM-SHA384`), 27 000 y 28 300. Con una conexión nueva por petición (`ab -c 1
-n 2000`, sin `-k`), entre 187 y 222 pet/s en dos corridas, alternadas con otras dos contra
`openssl s_server -www` con el mismo certificado, que dio entre 107 y 245: el saludo cuesta lo que
cuesta en OpenSSL. La máquina no estaba en reposo, y se nota en la dispersión.

```bash
CERO_CONF_CERTIFICADO=/tmp/cero.crt CERO_CONF_CLAVE=/tmp/cero.key php conforme.php 18932 > /dev/null 2>&1 &
ab -q -k -c 32 -n 50000 https://127.0.0.1:18932/
```

Lo que no hay:

- **Certificado de cliente** (TLS mutuo), **SNI con varios certificados** y **OCSP stapling**.
- **Claves con contraseña.** Se rechazan al arrancar; habría que pasar `passphrase` al contexto.
- **Un par malo puesto en caliente** no se detecta: los saludos fallan, en silencio, hasta que se
  arregla. Comprobarlo al cambiar pediría vigilar los archivos o guardar una copia de la clave.
- **Un saludo que espera para escribir.** Solo se vigila la lectura: si el cliente no lee el
  ServerHello y el búfer de envío se llena, el saludo espera a que el cliente mande algo, o al
  plazo.

## WebSocket y eventos del servidor

Las dos cosas que dejan una conexión abierta para que la aplicación escriba cuando quiera. Corren en
el mismo bucle que todo lo demás, así que **escribir no bloquea**: deja los octetos en la cola de esa
conexión y el bucle los manda cuando el socket los acepta.

### WebSocket (RFC 6455)

```php
$sala = new SplObjectStorage();
$servidor = servidor()->websocket('/chat', function (Socket $s) use ($sala) {
    $sala->offsetSet($s);
    $s->alMensaje(fn(string $mensaje, bool $binario) => difundir($sala, $mensaje));
    $s->alCerrar(fn(int $codigo, string $motivo) => $sala->offsetUnset($s));
});
$servidor->cada(30, fn() => difundir($sala, 'sigo aquí'));
$servidor->escuchar();
```

`websocket()` es una ruta `GET` más: pasa por la guardia, el middleware y el limitador, así que la
autenticación va en un middleware, como en cualquier ruta. `alAbrir` recibe el `Socket` cuando ya
salió el 101, y ahí se registran `alMensaje` y `alCerrar`. El `Socket` se puede guardar: cualquier
acción o tarea puede escribir en él después.

| Método | Qué hace |
|---|---|
| `enviar(string $mensaje, bool $binario = false): bool` | un mensaje; un texto que no es UTF-8 es `InvalidArgumentException`. `false` si ya está cerrado |
| `difundir(iterable $sockets, string $mensaje, bool $binario = false): int` | el mismo marco a todos, armado una sola vez y contado una sola vez en el presupuesto; recorre una copia de la lista y cuenta a cuántos llegó |
| `ping(string $datos = '')`, `cerrar(int $codigo = 1000, string $motivo = '')` | un ping de hasta 125 octetos; el cierre, con un código que se puede mandar y un motivo de hasta 123 |
| `abierto()`, `peticion`, `datos` | si sigue abierto; la petición del apretón; un arreglo para lo que la aplicación quiera guardar |

**El apretón.** `GET`, HTTP/1.1, `websocket` entre las fichas de `Upgrade` y `upgrade` entre las de
`Connection`: si no, 400. Sin `Sec-WebSocket-Key`, 400; una versión que no es 13, 426 con
`Sec-WebSocket-Version: 13`; más de una clave o una que no son 16 octetos en base64, 400. El
`Origin`, como en Java: sin `Origin` o vacío entra, porque no hay navegador de por medio; si no, tiene
que ser exactamente `http://` y el `Host`, o `https://` y el `Host` si la conexión llegó por TLS (las
mayúsculas no cuentan; el puerto sí), o estar en la lista de `origenes:`. Otro esquema, un camino o
un origen sin forma de origen no entran. Es la defensa contra el secuestro del WebSocket desde otra
página (CSWSH), y está puesta por omisión. En su lugar se puede dar una función, `origenes:
fn(?string $origen, Peticion $p): bool`. El rechazo es 403 y no devuelve ni el origen ni el `Host`.
Por HTTP/2 no hay WebSocket (RFC 8441 no está): la misma ruta responde 400. Por TLS (`wss://`) va por
el mismo camino que por TCP.

**El traspaso.** La acción de la ruta comprueba el apretón, deja un `Socket` en `$peticion->canal` y
devuelve un 101. Si lo que sale de la guardia y del middleware sigue siendo un 101, `Conexion` le
pasa la conexión al socket, con lo que haya llegado detrás de la cabeza y lo que quedara en su cola,
por el mismo `$conexion->relevo` del ascenso a `h2c`. Un 101 que no viene de una ruta `websocket()` es una respuesta imposible: 500, por
HTTP/1.1 y por HTTP/2.

**Los marcos.** `Socket` es una máquina de estados como `Conexion`: recibe octetos y una hora y deja
en su cola lo que sale. Cierra con **1002** un marco sin máscara, con bits reservados (no se
negocian extensiones), un código de operación desconocido, un marco de control fragmentado o de más
de 125 octetos, una continuación sin mensaje, un mensaje nuevo con otro a medias, una longitud que no
es la mínima, un cierre de un octeto o un código de cierre que no se puede mandar (`0`–`999`,
`1004`–`1006`, `1015`–`2999`, `5000` en adelante); con **1007** un texto o un motivo de cierre que no
es UTF-8, también a mitad de un mensaje fragmentado: cada fragmento se valida en cuanto llega,
incluido un carácter a medias que ya no puede terminar bien; con **1009** un mensaje que pasa de
`maximo:` (los marcos de control entre fragmentos no cuentan), mirando solo la cabecera del marco y
sin reservar nada; con **1013** uno que no cabe en el
presupuesto del proceso, y con **1011** una excepción en `alAbrir` o `alMensaje`, que queda en el
registro. Los ping se contestan con un pong con la misma carga, y un ping o un pong pueden ir entre
los fragmentos de un mensaje. Un cierre del cliente se devuelve con el mismo código y la aplicación
lo ve en `alCerrar` (1005 si vino sin código); tras mandar el cierre se cierra la mitad de escritura
y se espera un segundo al cliente, como en un rechazo de HTTP/1.1. Un corte sin cierre llega a
`alCerrar` como 1006.

| Límite | Defecto | Qué corta |
|---|---|---|
| `maximo:` | 1 MiB | el mensaje entero, sumando fragmentos: 1009 |
| `tope:` | 1 MiB | la cola de salida de un socket: al pasarla se descarta, sale un 1008 y se cierra |
| `inactividad:` | 60 s | sin nada del cliente se le manda un ping; si pasa otro plazo entero sin nada, 1001 |
| `espera` | 30 s | la del servidor: un cliente que no acepta nada de lo que tiene pendiente se corta |
| `memoria` | la del servidor | la entrada sin leer, el mensaje a medias y la cola de salida cuentan en el presupuesto |

```php
->websocket('/chat', $alAbrir, origenes: ['https://panel.ejemplo.pe'], maximo: 64 << 10, tope: 256 << 10, inactividad: 30)
```

`tope:` es la respuesta a un lector lento en una difusión: su cola no crece sin fin, se suelta entera
y la conexión se cierra, mientras a los demás les sigue llegando todo. Los pongs también van a esa
cola, así que un cliente que manda pings y no lee tampoco la hace crecer. `tope:` cuenta lo que hay
en la cola de ese socket; el presupuesto del proceso cuenta una sola vez un marco difundido, que es
una sola cadena compartida por todas las colas, y lo suelta cuando la última lo manda o lo descarta.

**`alCerrar` llega después.** Dentro de una vuelta del bucle, de una acción, de una tarea o de un
`difundir`, `alCerrar` no se llama en el momento en que el canal se cierra, sino al terminar esa
operación: así un `foreach` que difunde y un `alCerrar` que quita al socket de la misma lista no se
pisan, y no se pierde ni se repite un mensaje. `abierto()` sí cambia en el momento.

### Eventos del servidor (SSE)

```php
$oyentes = new SplObjectStorage();
$servidor = servidor()
    ->eventos('/avisos', function (Eventos $e) use ($oyentes) {
        $oyentes->offsetSet($e);
        $e->alCerrar(fn() => $oyentes->offsetUnset($e));
        $e->reintento(5000);
    })
    ->post('/avisar', function (Peticion $p) use ($oyentes) {
        foreach ($oyentes as $e) {
            $e->enviar($p->cuerpo, 'aviso');
        }
        return null;
    });
$reloj = $servidor->cada(60, function () use ($oyentes) {
    foreach ($oyentes as $e) {
        $e->enviar(date('c'), 'hora');
    }
});
$servidor->escuchar();
```

Una acción no puede quedarse escribiendo, porque bloquearía el bucle. Por eso la ruta no devuelve un
flujo: `alAbrir` recibe un `Eventos`, la aplicación lo guarda y escribe en él desde otra petición o
desde una tarea de `$servidor->cada(segundos, tarea)`, que corre en el mismo bucle. `cada` devuelve
una `Tarea` que se para con `cancelar()`. Cada vez se cuenta desde la hora prevista, no desde que
corrió, así que no se atrasa; si el bucle estuvo parado más de un plazo, corre una vez y vuelve a su
compás, sin ponerse al día con las que perdió. Una tarea que lanza queda en el registro y no para a
las demás. **Una tarea que tarda para el bucle entero**, como una acción: todo lo que haga tiene que
ser corto.

| Método | Sale |
|---|---|
| `enviar(string $datos, ?string $evento = null, ?string $id = null): bool` | `id:`, `event:` y una línea `data:` por cada línea de `$datos` (`\n`, `\r\n` y `\r` parten) |
| `comentario(string $texto = '')` | `: texto`; el servidor manda uno vacío solo cada `latido:` |
| `reintento(int $milisegundos)` | `retry:` |
| `cerrar()`, `abierto()`, `alCerrar()`, `peticion`, `datos` | como en `Socket` |

Un `$evento` o un `$id` con un salto de línea o un nulo es `InvalidArgumentException`: si no, la
aplicación podría inyectar campos. `Last-Event-ID` se lee de `$e->peticion`.

La respuesta es 200 con `Content-Type: text/event-stream; charset=utf-8`, `Cache-Control: no-cache` y
`X-Accel-Buffering: no`. Por **HTTP/1.1** sale sin `Content-Length` y con `Connection: close`: el
cuerpo termina cuando se cierra la conexión, que desde ese momento es de los eventos; lo que mande el
cliente se lee y se descarta, y cuando corta, `alCerrar` se entera. Por **HTTP/2** es un flujo que no
termina: la cabeza sin `END_STREAM`, un DATA por evento con el control de flujo de cualquier
respuesta, y un `END_STREAM` al `cerrar()`. Un RST del cliente, un GOAWAY o la conexión que se cae
llegan a `alCerrar`, y mientras haya un flujo de eventos abierto la conexión no cuenta como ociosa.
Un `HEAD` responde las cabeceras y no abre nada. El flujo se abre solo si lo que sale del middleware
sigue siendo un 200 sin cuerpo y con el mismo `Content-Type`; un middleware que suma cabeceras (CORS,
una cookie) no lo impide, y uno que pone otra respuesta la manda entera, con su cuerpo. No se puede
comparar el objeto mismo, porque la guardia siempre devuelve una copia con sus cabeceras.

`latido:` (30 s) manda un comentario vacío cada tanto. Mantiene vivos a los proxies y descubre a un
par muerto: si el comentario no sale, la `espera` del servidor corta la conexión. Por HTTP/2 el
latido no está; ahí la conexión se vigila entera.

`tope:` (1 MiB) acota lo que espera sin salir: al pasarlo, por HTTP/1.1 la cola se suelta y la
conexión se cierra, y por HTTP/2 el flujo recibe un RST `CANCEL`. Por HTTP/2 vale además
`respuestasEnVuelo` de la conexión entera, como para cualquier respuesta: cien flujos de eventos en
una conexión no se llevan el presupuesto del proceso. En los dos casos `enviar` da
`false` y `alCerrar` se entera. `espera` vale igual: un flujo de HTTP/2 con eventos pendientes y sin
crédito del cliente pasado ese plazo se corta.

### Medido

En el Apple M1 Pro con macOS 26.6.2 y PHP 8.5.10, con los dos servidores de `medir/` y sus clientes
en Python, sin bibliotecas:

| Qué | Resultado |
|---|---|
| Casos al estilo de Autobahn (`wstest` no está instalado): eco de 0 a 64 KiB, también de a 997 octetos y de a uno; ping y pong; bits reservados; códigos de operación; fragmentación y control entre fragmentos; UTF-8 válido e inválido, entero, octeto a octeto y a medias; cierres y sus códigos; mensajes de 64 KiB a 16 MiB, y 4 MiB en fragmentos de 64 B a 4 MiB | **182 de 182** |
| Eco de un mensaje de 16 MiB | 0,2 s |
| 1000 mensajes de 16 octetos de ida y vuelta | 8 ms |
| 999 WebSocket ociosos | el montón de PHP pasa de 1,64 a 5,86 MiB (4,3 KiB cada uno) y el RSS de 27,4 a 31,7 MiB |
| 999 flujos de eventos ociosos | el montón pasa de 1,78 a 5,73 MiB (4,0 KiB cada uno) |
| 64 KiB a todos cada 10 ms, con un cliente que no lee (`SO_RCVBUF` de 4 KiB) y otro que sí | el lento se cierra antes del primer medio segundo; el montón se queda en 1,72 MiB los 5 s, y al rápido le llegan 27 MiB, lo mismo con WebSocket que con eventos |

```bash
cd php
php medir/eco.php 9001 &
python3 medir/autobahn.py 9001
ulimit -n 4096; php medir/sala.php 9002 &
python3 medir/sala.py 9002 ociosas 999          # con /e al final, flujos de eventos
php medir/sala.php 9003 0.01 65536 &
python3 medir/sala.py 9003 lento                # con /e al final, flujos de eventos
```

La tarea periódica en el bucle no cambia el caudal de `conforme.php`: 30 500–32 600 pet/s en tres
corridas con `ab -q -k -c 32 -n 50000`.

## Sesiones

`SES-001`–`SES-013`, en `pruebas/prueba_sesion.php`, que corre sola con `php pruebas/correr.php
pruebas/prueba_sesion.php`. `SES-011` y `SES-013` se retiran del contrato por no poderse observar
desde fuera; aquí se citan porque las pruebas sí los ven, como en Python.

```php
servidor()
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
`$servidor->responder`, después del middleware, del manejador de error y del manejador por defecto, y
antes de que la respuesta llegue a ningún protocolo. Es la misma función por la que tiene que pasar
HTTP/2, así que la cookie no depende de la versión. Probado con HTTP/1.0 y HTTP/1.1, por
`responder` y por el socket, y con HTTP/2 en `prueba_http2.php`. Una acción que falla sin manejador (500) no guarda nada ni emite la cookie; un `Rechazo` o un error que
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

## Datos

`cero/Datos.php`: `Db`, `Repositorio` y `Migraciones`, la misma capa que `java/cero-data`, sobre PDO,
que viene con PHP. El driver es una extensión: `pdo_sqlite`, `pdo_pgsql` o `pdo_mysql`, según el
motor (`php -m`). Si falta, `new Db` lanza `could not find driver`.

```php
$db = new Db('pgsql:host=127.0.0.1;dbname=tienda', 'tienda', getenv('CLAVE_BD'));
(new Migraciones($db, __DIR__ . '/migraciones'))->correr();
$articulos = new Repositorio($db, 'articulos');

servidor()
    ->get('/articulos', fn(int $pagina = 1) => $db->pagina('SELECT * FROM articulos ORDER BY id', [], $pagina, 20))
    ->get('/articulos/{id}', fn(int $id) => $articulos->buscar($id) ?? throw new Rechazo(404, 'no está'))
    ->post('/pedidos', fn(Pedido $pedido) => $db->transaccion(function (Db $db) use ($pedido) {
        $id = $db->insertar('pedidos', ['cliente' => $pedido->cliente]);
        $db->ejecutar('UPDATE existencias SET cantidad = cantidad - 1 WHERE articulo = ?', [$pedido->articulo]);
        return ['id' => $id];
    }))
    ->escuchar();
```

- **Todo va por sentencias preparadas**, sin emular (`ATTR_EMULATE_PREPARES` en falso): los valores
  viajan aparte del SQL. Los parámetros son `?` con una lista o `:nombre` con un arreglo asociativo;
  `null`, `bool` e `int` se atan con su tipo, y lo demás como texto. En MySQL además se apagan las
  sentencias múltiples (`ATTR_MULTI_STATEMENTS`), así que ni `directa` corre dos de una vez. Lo que
  no puede ir como parámetro —tablas y columnas de `insertar`, `actualizar`, `borrar`, `Repositorio`
  y la tabla de `Migraciones`— se valida con `^[A-Za-z_]\w*(\.[A-Za-z_]\w*)?$` y, si no cuadra,
  lanza `InvalidArgumentException`. El `donde` de `actualizar` y `borrar` es SQL de la aplicación,
  con sus `?`; nunca texto del cliente.
- **Las columnas las elige la aplicación.** `insertar`, `actualizar` y `guardar` escriben todas las
  claves de la fila que reciben: pasarles el JSON del cliente tal cual deja que el cliente fije
  `es_admin` o `precio`. Se arma la fila con las columnas que se admiten, o se vincula a una clase
  con solo esos campos.
- **Octetos.** Una cadena con un NUL o que no es UTF-8 válido se ata como `PARAM_LOB`, así que llega
  entera a un `BYTEA` o un `BLOB`; como texto, PostgreSQL la cortaba en el NUL o la rechazaba. Una
  cadena que sí es texto pero va a un `BYTEA` se envuelve en `new Binario($octetos)`: si no,
  PostgreSQL lee `\x41` como hexadecimal. Al leer, el `BYTEA` que PDO da como flujo vuelve como
  cadena en los tres motores. Unos octetos que no son UTF-8 no se pueden escribir en JSON:
  `json_encode` falla, y hay que pasarlos a `base64_encode` antes de responder.
- **`directa($sql)`** corre una sentencia sin parámetros y sin preparar, con `PDO::exec`. Es para lo
  que no se puede preparar o se lee mal al preparar: DDL, `CREATE INDEX … ((d ? 'k'))` con el
  operador `?` de `jsonb`, que PDO tomaría por un parámetro. Las migraciones van por aquí.
- **Las filas son arreglos asociativos** con las columnas en minúsculas en los tres motores
  (`ATTR_CASE`): un `AS Total` es `total` también en MySQL y SQLite, como en PostgreSQL. Salen como
  JSON tal cual. `consultar` da la lista, `una` la primera o `null`, `valor` la primera columna de la
  primera fila o `null` (un `false` leído no se confunde con «no hay fila»), y `ejecutar` las filas
  afectadas. Los tipos son los de PDO: los enteros vuelven como `int` en los tres; un `DECIMAL`, como
  cadena exacta en PostgreSQL y MySQL y como número en SQLite, que no tiene decimales; un `BOOLEAN`,
  como `bool` en PostgreSQL y como 0 o 1 en los otros dos. Para un importe exacto se pasa y se lee la
  cadena.
- **`actualizar` cuenta las filas que casan, no las que cambian**, en los tres motores: en MySQL se
  enciende `ATTR_FOUND_ROWS`, sin el cual da 0 cuando el valor ya era ese. `$repositorio->guardar`
  depende de eso.
- **`insertar` devuelve la clave.** Si la fila la trae, esa; si no, la generada: `RETURNING` en
  PostgreSQL y `lastInsertId()` en los otros. La columna es `id` salvo que se diga otra; con `null`
  no devuelve nada, para una tabla de PostgreSQL sin esa columna. Una clave `BIGINT UNSIGNED` de
  MySQL que no cabe en un `int` de PHP vuelve como cadena, en vez de recortarse.
- **`pagina($sql, $valores, $pagina, $tamano)`** cuenta con `SELECT COUNT(*) FROM (…)` y trae la
  página con `LIMIT … OFFSET …`, que van escritos en el SQL porque son enteros de PHP. Devuelve
  `filas`, `pagina`, `tamano`, `total` y `paginas`. Una página o un tamaño menores que 1, o un
  desplazamiento que no cabe en un entero (`?pagina=9223372036854775807`), lanzan
  `InvalidArgumentException`.
- **`Repositorio($db, $tabla, $clave = 'id')`** tiene `buscar`, `guardar` y `borrar` por clave. No es
  `final`: las consultas propias de una tabla van en una subclase, con `$this->db`. `guardar`
  actualiza si la fila trae clave y existe, y si no la inserta; con dos procesos guardando la misma
  clave nueva a la vez, el segundo choca con la clave primaria.

### Transacciones

`transaccion(fn(Db $db) => …)` confirma si el trabajo vuelve y deshace si lanza, y deja salir la
excepción; devuelve lo que devuelva el trabajo. **Anidada, es un punto de guardado**
(`SAVEPOINT cero_1`, `cero_2`…): si la de dentro falla, se deshace solo lo suyo, y la de fuera, si
atrapa la excepción, sigue y confirma lo demás. En Java la anidada se une a la de fuera y la
condena; aquí no hace falta, porque los tres motores tienen puntos de guardado.

**Una sentencia que falló condena a su transacción**, aunque la aplicación atrape la excepción y
siga. Al terminar, la transacción se deshace y lanza `RuntimeException` («la transacción se
deshace…»), en los tres motores. Así se comportan igual: PostgreSQL ya abortaba la transacción por
su cuenta, y PDO daba el `COMMIT` por bueno aunque el servidor hubiera deshecho todo; MySQL y SQLite
habrían confirmado la mitad. Para que un fallo esperado no condene lo de fuera, la sentencia va en
su propia `transaccion()` anidada: el punto de guardado deshace solo eso, también en PostgreSQL.

**MySQL y el DDL.** Un `CREATE` o un `ALTER` confirma la transacción en curso y borra sus puntos de
guardado. En una de primer nivel no pasa nada más: lo que vino antes queda confirmado y no se intenta
confirmar otra vez. En una anidada, en cambio, la de fuera ya no existe aunque la aplicación crea
que sí, así que `transaccion()` lanza `LogicException` («el motor confirmó la transacción…») en vez
de fingir. Lo mismo pasa con `$migraciones->correr()` dentro de una transacción de la aplicación: en
MySQL las migraciones se corren fuera de cualquier transacción.

### Un proceso, una conexión

`Db` abre una conexión al construirse y la guarda. No hay pool: el bucle corre una acción entera
antes de la siguiente, así que nunca hay dos consultas a la vez que se repartan conexiones, y un
pool de una sería más código para lo mismo. Por la misma razón una transacción no se cruza con la
de otra petición: empieza y termina dentro de una acción. Con varios procesos, cada uno tendría su
conexión.

La contraseña no queda en ninguna propiedad: vive solo dentro del cierre que abre la conexión, y
`__debugInfo` enseña el motor y la profundidad. Ni `print_r`, ni `var_dump`, ni `var_export` de un
`Db` la muestran, y `#[SensitiveParameter]` la saca de las trazas.

**PDO bloquea el bucle.** Mientras una consulta espera al motor no se atiende ninguna otra conexión,
igual que con el candado de SQLite de las sesiones o con un `sleep` en una acción. Una consulta lenta
es una pausa para todos, y los plazos van en el motor: `options='-c statement_timeout=2000'` en el
DSN de PostgreSQL, `max_execution_time` en MySQL (solo para `SELECT`). Conectar tiene un plazo de
5 s (`ATTR_TIMEOUT`; en SQLite es la espera por el candado), que se cambia en `$opciones`, el cuarto
argumento, junto con cualquier otro atributo de PDO. El juego de caracteres de MySQL va en el DSN
(`charset=utf8mb4`).

**Una conexión perdida** —el motor se reinició, o MySQL la cerró tras `wait_timeout`— se reabre:

- Fuera de una transacción, la llamada que la descubre suelta la conexión. Si era un `SELECT`, se
  repite una vez en una conexión nueva; si era una escritura, lanza, porque pudo haberse hecho y
  repetirla la duplicaría. La llamada siguiente ya abre una conexión nueva.
- Una transacción que empieza sin conexión la reabre: un `BEGIN` sí se puede repetir.
- Dentro de una transacción, la llamada lanza y la conexión muerta se queda hasta que la
  transacción termina, para que lo que siga dentro no corra en otra conexión en modo automático;
  al terminar, el `ROLLBACK` falla y la conexión se suelta.

Se reconoce por el código: 2006, 2013 y 4031 (la que MySQL 8.0.24 y siguientes cierran por
inactividad) en MySQL; en PostgreSQL, el estado `HY000` que pone PDO cuando el servidor no llega a
contestar, y las clases `08` y `57P0`. Las pruebas matan la conexión desde otra con
`pg_terminate_backend` y `KILL`, y bajan `wait_timeout` a 1 s.

La conexión nueva empieza limpia: lo que la aplicación fijó en la vieja con `SET` (`search_path`,
zona horaria), las tablas temporales y las sentencias `PREPARE` se pierden, y un `SELECT` que
repite una función con efectos (`nextval`, una función propia que escribe) los hace dos veces. Lo
que la sesión necesita va en el DSN o en `$opciones` (`Mysql::ATTR_INIT_COMMAND`,
`options='-c search_path=…'`), que se aplican en cada conexión; y lo que no se puede repetir no va
en un `SELECT`.

### Migraciones

`new Migraciones($db, $origen, $tabla = 'cero_migraciones')`. El origen es un directorio de `.sql` o
un arreglo `nombre => sql`; en los dos casos se aplican en orden de nombre (`001_…`, `002_…`, con
ceros, porque `10` va antes que `2`), una sola vez, cada una en su transacción junto con su
anotación en la tabla de control: nombre, huella SHA-256 y hora. `correr()` devuelve cuántas aplicó;
volver a correrlo no hace nada. `aplicadas()` las lista.

- **Si una ya aplicada cambia, `correr()` falla** y dice qué hacer. Si el cambio es legítimo y no
  altera el esquema, `reparar()` reescribe las huellas y devuelve cuáles.
- **Una que falla no queda anotada** y se reintenta en el arranque siguiente. Sus efectos se deshacen
  en PostgreSQL y en SQLite, que tienen DDL transaccional; en MySQL cada DDL confirma, y una
  migración que crea una tabla y falla después deja la tabla. Las pruebas lo comprueban en los tres.
  La regla es la de Java: una migración, un cambio.
- **Cada sentencia va por `directa`**, sin preparar: así el `?` de `jsonb` es un operador y no un
  parámetro.
- **Una migración cuyo nombre lleva `sin_transaccion`** (`004_indice_sin_transaccion.sql`) corre
  fuera de transacción, para lo que el motor no admite dentro de una: `CREATE INDEX CONCURRENTLY`,
  `VACUUM`, `ALTER TYPE … ADD VALUE` en versiones viejas. Se anota al terminar; si falla a medias,
  lo hecho se queda y no se anota, así que conviene que sea de una sola sentencia.
- **El guion se parte en sentencias según el motor**, con una sola función y una tabla de qué
  reconoce cada uno. En los tres: literales con `''`, identificadores entre comillas dobles y entre
  acentos graves, comentarios `--` y `/* */`. PostgreSQL añade los comentarios de bloque anidados,
  las cadenas `E'…'` con barra invertida y los cuerpos `$$ … $$` o `$etiqueta$ … $etiqueta$` (un `$`
  dentro de un identificador, como `a$b`, no abre nada). MySQL añade la barra invertida en todas las
  cadenas, los comentarios `#`, el `--` que solo comenta si lo sigue un espacio (`SELECT 5--1` es
  `5 - -1`) y los comentarios `/*! … */` y `/*+ … */`, que se conservan porque el motor los ejecuta.
  Los demás comentarios se quitan. Recorre el guion con `strcspn` en vez de una expresión regular:
  una expresión con recursión agotaba la pila de PCRE con un comentario de 9 KB, devolvía cero
  sentencias y la migración quedaba anotada sin haber corrido nada.
- **No se entiende:** `DELIMITER` (es del cliente `mysql`, no del servidor), el `BEGIN ATOMIC … END`
  de PostgreSQL 14 (su `;` interior parte la sentencia; se escribe con `AS $$ … $$`), el modo
  `NO_BACKSLASH_ESCAPES` ni `ANSI_QUOTES` de MySQL, ni los identificadores `[…]` de SQLite.
- **El fallo dice en qué migración y en qué sentencia**, con el mensaje del motor.
- No hay candado: dos procesos que migran a la vez pueden aplicar la misma, y el segundo falla al
  anotarla. Se migra desde uno, al arrancar. Para probar el lote entero en integración continua
  basta `correr()` sobre una base vacía y desechable.

### Sesiones

La `Tabla` de [Sesiones](#sesiones) sigue con su propio PDO sobre SQLite: necesita `BEGIN IMMEDIATE`,
`rowid` y WAL, que son de SQLite, y pasarla a `Db` no le quitaba líneas. Un almacén de sesiones en
PostgreSQL o MySQL, como `JdbcSessions` en Java, sería una clase `Almacen` de tres métodos sobre
`Db`; no está hecho.

### Pruebas

`pruebas/prueba_datos.php`. La misma batería —claves generadas, tipos, minúsculas, parámetros con
nombre, un valor con SQL dentro, octetos, páginas, transacciones, anidadas y condenadas, DDL en una
anidada, repositorio y migraciones— corre
siempre contra SQLite en memoria, y contra PostgreSQL 16 en `127.0.0.1:55432` y MySQL 8 en
`127.0.0.1:53306` (base `ceropruebas`; `postgres` y `root`, clave `cero`) si responden. Si no, la
prueba escribe `omitido: … no está accesible` y pasa, como en Java. La reconexión solo se prueba en
los dos servidores. No citan requisitos: el contrato todavía no tiene una sección de datos.

```bash
docker run -d --name cero-pg -p 127.0.0.1:55432:5432 -e POSTGRES_PASSWORD=cero -e POSTGRES_DB=ceropruebas postgres:16-alpine
docker run -d --name cero-my -p 127.0.0.1:53306:3306 -e MYSQL_ROOT_PASSWORD=cero -e MYSQL_DATABASE=ceropruebas mysql:8
php pruebas/correr.php pruebas/prueba_datos.php
```

## Seguridad

`SEG-001`–`SEG-028`, en `pruebas/prueba_seguridad.php`, `prueba_saneado.php` y
`prueba_validacion.php`. El código está en `cero/Seguridad.php`, `cero/Saneado.php` y
`cero/Validacion.php`; `Servidor` solo le pasa la petición y la respuesta a `Guardia`.

```php
servidor()
    ->cabeceras(new Cabeceras(enmarcado: 'SAMEORIGIN', csp: "default-src 'self'"))
    ->cors(new Cors(['https://app.pe'], credenciales: true))
    ->csrf(new Csrf(exentas: ['/api/publico']))
    ->limitador(new Limitador(cupo: 100, ventana: 60))
    ->get('/token', fn(Sesion $s) => token_csrf($s))
    ->post('/altas', validado(['nombre' => new Campo('string', maximo: 20)], fn(object $datos) => $datos->nombre));
```

| Pieza | Por defecto | Requisitos |
|---|---|---|
| `Cabeceras` | encendida | `SEG-001`–`SEG-007` |
| `Cors` | apagado | `SEG-008`–`SEG-014` |
| `Csrf` | apagado | `SEG-015`–`SEG-019` |
| `Limitador` | apagado | `SEG-020`–`SEG-022` |
| `sanear_html`, `sanear_texto`, `sanear_nombre` | funciones | `SEG-023`–`SEG-026` |
| `validado` y `Campo` | por ruta | `SEG-027`, `SEG-028` |

**Cabeceras en toda respuesta.** `nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy:
strict-origin-when-cross-origin` y `Permissions-Policy: camera=(), microphone=(), geolocation=()`
van en lo que sale de `responder` —también el 404, el 405, el 500, el 429 y el `OPTIONS *`— y en lo
que no pasa por ahí: los rechazos del parser (400, 408, 413, 417, 431, 505, 503 por memoria), el 500
de una respuesta imposible de enviar y el 503 por conexiones. En HTTP/2 es igual: todos esos, y el
rechazo de un flujo (408, 413, 503), salen de `$servidor->rehusada()`, y `$enlace->contestar()` pone
`$peticion->cliente` para el limitador en los dos protocolos. HSTS solo sale con
`$peticion->segura` (`SEG-005`), así que por el socket nunca, porque no hay TLS. No hay CSP salvo que
se declare (`SEG-006`). `enmarcado: null` quita `X-Frame-Options` sin tocar lo demás (`SEG-007`), y
`->cabeceras(null)` apaga todo. Una cabecera que la acción ya puso se respeta; `Vary` se suma.

**CORS.** Sin `Origin`, ninguna cabecera CORS (`SEG-011`), pero sí `Vary: Origin`, para que una caché
no sirva a un origen lo que se respondió a otro (`SEG-009`). Un origen ajeno en una petición simple
recibe su respuesta sin permiso: no se bloquea, porque ya llegó y quien decide es el navegador
(`SEG-010`). Un preflight —`OPTIONS` con `Origin` y `Access-Control-Request-Method`— de un origen
ajeno, o que pide un método o una cabecera no anunciados, recibe 403 (`SEG-013`); uno admitido, 204
con métodos, cabeceras y `Max-Age` (`SEG-012`). El comodín con credenciales no se deja construir
(`SEG-014`), ni un origen que no sea `esquema://anfitrión[:puerto]` en minúsculas: con
`https://app.pe/` o `HTTPS://App.pe` en la lista, ningún navegador casaría, porque el `Origin` que
mandan no lleva barra ni mayúsculas. El 429 también lleva CORS: si no, el navegador no deja que la página lea el error.

**CSRF.** Los métodos que escriben necesitan el token en `X-CSRF-Token` o, en un formulario
`application/x-www-form-urlencoded`, en el campo `_csrf`. `token_csrf($sesion)` lo crea —32 octetos
de `random_bytes` en hexadecimal— y lo guarda en la sesión con la clave `cero_csrf`; así el token es
de esa sesión y no de otra (`SEG-017`). Se compara con `hash_equals`. Repetir la cabecera, mandarla
vacía o sin cookie es 403. La comprobación corre después del router y del middleware, así que un 404
o un 405 siguen siendo lo que son, y antes de la acción, que no corre: un middleware que escribe
algo por su cuenta antes de llamar a `$siguiente` lo hace sin token. Un formulario
`multipart/form-data` lleva el token en la cabecera: la comprobación no abre el multipart para
buscar `_csrf`. **`rotar()` quita el token**: si no, quien
plantó una sesión antes del inicio de sesión conocería el token de después. Las exenciones casan
por segmento completo con la misma función que las rutas ignoradas de las métricas: `/api/publico`
exime `/api/publico/x` y no `/api/publicoSECRETO` (`SEG-019`); eximir la raíz no se deja construir.

**Límite de peticiones.** Ventana fija para todo el proceso: al pasar `ventana` segundos, todas las
cuentas vuelven a cero a la vez y su memoria se suelta de una. La clave es **la dirección del
cliente**, nunca la ruta ni el puerto (`SEG-022`): cuatro octetos para IPv4, los ocho de la red /64
para IPv6 (un cliente tiene la /64 entera) y una IPv4 dentro de IPv6 cuenta como la IPv4. La
dirección se le pide al sistema solo si hay limitador o `Acceso(cliente: true)`, y no se escribe en
ningún log. Las respuestas llevan `X-RateLimit-Limit` y `X-RateLimit-Remaining` (`SEG-021`); al
pasarse, 429 con `Retry-After` hasta el final de la ventana (`SEG-020`).

**Las cuentas tienen tope**, que es la prueba que `spec/seguridad.md` deja pendiente: como mucho
`maximo` (100 000) cuentas por dirección y 256 compartidas, y todas cuentan desde que se pone el
limitador, 128 octetos cada una, en el presupuesto del proceso (`topes(memoria:)`), el mismo que usan
los cuerpos y las sesiones: 12,8 MB con los valores por omisión. Si no caben, `->limitador()` lanza
`InvalidArgumentException`; si un `topes(memoria:)` posterior deja el presupuesto por debajo de lo
reservado, lo dice `validar()` y `escuchar` no arranca. Así el limitador nunca pide memoria con el
proceso lleno. Un limitador es de un solo servidor: atarlo a otro lanza.

Cuando la tabla está llena, un cliente sin cuenta va a una de las **256 compartidas**, la que toca a
su red gruesa (la /16 en IPv4, la /48 en IPv6) por `crc32`, y esa se limita igual: rotar
direcciones no da cupo nuevo, ni a uno mismo ni a nadie, y nadie se queda sin contar. Lo que queda:
quien llena la tabla y sigue llegando comparte cuenta con los recién llegados de **su misma /16 o
/48**, y con los de otra red que caigan en la misma de las 256 (una de cada 256). Si la tabla la
llenan muchas redes gruesas distintas, se llenan muchas compartidas. Probado con 2 000 direcciones de
dos /48 contra un tope de 100 y 50 clientes nuevos de 50 /16 distintas: los 50 tienen
su cupo entero; con una sola compartida, ninguno.

Una primera versión echaba la cuenta más vieja para hacer sitio y apuntaba cada cuenta al crearla:
con el presupuesto lleno, tras vaciarse la ventana no cabía ninguna y todas las peticiones pasaban
sin contarse, y antes de eso un atacante con tres direcciones contra un tope de dos se devolvía su
propio cupo (60 de 60 atendidas). Medido en un Apple M1 Pro con macOS 26.6.2 y PHP 8.5.10, con
100 000 direcciones distintas: 8,4 MB de verdad con IPv4 (84 octetos por cuenta) y 9,2 MB con IPv6
(92), frente a los 12,8 MB reservados; 0,8–0,9 µs por petición; con 300 000 direcciones, la tabla
se queda en 100 000.

**Saneado.** `sanear_html` es una **lista de lo permitido**: `p b i em strong a ul ol li br code pre
blockquote div span`, y en `a` solo `href` y `title`. Un `href` se decodifica, se le quitan los
controles y los espacios y solo pasa sin esquema o con `http`, `https` o `mailto`. La salida no copia
nada de la entrada: cada etiqueta se escribe de nuevo, con sus atributos entre comillas y escapados,
y todo el texto sale escapado. Por eso `<<b></b>script>` da `&lt;<b></b>script&gt;`, que es texto, y
una lectura distinta de la del navegador puede quitar de más, pero no dejar pasar marcado.
`script`, `style`, `iframe`, `svg`, `math`, `template`, `noscript`, `textarea` y los demás que
llevan contenido peligroso se quitan con todo lo que tienen dentro hasta su cierre; otra etiqueta
desconocida se quita y su texto se queda. Lo abierto se cierra en orden y al final, un cierre sin
apertura se tira y el anidamiento no pasa de 100. `sanear_texto` hace lo mismo sin dejar ninguna
etiqueta. `sanear_nombre` se queda con lo que va detrás del último `/` o `\`, cambia lo que no es
`A-Za-z0-9._-` por `_`, quita puntos y `_` de los bordes, antepone `_` a los nombres reservados de
Windows, corta en 255 octetos y nunca devuelve vacío: `archivo`, o `archivo.pdf` si de
`日本語.pdf` solo queda la extensión. Con `sanear_nombre($n, true)` se
quedan también las letras, las marcas y las cifras de cualquier alfabeto, y el corte no parte un
carácter; es lo que usa `descarga`. La descarga ya no pone su propio `nosniff`: lo pone
`Cabeceras`, así que `->cabeceras(null)` también lo quita de las descargas.

**El saneado es lineal.** Cada pieza se lee con una expresión anclada y con cuantificadores
posesivos, y una etiqueta sin `>` llega hasta el final de la entrada (como en el navegador, que la
tira) en vez de reintentarse en cada `<`. Dentro de la etiqueta, una comilla solo abre un valor
detrás de `=`; un valor sin comillas acaba en un espacio o en `>`, así que `href=/o'neil` es un
valor y `class=x"y` otro, y lo que sigue se lee bien. La primera versión abría un valor en cualquier
comilla, y una suelta se llevaba el resto del documento. Posesivo no quiere decir gratis: PCRE cuenta
cada vuelta del grupo de atributos contra `pcre.backtrack_limit`, y una sola etiqueta con 500 000
atributos lo agotaba. Por eso una etiqueta tiene como mucho 64 atributos; la que tiene más se tira
hasta su `>`, con lo que tenga dentro, y su texto se queda. Si aun así `preg_match` falla, se salta
hasta el `<` siguiente y se sigue. Los comentarios se saltan con `strpos`, y el contenido de `script`
y los demás, hasta un `</script` seguido de espacio, `/` o `>`, como en el navegador: `</scriptx>`
no cierra nada. Un cierre busca su apertura con una cuenta por etiqueta, así que cada una entra y
sale de la pila una vez. Medido en la misma máquina, repitiendo cada forma hasta 128 KiB, 1 MiB y
4 MiB:

```php
$html = str_repeat('<p><b>', intdiv(1 << 20, 6));
$t = hrtime(true);
Cero\sanear_html($html);
printf("%.1f ms\n", (hrtime(true) - $t) / 1e6);
```

| Entrada hostil | 128 KiB | 1 MiB | 4 MiB |
|---|---|---|---|
| `<div>` anidados y cerrados | 7,3 ms | 54 ms | 216 ms |
| `<b>` abiertos y `</i>` cruzados | 10 ms | 83 ms | 333 ms |
| `<p><b>` sin cerrar | 13 ms | 107 ms | 427 ms |
| `<a<` sueltos | 0,1 ms | 1,0 ms | 3,9 ms |
| `<a title="` repetido | 0,1 ms | 0,5 ms | 2,0 ms |
| `<!--` sin cerrar | 0,6 ms | 4,9 ms | 20 ms |
| `<script>` sin cerrar | 0,2 ms | 1,2 ms | 4,7 ms |
| `<<b></b>script>` | 11 ms | 86 ms | 347 ms |
| `<script>` y `</scriptx` repetido | 1,2 ms | 9,8 ms | 40 ms |
| `<b ` y `"a"` repetido | 0,1 ms | 0,9 ms | 3,7 ms |
| etiquetas de 70 atributos | 0,8 ms | 5,9 ms | 24 ms |
| `<a x=y ` repetido | 0,1 ms | 0,5 ms | 2,0 ms |
| cierres de más | 6,1 ms | 49 ms | 194 ms |
| enlaces con atributos | 5,4 ms | 42 ms | 172 ms |

Ocho veces más entrada, ocho veces más tiempo. La primera versión leía los comentarios con `.*?`:
con 1 MiB de `<!--`, PCRE se quedaba sin pila, `preg_match` fallaba y el bucle no avanzaba nunca.
Lo encontró esta medida, no las pruebas; ahora hay una con 4 MiB.

**Validación.** `validado($esquema, $accion)` envuelve una acción. El cuerpo tiene que ser
`application/json` (si no, 415) y JSON que se entienda (si no, 400, el mismo de `$p->json()`). Aquí
un número que no cabe en 64 bits se lee como número, no como texto: no vale para un `string` ni para
un `int`, sí para un `float`; `1e400`, que sale infinito, no vale para ninguno. Si se
entiende pero no vale, 422 con todos los campos que fallan y por qué (`SEG-028`):

```json
{"error":"el cuerpo no es válido","campos":{"nombre":"es obligatorio","edad":"debe ser al menos 0","rol":"no se admite"}}
```

`Campo` es `string`, `int`, `float` o `bool`, con `requerido`, `minimo`, `maximo` (caracteres, no
octetos, para el texto) y `patron`, una expresión de PHP entera. Un `int` no acepta `true`, `1.5`,
`"30"` ni un número que no cabe en 64 bits; un campo que no está en el esquema no se admite. Un tipo
desconocido o un patrón roto fallan al construir el `Campo`. La acción recibe el objeto decodificado
y la petición, cuyo `cuerpo` sigue siendo el que llegó (`SEG-027`).

**Lo que cuesta.** Con el mismo bucle de 200 000 peticiones sin socket de «Observabilidad», en
cuatro rondas:
8,0 µs por petición sin cabeceras (`->cabeceras(null)`), 9,4 µs con las de por omisión y 11,2 µs con
cabeceras, CORS y limitador.

## Pagos

`PAG-001`–`PAG-030`, en `pruebas/prueba_pagos.php`. El código está en `cero/Pagos.php`; el contrato,
en [`spec/pagos.md`](../spec/pagos.md), y la guía, en [`docs/pagos.md`](../docs/pagos.md).

```php
servidor()
    ->idempotente()
    ->aviso('/pagos/aviso', (string) getenv('SECRETO_AVISOS'), function (Peticion $p) {
        $evento = $p->json();
        return ['id' => $evento->id];
    })
    ->post('/cobros', fn(Peticion $p) => cobrar($p->json()));
```

**`aviso($camino, $secreto, $accion)`** registra un `POST` que solo llega a la acción si la cabecera
`Firma: t=<segundos>,v1=<hex>` trae un HMAC-SHA256 del secreto sobre `<t>.<cuerpo crudo>`, calculado
con `hash_hmac` y comparado con `hash_equals` sobre los octetos. El orden es: tope (413, con 1 MiB por
omisión; el tope vale para el patrón de la ruta, `/avisos/{proveedor}` incluido, y se aplica al leer
las cabeceras, en HTTP/1.1 y en HTTP/2), cabecera (400), tolerancia y firma (401 con
`WWW-Authenticate: Firma` y el mismo cuerpo siempre), repetición (200 sin acción), JSON (400) y
acción (2xx, o 500 si lanza o devuelve 5xx; el aviso no cuenta como visto). Un secreto de menos de
16 octetos falla al registrar. La ruta queda fuera de `Csrf` y de `idempotente()` sin nombrarla.
Para otro proveedor con el mismo formato: `aviso('/stripe', $secreto, $accion, cabecera:
'Stripe-Signature', tolerancia: 300, tope: 1 << 20)`. Los avisos vistos se olvidan al salir de la
tolerancia.

**`idempotente($claves = new MemoriaDeClaves())`** vale para todo `POST` y `PATCH` que traiga
`Idempotency-Key`. La clave se guarda por identidad (`Authorization` y el valor de la cookie de sesión,
aunque llegue en otro campo `Cookie`; las demás cookies no cuentan) con la huella de la petición (SHA-256 del método, el camino, la
consulta y el SHA-256 del cuerpo, separados). La misma clave y huella recibe la primera respuesta con
`Idempotent-Replayed: true`, sin `Set-Cookie`; otra huella, 422; en curso, 409. Si la acción
empezó, la clave se gastó durante 24 h: lo que respondió, con cualquier estado y con sus cabeceras,
se guarda y se repite, también un 5xx, un `Rechazo`, lo que responde un `manejar()` o el 500 de una
respuesta que no se puede formar (un `NAN` en el JSON, un estado 999). Lo que se rechaza antes de la
acción (CSRF, limitador, tope, la propia clave mal formada) no la toca. Una respuesta de más de
64 KiB, cabeceras incluidas, se entrega pero no se guarda: la repetición recibe 409 y el registro
anota un `AVISO` sin la clave.

| Almacén | Para qué |
|---|---|
| `MemoriaDeClaves(maximo: 100000, tope: null)` | un proceso; sin `tope`, la cuarta parte de `memory_limit`, hasta 256 MiB; cada clave en vuelo cuenta 64 KiB, sin reservar la memoria (unas 500 a la vez con los 128 MB de siempre); lleno, 503 con `Retry-After` antes de la acción, sin olvidar claves vivas |
| `TablaDeClaves($archivo, tabla: 'idempotencia')` | SQLite compartido entre procesos de una máquina; «en curso» se mira y se inserta dentro de un `BEGIN IMMEDIATE` |

«En curso» no vence mientras viva el proceso que corre la acción, por lenta que sea. Una acción de PHP
bloquea el bucle y no podría renovar un plazo, así que `TablaDeClaves` no usa plazo: cada almacén
tiene bloqueado con `flock` un archivo `<archivo>-vivo-<id>` junto a la base, y el sistema lo suelta
cuando el proceso muere, también con `SIGKILL`. Otro proceso que encuentra la marca prueba ese
bloqueo: si sigue puesto responde 409, y si no, la toma. Por eso la base tiene que estar en un disco
local, y esos archivos no se borran con el servidor en marcha; una caída deja el suyo, vacío.

Un almacén propio implementa `Claves`: `tomar()` devuelve la reserva (un texto) si la clave es nueva,
o `[huella, respuesta]` si ya estaba, con `null` de respuesta mientras sigue en curso. `guardar()`
recibe esa reserva y no hace nada si la marca ya es de otra petición. Si el almacén
falla antes de la acción, 503 con `Retry-After`; si falla después, la respuesta sale igual y el fallo
queda en el registro.

La respuesta guardada dura 24 h desde que la acción terminó. En un proceso la acción bloquea el bucle, así que dos
peticiones con la misma clave se atienden una tras otra y la segunda recibe la repetición; el 409 de
«en curso» se ve entre procesos que comparten una `TablaDeClaves`. `conforme.php` tiene CSRF
encendido, con `/eco`, `/control` y `/pagos/cobro` exentas, y las rutas `/pagos/aviso`,
`/pagos/cobro`, `/pagos/protegido` y `/pagos/cuenta` que pide `spec/banco/pagos.py`.

## Observabilidad

`spec/observabilidad.md` pide salud, un log con niveles, métricas y un log de acceso
(`OBS-001`–`OBS-023`), y deja el formato libre. Como en Python, aquí el formato no es libre: las
métricas van en **texto de Prometheus 0.0.4**, el acceso en el **Common Log Format de NCSA**, y los
nombres de las series son los de Python, para que un mismo juez lea los dos. Todo está en
`cero/Observabilidad.php`; `Enlace`, la base de `Conexion` y `Http2`, solo llama a
`$servidor->observar()` con la respuesta que sale. Las pruebas están en
`pruebas/prueba_observabilidad.php` y citan los 23 requisitos.

```php
$salud = (new Salud(plazo: 2, reposo: 10, vigencia: 5))->comprobacion('bd', fn(float $plazo) => $bd->ping($plazo));
$metricas = new Metricas(ignoradas: ['/salud', '/metricas']);
servidor()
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
| el estado que se anota | el que sale, en `$enlace->contestar` y `$enlace->rechazada` | `OBS-012` |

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
php -r 'require "php/cero.php"; $s = (new Cero\Salud())->comprobacion("bd", function () { usleep(1900000); return true; }); Cero\servidor()->get("/vida", $s->vivo(...))->get("/lista", $s->listo(...))->escuchar(18950);' &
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
imposibles de enviar van a este registro con nivel `ERROR` y origen `cero`.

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
`/salud/vida` y no `/saludable`. `prefijos()` las compila a una sola expresión regular al construir,
y es la misma que usan las exenciones de CSRF; ignorar la raíz no se deja construir.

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
como acceso a la vez, y exige el 200 y el 500 de siempre con su cuerpo. Antes, una función de
registro que lanzaba salía de `responder`, y el bucle, al anotar ese fallo con la misma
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

**Lo que cuesta.** Medido en un Apple M1 Pro con macOS 26.6.2 y PHP 8.5.10: el `conforme.php` sin
observabilidad contra el de ahora, con métricas y acceso a un archivo encendidos, en cuatro rondas
alternadas.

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
$s = Cero\servidor()->get('/rut/a/{x}', fn(string $x) => "x=$x")->metricas(new Cero\Metricas())->acceso(new Cero\Acceso('/tmp/a.log'));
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

## Estáticos, subidas y gzip

El contrato todavía no numera requisitos para ninguna de las tres cosas, así que sus pruebas
(`prueba_estaticos.php`, `prueba_multiparte.php`, `prueba_compresion.php`) no citan ninguno: cada
regla tiene su prueba con nombre propio, para poder citarla cuando exista. El comportamiento sigue
al de `java/cero-http`, salvo donde se dice.

### Estáticos

```php
servidor()
    ->get('/api/hola', fn() => 'hola')
    ->estaticos('/', __DIR__ . '/publico', spa: true)
    ->estaticos('/descargas', '/srv/descargas', cache: 'public, max-age=600', documento: 'no-store');
```

`estaticos($prefijo, $carpeta, spa:, indice:, cache:, documento:)` registra `GET $prefijo` y
`GET $prefijo/*`; `HEAD` sale de `GET` como en cualquier ruta, y otro verbo es 405 con `Allow: GET,
HEAD`. Las rutas de la aplicación ganan al comodín, así que `/api/hola` sigue siendo suya. Una
carpeta que no existe es una `InvalidArgumentException` al registrar, y montar dos veces el mismo
prefijo, o `/` junto a una ruta `GET /`, es la de ruta duplicada.

- **No se sale de la carpeta.** El camino se decodifica una sola vez (`%252e` llega como `%2e`
  literal). Se rechaza con 404 lo que lleva un NUL y cualquier segmento que empiece por punto, que
  cubre `..`, `.`, `%2e%2e%2f`, `..%5c` y los archivos ocultos como `.env` o `.git/`. Lo que queda
  pasa por `realpath`, que resuelve los enlaces simbólicos, y tiene que caer dentro de la carpeta:
  un enlace que apunta fuera es 404, uno que queda dentro se sirve. La regla del punto se aplica
  también al camino ya resuelto, así que un enlace `pista.txt -> .env` es 404. `a..b.txt` es un
  nombre, no un salto. Solo se sirven archivos regulares: un FIFO, un dispositivo o un socket es
  404. Java no rechaza los archivos ocultos.
- **Tipo por extensión** con la tabla de Java (`MIME`); lo que no está es
  `application/octet-stream`. El JavaScript va como `text/javascript`, que es lo que pide el RFC 9239.
- **Validadores.** `ETag` fuerte de tamaño y fecha en hexadecimal y `Last-Modified`.
  `If-None-Match` compara en débil, admite listas y `*`, y manda sobre `If-Modified-Since`, que
  solo vale con una fecha IMF-fixdate exacta (`Sun, 06 Nov 1994 08:49:37 GMT`): `tomorrow`, otra
  zona o un día de la semana que no cuadra se ignoran, y los dos formatos obsoletos del RFC 9110
  también. El 304 lleva lo mismo que llevaría el 200: `ETag` —el débil, si el cliente recibiría la
  versión comprimida—, `Last-Modified`, `Cache-Control` y `Vary`, sin cuerpo.
- **`Cache-Control`.** El HTML lleva `documento` (`no-cache` por defecto) y nunca `immutable`: es
  el fallo que tuvo Java, un `index.html` inmutable congela la página. Un nombre con huella
  —un segmento de 8 o más letras y cifras con al menos una de cada, justo antes de la extensión,
  como `app.3f9a1c2b.js` o `index-BRrqfS5z.js`— va `public, max-age=31536000, immutable`. El
  resto lleva `cache`, `no-cache` por defecto: se revalida con el `ETag` cada vez, que es lo que
  no se equivoca. La huella no reconoce los nombres con guion dentro (`index-D-3fGh1a.js`) ni
  `my-component-v2.js`: el error va siempre del lado de revalidar.
- **`Range`, un solo intervalo:** `bytes=a-b`, `bytes=a-` y `bytes=-n`, con espacios. Fuera del
  archivo o `bytes=-0` es 416 con `Content-Range: bytes */tamaño`. Varios intervalos, un intervalo
  al revés (`5-3`), otra unidad o algo mal escrito se ignoran y sale el archivo entero, como
  permite el RFC 9110 §14.2; Java responde 416 al intervalo al revés. `If-Range` compara en fuerte
  con el `ETag` o con la fecha exacta; si no casa, sale entero. Un archivo vacío no tiene rangos.
  El 206 y el 416 de un tipo que se comprimiría llevan `Vary: Accept-Encoding` como el 200.
- **Una sola página (`spa: true`).** Un camino que no existe recibe `indice` con 200 si su último
  segmento no tiene extensión o si el cliente pide `text/html`; un `.css` que falta sigue siendo
  404. Un camino rechazado por salirse de la carpeta también recibe la página, nunca el archivo.
- **Un directorio** sirve su `indice`, con barra al final o sin ella.
- **Lo que no se puede leer es 404 antes de las cabeceras.** El archivo se abre una vez antes de
  responder, también el grande, así que uno sin permiso de lectura no manda un 200 y se corta.

**Los archivos grandes no se leen enteros.** Hasta 1 MiB se lee de una vez y es una respuesta
como cualquier otra, que se puede comprimir. Por encima, el cuerpo de la `Respuesta` es un `Tramo`:
el camino, desde dónde, cuánto y la huella del archivo (tipo, inodo, tamaño y fecha). En HTTP/1.1
la cola de salida de `Conexion` lee 64 KiB cada vez que se vacía el trozo anterior; en HTTP/2 cada
trama DATA lee lo suyo cuando su flujo tiene crédito, como mucho 64 KiB aunque el cliente anuncie
tramas de 16 MiB. Al presupuesto del proceso va lo que está en memoria, un trozo por conexión o
por flujo, y `contestar` pide que quepan 64 KiB antes de empezar. El archivo se abre, se lee y se
cierra en cada trozo, para que 128 flujos de HTTP/2 no gasten 128 descriptores, que en este bucle
no pueden pasar de 1024. Se abre con `fopen(..., 'rbn')`, sin bloquear: un FIFO puesto en lugar
del archivo entre dos trozos no cuelga el bucle esperando a un escritor, y su tipo no casa con la
huella. Si entre dos trozos el archivo cambia de tipo, inodo, tamaño o fecha, no se mandan octetos
de otro archivo con la longitud del primero:
en HTTP/1.1 se cierra la conexión, y en HTTP/2 el flujo recibe `RST_STREAM INTERNAL_ERROR` y los
demás siguen. Un middleware que lea `$respuesta->cuerpo` de un estático grande encuentra el
`Tramo`, no una cadena.

Medido en el Apple M1 Pro con macOS 26.6.2 y PHP 8.5.10, con `memory_limit` de 128 MiB y un
archivo de 100 MiB:

| Qué | Resultado |
|---|---|
| `curl` por HTTP/1.1, tres corridas | 0,066–0,070 s |
| `curl --http2-prior-knowledge`, tres corridas | 0,140–0,162 s |
| un cliente lento por HTTP/1.1 (lee 256 KiB cada 50 ms; 22 s) | el montón de PHP no se mueve: 6,3 MB antes y durante |
| 10 clientes lentos por HTTP/1.1 (1 GB en 22 s) y, a la vez, 5 por HTTP/2 a 5 MB/s | montón 8,4 MB como mucho; RSS 35 MB como mucho |

El montón es `memory_get_usage(true)` pedido al propio servidor cada segundo, y el RSS, `ps -o
rss`, desde un cliente en Python que abre las conexiones lentas, contra un servidor que solo tiene
`estaticos` y una ruta `/memoria`. De los 6,3 MB, 3,5 son la tabla de Huffman que el primer
cliente HTTP/2 hace construir; un proceso recién arrancado está en 2,1 MB, y uno que acaba de
mandar los 100 MiB a `curl` por HTTP/1.1, también. Leer el archivo entero habría sido imposible:
100 MiB no caben en el presupuesto de 64 MiB y la respuesta habría sido 503. `sendfile` no está:
PHP no lo expone.

Con 20 conexiones HTTP/2 que anuncian tramas de 16 MiB y ventanas de 2^31-1, piden un archivo de
20 MB y no leen (`h2mem.py` del revisor), el RSS pasaba de 19 a 96 MiB y el montón llegaba al techo
de `holgura()`, que dejaba a todos en 503; con el tope de 64 KiB por trama queda en 30 MiB, desde
27 en reposo.

### Subidas `multipart/form-data`

```php
->post('/subir', function (Peticion $p) {
    $foto = $p->parte('foto') ?? throw new Rechazo(400, 'falta la foto');
    file_put_contents("/srv/fotos/{$foto->archivo}", $foto->contenido());
    return ['titulo' => $p->parte('titulo')?->contenido(), 'octetos' => $foto->tamano];
})
```

`$p->partes()` da la lista de `Parte` y `$p->parte($nombre)`, la primera con ese nombre o `null`.
Cada `Parte` tiene `nombre`, `archivo` —`null` en un campo; en un archivo, el nombre que mandó el
cliente pasado por `sanear_nombre($nombre, true)`, así que `../../etc/mi foto.png` llega como
`mi_foto.png` y el original no se guarda—, `tipo` (`text/plain` si la parte no lo dice), `tamano`
y `contenido()`. Un `filename=""`, que es lo que manda un navegador cuando no se eligió archivo,
llega con `archivo` vacío (`''`) y `tamano` 0: un archivo que no se eligió, distinto de un campo
(`null`). `filename*` no se lee: el RFC 7578 §4.2 pide que no se use, y los navegadores mandan
`filename`. La barra invertida no escapa nada, como en el algoritmo de WHATWG que siguen los
navegadores (que mandan `"` como `%22`): `C:\fakepath\foto.png` llega como `foto.png`.

- **Se lee del cuerpo que ya está en memoria.** El cuerpo de la petición tiene su tope,
  `limiteCuerpo` (10 MiB), y cuenta en el presupuesto del proceso mientras llega, como cualquier
  otro: una subida que no cabe es 413 o 503 antes de que corra la acción. No hay archivos
  temporales. Es lo más simple que es seguro, porque todo lo que hay que acotar ya lo está; para
  subidas mayores se sube `limiteCuerpo` dentro del presupuesto. El precio es que un archivo de
  1 GB no se puede recibir sin tener 1 GB de memoria.
- **Las partes no copian el cuerpo.** Una `Parte` guarda dónde empieza y cuánto mide, y
  `contenido()` copia solo lo que se pide: medido, analizar 8 partes de 1 MiB ocupa 1 752 octetos
  y tarda 0,55 ms.
- **Topes:** 256 partes, la 257 es 413, como en Java; las cabeceras de una parte, 8 KiB, y pasarse
  es 400. Cada cabecera de parte tiene que ser `nombre: valor` con un nombre `token` y sin
  caracteres de control, y ninguna se puede repetir.
- **Lo mal formado es 400:** sin `boundary`, con uno vacío, de más de 70 caracteres o con
  caracteres que el RFC 2046 no admite; sin delimitador inicial o sin el de cierre; un delimitador
  seguido de otra cosa que no sea espacio y CRLF o `--`; una parte sin cabeceras, sin
  `Content-Disposition: form-data` o sin `name`; un parámetro repetido (`name`, `boundary`) o una
  lista de parámetros que no se deja leer entera. Otro `Content-Type` es 415. El preámbulo y el
  epílogo se ignoran, y el `boundary` puede ir entre comillas. Los parámetros de `Content-Type` y
  de `Content-Disposition` los lee la misma función, `parametros()`, de izquierda a derecha, así que
  un `boundary=` dentro de otro parámetro entre comillas no cuenta.

### gzip

Encendido por defecto, como en Java: una respuesta 200 de texto de entre 1 KiB y 1 MiB sale
comprimida si el cliente la acepta. `->comprimir(desde: 4096, hasta: 4 << 20, cache: 16 << 20)`
cambia el mínimo, el máximo y lo que se guarda, y `->comprimir(0)` lo apaga. Usa `gzencode` a
nivel 4, de la extensión `zlib`; un PHP compilado sin ella no comprime.

- **El cliente decide con `Accept-Encoding` y sus pesos:** `gzip`, `x-gzip` o `*` con `q` mayor
  que 0; `gzip;q=0` gana a `*`. Java solo busca la palabra `gzip`, así que a `gzip;q=0` le manda
  gzip.
- **Qué se comprime:** `text/*`, JSON, JavaScript, XML, XHTML, SVG, WebAssembly y los tipos
  `+json` y `+xml`, con estado 200 y el cuerpo en memoria. Nunca `text/event-stream`, nada con
  `Cache-Control: no-transform`, un 206 ni nada con `Content-Range`, nada que ya traiga
  `Content-Encoding`, ni un archivo que sale por trozos. Si comprimido no queda más corto, sale tal
  cual. Java comprime cualquier estado y cualquier tamaño.
- **Más de 1 MiB no se comprime**, porque se comprime en el bucle (ver abajo): un `/descarga` de
  32 MiB sale tal cual.
- **Lo estable se comprime una vez.** Una respuesta con `ETag` —todo estático— guarda su versión
  comprimida, con la suma `xxh128` del cuerpo como clave, hasta 8 MiB en total contados en el
  presupuesto del proceso; pasado el tope se suelta la más antigua, y si el presupuesto no da, se
  comprime y no se guarda. Lo que no lleva `ETag` se comprime cada vez y no se guarda: guardar
  respuestas dinámicas echaría a las estáticas.
- **`HEAD` no comprime.** Describe la versión sin comprimir, con su `Content-Length`, su `ETag`
  fuerte y el `Vary`, que es una de las dos que el servidor puede elegir, y así no paga la
  compresión para tirarla.
- **`Vary: Accept-Encoding`** va en toda respuesta que se habría comprimido, la reciba el cliente
  comprimida o no, sumado al `Vary` que ya hubiera (`Origin, Accept-Encoding`).
- **El `ETag` pasa a débil** (`W/"…"`) en la versión comprimida, porque no es la misma serie de
  octetos. Un `If-None-Match` con él sigue dando 304, y en `If-Range` no vale, que es lo correcto.
  Java deja el fuerte.
- **El mismo camino en los dos protocolos:** la compresión es lo último de `$servidor->responder`,
  después de la guardia, así que HTTP/1.1 y HTTP/2 ven la misma respuesta y la longitud es la
  comprimida.

**BREACH.** Comprimir una respuesta que lleva un secreto (un token CSRF, un identificador) junto a
algo que el atacante controla deja adivinar el secreto midiendo el tamaño de lo cifrado, letra a
letra. Solo importa con TLS: con `->tls(...)` o detrás de un proxy que lo termina.
Se deja encendido por paridad con Java y por lo que se gana en HTML y JSON. Cero no pone secretos
en los cuerpos que escribe él; una aplicación que mete `token_csrf()` en su HTML sí, y esa página
se protege poniéndole `Content-Encoding` a mano —no se toca lo que ya trae codificación— o
apagando todo con `->comprimir(0)`.

**La compresión corre en el bucle**, y mientras tanto no se atiende a nadie más. Medido con
`gzencode` en la misma máquina, sobre 1 MiB de código fuente del repositorio: nivel 1, 6,8 ms y
290 KB; nivel 4, 11,7 ms y 246 KB; nivel 6, 22,3 ms y 231 KB. El 4 cuesta la mitad que el 6 y
sale un 6 % más grande. Lo peor es un texto que no se deja comprimir: 1 MiB de octetos al azar,
16,8 ms a nivel 6. El tope de 1 MiB acota eso por respuesta; antes, un texto de 32 MiB en base64
costaba 858 ms por petición. Con `ab -k -c 8 -n 2000` contra un `app.js` de 1 MB servido con
`estaticos`: **38 pet/s** con gzip antes de guardar la versión comprimida, **1 550** después, y
1 590 sin gzip.

## Probar una aplicación

`Prueba` le habla a un `Servidor` sin abrir ningún socket: escribe la petición en bytes, se la da a
una `Conexion` como si llegara de la red y lee lo que esta deja en su cola. Pasa por el mismo parser,
el mismo middleware y la misma seguridad que en producción. Guarda las galletas entre peticiones,
así que una sesión sigue abierta de una petición a la siguiente, y la que llega con `Max-Age=0` se
borra.

```php
require __DIR__ . '/vendor/cero/php/cero.php';

use Cero\{Peticion, Sesion};
use function Cero\{prueba, servidor};

$servidor = servidor()
    ->get('/', fn() => ['hola' => 'mundo'])
    ->post('/entrar', fn(Peticion $p, Sesion $s) => $s->poner('usuario', $p->json()->usuario))
    ->get('/yo', fn(Sesion $s) => ['usuario' => $s->leer('usuario')]);

$cliente = prueba($servidor);
$cliente->post('/entrar', ['usuario' => 'ana'])->es(204)->fija('cero_sid');
$cliente->get('/yo')->es(200)->tipo('application/json')->vale('usuario', 'ana');
$cliente->get('/nada')->es(404);
echo $cliente->get('/')->json('hola');
```

| En `Prueba` | Hace |
|---|---|
| `get`, `delete` | la petición sin cuerpo |
| `post`, `put`, `patch` | con un segundo argumento, lo manda como JSON |
| `formulario($destino, $campos)` | `application/x-www-form-urlencoded` |
| `enviar($verbo, $destino, $tipo, $cuerpo)` | cualquier otra |
| `cabecera($nombre, $valor)` | la añade a todas las peticiones siguientes |
| `galleta($nombre)` | el valor que guarda, o `null` |

La respuesta, `Recibida`, tiene `estado()`, `cuerpo()`, `cabecera($nombre)`, `todas($nombre)` y
`json($camino)`, donde el camino va con puntos (`'lista.0.nombre'`). Las afirmaciones devuelven la
misma respuesta para encadenarlas: `ok()`, `es($estado)`, `tipo($tipo)`, `trae($cabecera,
$valor)`, `contiene($trozo)`, `vale($camino, $valor)` y `fija($galleta)`. Si una no se cumple lanza
`AssertionError` con la petición, lo esperado, lo que llegó, el estado y el principio del cuerpo:

```
GET /nada: se esperaba estado 200 y llegó 404
  estado: 404
  cuerpo: no encontrado
```

Para que la aplicación se pueda probar, el archivo que arma el `Servidor` lo devuelve en vez de
llamar a `escuchar`; `app.php` lo incluye y escucha. Las pruebas del propio cliente están en
`pruebas/prueba_prueba.php`. WebSocket y eventos del servidor no pasan por `Prueba`: se prueban con
un socket, como en `prueba_websocket.php` y `prueba_sse.php`.

## Un solo archivo

```bash
php -d phar.readonly=0 php/empaquetar.php            # deja php/cero.phar
php -d phar.readonly=0 php/empaquetar.php /otra/ruta/cero.phar
```

`Phar` viene con PHP. Crear un `.phar` necesita `phar.readonly=0`; usarlo no:
`require __DIR__ . '/cero.phar';` en lugar de `cero.php`, y lo demás igual. Son unos 220 KB, sin
comprimir. El `.phar` no se guarda en el repositorio: se construye.

## Cómo está hecho

Cada archivo de `cero/` tiene una tarea, y lo que comparten HTTP/1.1 y HTTP/2 está en un solo sitio:

| Archivo | Qué tiene |
|---|---|
| `Servidor.php` | la configuración, el bucle (`escuchar`, `vuelta`, `vigilar`, `atender`), `responder` —guardia, middleware, sesión, manejadores de error— y `rehusada()`, de donde sale toda respuesta de error que no escribe la aplicación. `positivos()` comprueba los ajustes numéricos de servidor, sesiones, limitador y salud |
| `Enlace.php` | lo que comparten `Conexion` y `Http2`: la cuenta en el presupuesto del proceso, el plazo de escritura que se reinicia cada 1 MiB, y el camino de una respuesta (`contestar`, `rechazada`): validación de estado y cabeceras con `$respuesta->campos`, presupuesto y observación, una línea de acceso y sus métricas por petición o por flujo |
| `Http.php` | el parser de HTTP/1.1 (`cabeza`, `Trozos`) y las reglas que usa también HTTP/2: el método (`token`, `destino`), el destino, el `Content-Length` (`longitud`) y los caracteres de control (`CONTROL`) |
| `Tls.php` | `Tls`, las opciones del contexto y la comprobación del par al arrancar, y `Saludo`, la conexión mientras dura el saludo TLS |
| `Conexion.php` | una conexión HTTP/1.1, como máquina de estados: recibe octetos y una hora, deja en cola lo que sale y, si ve el preámbulo o un `Upgrade: h2c`, deja el relevo en `$relevo`, que `$servidor->atender` pone en su lugar en el mismo turno |
| `Http2.php`, `Hpack.php` | la conexión HTTP/2 entera, con la misma forma que `Conexion`, y HPACK |
| `Cola.php` | la cola de salida de `Conexion` y de `Canal`: una lista de cadenas con lo enviado de la primera, que se vacía en tiempo lineal y junta varias en una escritura, y `Difusion`, la cuenta única de un marco compartido |
| `Canal.php` | lo que comparten `Socket` y `Eventos`: el `tope`, el traspaso desde `Conexion`, los plazos, `alCerrar`, que se llama una sola vez y después de la operación en curso, y las acciones de la aplicación, que si lanzan cierran el canal y quedan en el registro |
| `Tarea.php` | lo que devuelve `$servidor->cada`, con su hora prevista y `cancelar()` |
| `Socket.php`, `Eventos.php` | el apretón y los marcos de WebSocket, como máquina de estados; los eventos del servidor, que por HTTP/2 escriben en su flujo con `$http2->empujar` |
| `Peticion.php`, `Respuesta.php` | lo que ve la aplicación; `fichas()` parte las listas separadas por comas de `Connection`, `Upgrade`, `Transfer-Encoding`, `Vary` y CORS |
| `Ruta.php`, `Vinculo.php`, `Dependencias.php` | patrones y `Router`, la vinculación por tipo y el contenedor de dependencias |
| `Sesion.php` | `Sesion`, `Memoria` y `Tabla` |
| `Datos.php` | `Db`, `Binario`, `Repositorio`, `Migraciones`, `nombre()` para los identificadores y `sentencias()` para partir un guion |
| `Seguridad.php`, `Saneado.php`, `Validacion.php` | `Guardia` con `Cabeceras`, `Cors`, `Csrf` y `Limitador`; el saneado; `validado` y `Campo` |
| `Observabilidad.php` | `Registro`, `Salud`, `Metricas`, `Acceso`, y `prefijos()` para las rutas ignoradas y exentas |
| `Estaticos.php` | `Estaticos`, los tipos por extensión (`MIME`), los rangos (`rango()`), `fecha_http()` y `Tramo`, el cuerpo que se lee del disco por trozos; `largo()`, `en_memoria()` y `trozo()` tratan igual una cadena y un `Tramo`, para que `Conexion` y `Http2` no distingan |
| `Multiparte.php` | `Parte` y `partes()`, que usa `$peticion->partes` |
| `Compresion.php` | `Gzip`, que decide, comprime y guarda lo estable, y `acepta_gzip()`; `$gzip->comprimir` es lo último de `$servidor->responder` |
| `Prueba.php` | `Prueba` y `Recibida`, el cliente de pruebas sin socket |

`cero.php` los carga. No hay comentarios en el código, como en el resto del repositorio
(`python3 ../herramientas/comentarios.py --verificar .`); lo que hay que explicar está aquí.

**HPACK.** La tabla estática, la dinámica con su desalojo y Huffman en las dos direcciones. La
tabla de Huffman es la del apéndice B del RFC 7541, la misma que la de Rust; la respaldan la suma de
Kraft, que vale exactamente 1, y los vectores del apéndice C. Decodificar va octeto a octeto con una
tabla de saltos sacada del árbol la primera vez que hace falta (16 ms y 3,5 MB por proceso);
codificar no usa la tabla dinámica, como en los otros lenguajes, y comprime con Huffman solo lo que
sale más corto. Cualquier error de HPACK es de conexión, porque la tabla es estado compartido.

**Los flujos de HTTP/2.** El estado de un flujo se deduce: mayor que el último visto, ocioso;
abierto, si está en la tabla; si no, cerrado. De los cerrados se recuerdan los 256 últimos y quién
los cerró, porque el RFC pide cosas distintas: una trama sobre un flujo que cortamos nosotros se
descarta en silencio (el cliente pudo mandarla antes de ver el RST), y un HEADERS sobre uno que el
cliente ya terminó es `STREAM_CLOSED` para la conexión entera. Un DATA sobre un flujo cerrado que
no cortamos nosotros recibe un RST `STREAM_CLOSED`, que cuenta contra el tope de RST, y un HEADERS
sobre un flujo ya olvidado es un identificador que no avanza (`H2-007`). Los RST por un plazo o
tras un rechazo con respuesta (`cancelar`) no cuentan; los que corrigen al cliente (`cortar`), sí.

Las tramas que llegan en una misma lectura se procesan todas antes de repartir el crédito de
salida. Así un `WINDOW_UPDATE` y el que lo desborda, llegados juntos, encuentran el flujo todavía
abierto, que es lo que h2spec mira en `6.9.1`.

## Las pruebas y el banco

No hay PHPUnit: `pruebas/correr.php` carga los `prueba_*.php`, corre cada función que empieza por
`prueba_` y cuenta. El ID del requisito va en el nombre de la función, por ejemplo
`prueba_rut_008_literal_gana_a_variable`, y `./cero verificar` cuenta los IDs distintos que
aparecen en `pruebas/`. `correr.php` trae también lo que comparten los archivos: arrancar
`conforme.php` o un servidor a mano en otro proceso, `pedir` y `cabecera` para hablarle a
`$servidor->responder`, y `vaciar` y `hablarle` para hablarle a una conexión sin socket.

```bash
cd php
php pruebas/correr.php                       # las 506 pruebas propias: unos 20 s, más con PostgreSQL y MySQL
php conforme.php 8777 &                      # el servidor del banco
python3 ../spec/banco/correr.py 127.0.0.1 8777
python3 ../spec/banco/pagos.py 127.0.0.1 8777
python3 ../spec/banco/ataques.py php conforme.php
h2spec -h 127.0.0.1 -p 8777 --timeout 5
```

`prueba_socket.php` arranca `conforme.php` en un proceso aparte y le habla por un socket de
`127.0.0.1`: un cliente que corta a mitad de una respuesta de 8 MiB, 50 conexiones mudas que no
retrasan a la siguiente, un cliente que no lee, el tope de conexiones, el puerto ocupado y los
descriptores agotados. Las demás llaman a `Conexion` y a `$servidor->responder` sin socket.

`ataques.py` corre los catorce vectores de HTTP/1.1 (`HTTP-024` a `HTTP-033`) y los nueve de HTTP/2;
lo que dan, y h2spec, está en [HTTP/2](#http2). `./cero verificar` desde la raíz corre todo eso y
cuenta los requisitos.

Caudal de `conforme.php` con lo que trae encendido (métricas, y acceso a `STDOUT` mandado a
`/dev/null`), en el Apple M1 Pro con macOS 26.6.2 y PHP 8.5.10: entre 32 100 y 32 600 pet/s en
tres corridas con la máquina en reposo, y entre 27 900 y 28 400 en otras tres, alternadas con las
del código de antes de la última limpieza, que dio lo mismo (27 600–29 000). Las cifras valen dentro
de cada corrida.

```bash
php conforme.php 18931 > /dev/null 2>&1 &
ab -q -k -c 32 -n 50000 http://127.0.0.1:18931/
```

## Lo que falta

- **Más de un núcleo:** varios procesos con el mismo bucle, y medir si compensa. Es también la
  salida para una acción, una comprobación de salud o un candado de SQLite que bloquean el bucle.
  Con varios procesos, cada uno tendría sus métricas, sus cuentas del limitador y su `Memoria` de
  sesiones; `Tabla` sí se comparte.
- **Detrás de un proxy** todas las peticiones llegan de la misma dirección y comparten cupo. Leer
  `X-Forwarded-For` solo vale si el proxy es de confianza, y eso lo tiene que decir la aplicación.
- **Un almacén de sesiones entre máquinas**, que con `Almacen` es una clase de tres métodos.
- **Identificador de petición y trazado distribuido.** El contrato no los pide todavía, y
  `CONTRIBUIR.md` manda escribir el requisito antes que el código; el primero queda propuesto para
  `spec/observabilidad.md`.
- **Datos:** sesiones en PostgreSQL o MySQL sobre `Db`, inserción por lotes y un candado para
  migrar desde varios procesos a la vez. Ni la capa de datos ni sus pruebas citan requisitos,
  porque `spec/` no tiene una sección de datos.
- **Requisitos para estáticos, subidas y gzip:** sus pruebas no citan ninguno porque el contrato
  no los numera.
- **Subidas que no caben en memoria:** volcar a un archivo temporal las partes grandes según
  llegan, sin juntar el cuerpo entero. Hoy el tope es `limiteCuerpo`.
- **Estáticos:** varios intervalos en `multipart/byteranges`, servir un `.gz` ya comprimido junto
  al original, y `sendfile`. `fopen` con `n` se ha probado en macOS; en Linux abre igual con
  `O_NONBLOCK`, pero no se ha medido allí.
- **Requisitos para WebSocket y eventos del servidor:** el contrato no los numera, así que
  `prueba_websocket.php` y `prueba_sse.php` no citan ninguno; los casos de `medir/autobahn.py`
  podrían ser el juez común.
- **WebSocket:** ni subprotocolos (`Sec-WebSocket-Protocol`), ni `permessage-deflate`, ni WebSocket
  sobre HTTP/2 (RFC 8441), ni `wstest` de Autobahn corrido de verdad. No hay un tope por marco
  aparte del de mensaje.
