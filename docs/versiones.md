# Versiones

Cada versión publicada es **inmutable**: mismo número, mismo `sha256`, siempre. Si el contenido
cambia, cambia el número.

Eso no fue así al principio, y conviene decirlo: durante el 3 de agosto de 2026 el paquete de la
0.2.0 se rehizo unas ocho veces sin cambiar de número. Quien instalara por la mañana y quien
instalara por la noche tenían frameworks distintos y ninguna forma de saberlo. Lo señaló la
auditoría del portal FINESI, y de ahí sale esta regla.

---

## 0.9.0

Cierre de paridad de **Go, C# y TypeScript** en seguridad (`SEG-001`–`SEG-028`), manejo de errores y
variables con tipo (`RUT-014`–`RUT-016`, `RUT-018`, `RUT-022`, `RUT-027`–`RUT-031`), observabilidad
(`OBS-001`–`OBS-023`) y **HTTP/2 completo** (`h2spec` 145/146, `ataques.py` 23/23, `correr.py`
27/27). Se añade **TLS 1.2+ con ALPN `h2`/`http/1.1`** en Python (`h2spec` 146/146 sobre TLS),
además de tope/barrido de claves en `Limitador` de Rust y C++ y endurecimiento de `sanear_html` /
`sanear_nombre` en C++.

Rust (`rust/Cargo.toml`), Python (`python/pyproject.toml`) y C++ (`project(... VERSION 0.9.0)` en
`c++/CMakeLists.txt`) llevan el mismo número, `0.9.0`. Antes Rust y Python decían `0.1.0` y C++ no
tenía versión.

### Cambio incompatible: fuera las vistas

Sin `cero-view` ni `Live`; Cero es solo backend.

Salen `cero-view` (el motor de plantillas), `ViewRenderer`, `Live`, `Cero.views(...)`,
`Cero.live(...)`, `Result.view(...)` y `Controller.view(...)`. WebSocket y SSE se quedan en
`cero-http`. `ejemplo` pasa a ser una API JSON, y `cero new` genera un proyecto que depende solo
de `cero-core`.

### Quien lee despacio se corta en seco (`HTTP-030`)

En los ocho lenguajes, una respuesta que no avanza al ritmo mínimo termina con un RST y no con un
cierre normal. Con el cierre normal, Linux se quedaba varios MiB por conexión y los seguía entregando
al ritmo del cliente. Quien lee a tiempo no nota nada. En C#, `Cero.dll` lleva dentro su información
de depuración: .NET abría `Cero.pdb` con cada excepción y, con pocos descriptores libres, el proceso
moría.

### Java: una respuesta HTTP/2 parada ya no espera de más (`H2-031`)

Con la ventana a 0, si el cliente la abría con `SETTINGS` nadie avisaba al hilo que esperaba, y la
respuesta tardaba hasta 5 s en seguir. Ahora sigue en el acto.

### Cambios incompatibles y de comportamiento en Java

Lo de arriba no es lo único que rompe. Quien actualice desde la 0.8.0 tiene que mirar esto:

- **`ServerOptions` tiene dos componentes más**, `writeTimeoutMillis` y `http2MaxEnVuelo`. Es un
  `record` público, así que quien llame a su constructor canónico o lo deconstruya con un patrón de
  `record` deja de compilar. Con `ServerOptions.builder()` no cambia nada.
- **0 y los negativos ya no valen** en `idleTimeoutMillis`, `handlerTimeoutMillis`,
  `writeTimeoutMillis`, `maxBodyBytes` ni `http2MaxEnVuelo`: `build()` lanza
  `IllegalArgumentException` y el servidor no llega a escuchar (`HTTP-025`). Antes,
  `maxBodyBytes(0)` se aceptaba y `handlerTimeoutMillis(0)` quería decir «sin plazo».
- **Un `Sse` sobre HTTP/1.1 se corta a los 30 s.** No cambia de protocolo como un WebSocket, así
  que sigue dentro del manejador y el `Watchdog` lo cierra al pasar `handlerTimeoutMillis`, que
  por defecto son 30 s. Quien usaba `handlerTimeoutMillis(0)` para tener flujos SSE largos tiene
  que poner un número que los cubra, por ejemplo `handlerTimeoutMillis(24 * 60 * 60 * 1000)`
  para un día.
- **`Result.Kind.VIEW` ya no existe.** Un `switch` exhaustivo sobre `Result.Kind` deja de
  compilar hasta quitar ese caso.
- **HTTP/2 se defiende de HTTP/2 Bomb**, con lo que un cliente ve cosas nuevas:
  - una petición con más de 10 MiB de cuerpo (`maxBodyBytes`) recibe 413, o `RST_STREAM
    NO_ERROR` si la respuesta ya había empezado (`H2-055`);
  - pasar de 32 MiB de respuestas construidas y sin mandar en una conexión (`http2MaxEnVuelo`)
    cierra la conexión con `GOAWAY ENHANCE_YOUR_CALM`; una respuesta sola pasa siempre
    (`H2-054`);
  - `PING`, `WINDOW_UPDATE`, `SETTINGS` y `PRIORITY` ya no cuentan como actividad: una conexión
    que solo manda eso se cierra al pasar `idleTimeoutMillis` (`H2-053`);
  - un flujo que no recibe crédito para una trama en `writeTimeoutMillis`, 60 s, se corta con
    `RST_STREAM CANCEL` (`H2-052`).
- **Cada escritura de un WebSocket tiene 60 s** (`writeTimeoutMillis`): un cliente que no lee
  pierde la conexión en vez de retener el hilo.
- **`TestServer.start(...)` escucha en `127.0.0.1`**, no en todas las interfaces. Una prueba que
  llegaba al servidor por otra dirección de la máquina tiene que usar `127.0.0.1` o `localhost`.
- **Las peticiones que no casan con ninguna ruta van a una sola serie de `Metrics`,
  `(sin ruta)`.** Antes cada 404 o 405 abría una serie con su camino concreto, `GET /lo/que/sea`,
  y quien mandara caminos al azar hacía crecer las series sin tope (`OBS-014`). Un panel que
  filtraba los 404 por camino tiene que mirar ahora `ruta="(sin ruta)"`. Las rutas que casan
  siguen con su etiqueta `GET /patrón`.
- **Un camino que no empieza por `/` o que tiene `//` es 400** antes del manejador, en
  HTTP/1.1, HTTP/2 y `CeroServlet` (`RUT-038`); antes `//admin` casaba `/admin` sin pasar por un
  middleware que miraba `startsWith("/admin")`.
- **`CeroServlet` acepta multipart de hasta 10 MiB**, por archivo y por petición; antes eran
  20 MiB por archivo y 40 MiB por petición. Es el mismo tope que `maxBodyBytes` en el servidor
  propio. Quien suba más dentro de Tomcat recibe el error del contenedor; para subir el tope,
  `setMultipartConfig` sobre el registro del servlet.

### Java: la aplicación mínima, sin lo que toda aplicación repetía

Lo pide [la ley de la simplicidad](../CONTRIBUIR.md#la-ley-de-la-simplicidad). Antes y después:

```java
Cero.app()
        .host("127.0.0.1")
        .port(Integer.parseInt(System.getenv().getOrDefault("PUERTO", "8080")))
        .routes(r -> r
                .get("/saludo/{nombre}", c -> Map.of("saludo", "hola, " + c.pathVariable("nombre")))
                .post("/eco", c -> eco(c.bodyText())))
        .start()
        .await();
```

```java
Cero.app()
        .get("/saludo/{nombre}", c -> Map.of("saludo", "hola, " + c.variable("nombre")))
        .post("/eco", c -> Result.json(c.json()))
        .listen();
```

Lo nuevo, todo en `cero-core`:

- `Cero.get`, `post`, `put`, `patch` y `delete`: las rutas en la misma cadena. `Router.patch`, que
  faltaba.
- `Cero.listen()`: arranca y espera, sin excepción comprobada. Si el hilo se interrumpe, para el
  servidor dejando terminar las peticiones en curso, y vuelve.
- `Context.json()`: el cuerpo leído como JSON; mal formado o vacío es 400.
- `Context.variable(nombre)`, `Context.variables()` y `Controller.variable(nombre)`.

**La regla: solo `listen()` hace cosas nuevas.** `start()`, `Cero.run(...)` y `routes(...)` se
comportan exactamente como en la 0.8.0:

|  | `listen()` | `start()` y `Cero.run(...)` |
|---|---|---|
| dirección sin `.host`, `.options` ni `server.host` | `127.0.0.1` | `0.0.0.0`, como en la 0.8.0 |
| puerto sin `.port`, `.options` ni `server.port` | `PUERTO`, o 8080 | 8080, como en la 0.8.0; no lee `PUERTO` |

Quien pase de `.start().await()` a `.listen()` en un contenedor tiene que poner `.host("0.0.0.0")`
o `server.host`: si no, nadie de fuera llega. `PUERTO` tiene que ser solo cifras ASCII, de 1 a
65535, sin signo ni espacios, como en Go, PHP y C#; si no, `listen()` no arranca y el error nombra
`PUERTO`. Vacío también es un error (`HTTP-031`).

Lo que cambia de comportamiento, también para la forma larga:

- **`Context.body(Tipo.class)` y `@Body` separan la culpa.** Es 400, y antes era 500, un cuerpo que
  no es JSON, un valor que no encaja en el campo, una fecha mal escrita (`DateTimeParseException`)
  o lo que el constructor de un `record` rechaza con `IllegalArgumentException`. El 400 no nombra
  tipos de Java. Sigue siendo 500 lo que es del servidor: un tipo que `Json` no sabe ligar
  (`Optional`, `Duration`, `URI`, `LocalTime`, una interfaz o una clase abstracta) o un fallo de
  reflexión al construir.
- **Un `@OnError(IllegalArgumentException.class)` ya no ve el cuerpo mal formado.** Antes le
  llegaba la `IllegalArgumentException` de `Json`; ahora llega una `HttpException` con estado 400 y
  esa `IllegalArgumentException` como causa (`getCause()`). Quien la atrapaba para responder 400
  ya no lo necesita; quien hacía otra cosa tiene que atrapar `HttpException` y mirar la causa.
- **`Json.read(texto, Tipo.class)` y `Json.bind`** lanzan `IllegalStateException`, no
  `IllegalArgumentException`, para un tipo que no saben ligar. Ahora ligan `Set` y `Collection`
  además de `List`.
- **Un parámetro de ruta, de consulta o de cabecera** de un tipo que `Json` no sabe ligar es 500,
  no 400; un valor mal escrito sigue siendo 400.
- **Los números que no caben** ya no se pierden: un entero de más de 64 bits era un 400 y ahora es
  un `BigInteger`; un decimal fuera del `double`, como `1e400`, salía `null` y ahora es un
  `BigDecimal`. `Json.write` escribe un `BigDecimal` con `e` minúscula y sin `+` (`1e400`). `-0`
  sigue saliendo `0`.
- **`ejemplos/java` depende de la `0.9.0-SNAPSHOT`**: la forma corta no existe en la 0.8.0. La
  integración continua ya no lo compila contra la 0.8.0.

### Sale en la 1.0

Siguen en la 0.9.0, marcados `@Deprecated(since = "0.9.0")`, porque la 0.8.0 está publicada:

| Sale | En su lugar |
|---|---|
| `Cero.routes(Consumer<Router>)` | `Cero.get(…)`, `post(…)` y los demás, encadenados |
| `Cero.run(int, Class<?>...)` | `Cero.app().controllers(…).listen()`, o `.port(p).controllers(…).start()` sin esperar |
| `Context.pathVariable(String)` | `Context.variable(String)` |
| `Context.pathVariables()` | `Context.variables()` |
| `Controller.param(String)` | `Controller.variable(String)` |

`Router.Match.pathVariables()` también debería llamarse `variables()` en la 1.0. Es un componente
de un `record` público, así que no se puede marcar sin cambiar el `record`; queda anotado aquí.

Sin marca, pero con dos formas de hacer lo mismo y para decidir antes de la 1.0:

- `Cero.configuration()` lee lo que escribe `Cero.config(Config)`; con la 1.0 el lector puede
  llamarse `config()`.
- `Cero.loadConfig()` es `config(Config.load())`.
- `Result.noContent()` es lo que ya hace devolver `null`; se queda solo si hace falta ponerle
  cabeceras a un 204.
- `Controller` mezcla nombres en inglés (`query`, `form`, `header`) con nombres en castellano
  (`usuario()`, `autenticado()`, `fallo()`) para lo mismo que `Context` llama `principal()` y
  `authenticated()`.

### Java: lo que corrigió la revisión de seguridad de `cero-core` y `cero-data`

Cada punto cambia un comportamiento que alguien podía estar usando:

- **`OAuth` compara el emisor entero.** Antes bastaba con que empezara igual, así que
  `https://accounts.google.com.otro.dominio` pasaba. Microsoft exige
  `https://login.microsoftonline.com/{tid}/v2.0` con el `tid` del propio token, y
  `OAuth.microsoft(id, secreto, vuelta, "inquilino", ...)` o `.inquilinos(...)` limitan a esos
  inquilinos; su `sujeto()` es ahora `tid/sub`, porque `sub` solo es único dentro de un inquilino.
  Un `id_token` sin `exp`, o con `nbf` o `iat` por venir (30 s de holgura), se rechaza.
  `comoPrincipal()` usa el correo solo si `email_verified` es verdadero; si no, el sujeto.
  Con un emisor por inquilino, como Microsoft, además el inquilino tiene que estar en
  `.inquilinos(...)`: sin lista, cualquier inquilino entra, pero su correo no cuenta como verificado.
- **`Mail` no manda la clave en claro.** Con `startTls(true)`, que es lo que viene, un servidor que
  no anuncia STARTTLS es un `MailException` antes de `AUTH`; antes se seguía sin cifrar. Para un
  servidor local sin TLS, `startTls(false)`. El certificado se comprueba contra el nombre del
  servidor, con `ssl(true)` y tras STARTTLS.
- **`Mail` rechaza CR, LF, `<` y `>`** en el destinatario y en la dirección del remitente
  (`IllegalArgumentException`), y un CR o un LF suelto en el cuerpo pasa a CRLF antes de doblar el
  punto, para que nadie cuele una segunda orden SMTP.
- **`redirect()` rechaza también `/\host`, `\\host` y un tabulador en medio**, que el navegador lee
  como `//host`. La regla es una sola para HTTP/1.1, HTTP/2 y servlet, siempre con 400: HTTP/2 daba
  500 y el adaptador de servlet no miraba nada. HTTP/2 respeta además el 301 o el 303 puesto antes.
- **`RateLimit` ya no se apaga al llenarse.** Con 100 000 claves sale la que lleva más sin usarse;
  antes las nuevas pasaban sin límite. Por omisión cuenta cada /64 de IPv6 como un cliente, y las
  peticiones cuya clave es `null` comparten un cupo (antes, 500).
- **`remoteAddress()` lee `X-Forwarded-For` desde la derecha**, en todas sus líneas, y se queda con
  la primera dirección que no es de `trustProxy(...)`. Antes tomaba la primera, que la pone el
  cliente. Si hay varios proxies, hay que declararlos todos.
- **`Json` no llena campos `static`, `final`, `transient` ni sintéticos** de una clase, aunque el
  cuerpo los nombre. Los `record` siguen igual.
- **Un número que no cabe en el campo se rechaza.** `4294967297` llegaba a un `int` como 1, y `9.9`
  como 9; ahora es 400 en el cuerpo y en los parámetros. `9.0` sigue valiendo 9. Las filas de
  `Repository` y `Row` pasan por lo mismo: una columna con decimales leída en un `int` es una
  `IllegalArgumentException`, no un valor cortado.
- **`AccessLog` escapa los caracteres de control** (`\u000a`) en la ruta, la consulta, `Referer` y
  `User-Agent`, y cambia `"` por `'`: nadie escribe una línea falsa en el registro. Los valores de
  `code`, `state`, `_csrf` y `token` salen como `***`, también en el `Referer`.
- **`StaticFiles` compara rutas reales.** Una carpeta enlazada (`symlink`) hacia fuera de la raíz da
  404; enlazada hacia dentro, o la propia raíz enlazada, se sirve como antes.
- **`Cookie` rechaza `;` y caracteres de control** en `path`, `domain` y `sameSite`
  (`IllegalArgumentException`).
- **`Db.page` y `Repository.findPage` admiten hasta 1000 filas por página** (`Page.MAX_SIZE`); más es
  una `IllegalArgumentException`. El desplazamiento se calcula en 64 bits y ya no sale negativo.
- **`regenerateId()` descarta el token CSRF**, también en servlet: quien lo vio antes de entrar no lo
  puede usar después. Tras el inicio de sesión hay que pedirlo otra vez con `Csrf.token(context)`.

### TypeScript: avisos firmados e idempotencia (`PAG-001` a `PAG-033`)

`servidor().aviso(camino, secreto, accion, opciones?)` y `.idempotente(almacen?)`, en
`typescript/cero/pagos.ts`, con `node:crypto` y nada más. `Memoria` es el almacén por omisión
(100 000 claves, 256 MiB) y la interfaz `Almacen` permite otro, también asíncrono: `reservar`
devuelve una `ficha`, y `guardar` solo toca la reserva de esa ficha. La marca en curso no caduca
mientras la acción corre. Si la acción empezó, la clave se gastó: se guarda y se repite lo que
respondió, con cualquier estado, hasta 64 KiB. `Almacen` ya no tiene `liberar`. La identidad es
`Authorization`. `new Rechazo` con un estado fuera de 200 a 599 lanza `RangeError`, y una respuesta
imposible de enviar da el mismo 500 que una acción que falla. `python3 spec/banco/pagos.py` da 32 pasan y 2 no aplican contra `conforme.ts`, tres veces seguidas sobre el mismo proceso: los dos
necesitan CSRF y sesiones, que TypeScript no tiene.

### C# y TypeScript: sesiones, CSRF y medios

Como en Go: `Sesion()`, token CSRF, exenciones por segmento, almacén cambiable y `Usar`/`usar`. La cookie
de sesión cuenta desde ahora en la identidad de la idempotencia. Nada de lo que había cambia de firma.

### Go: sesiones, CSRF y medios

`p.Sesion()`, `p.TokenCsrf()`, `.Csrf(exentas...)`, `.SesionesEn(almacen)` y `.Usar(medio)`. La cookie de
sesión cuenta desde ahora en la identidad de `Idempotente()`. Nada de lo que había cambia de firma.

### Go: avisos firmados e idempotencia (`PAG-001` a `PAG-033`)

`Servidor()` suma `Aviso(camino, secreto, accion, opciones...)`, `Idempotente()` e
`IdempotenteEn(almacen)`, con `CabeceraFirma`, `Tolerancia`, la interfaz `Almacen` y
`AlmacenEnMemoria()`. Solo usa la biblioteca estándar. Varias líneas `Cookie` se unen ahora con `"; "`
en vez de `", "`. Nada de lo que había cambia de firma. `pagos.py` da 32 de 34 y 2 que no aplican:
necesitan CSRF y sesiones, que Go no tiene.

Tras una revisión independiente: la marca en curso no vence mientras la acción corre, y en un almacén
compartido se renueva; guardar exige la ficha de la reserva; la identidad es solo
`Authorization`; ser aviso es de la ruta resuelta y no del camino; y una respuesta con un estado o una
cabecera que no se puede mandar gasta la clave.

Si la acción empezó, la clave se gastó: también un 5xx se guarda y se repite. Se guardan hasta 64 KiB
por respuesta, con sus cabeceras, y eso aparta cada clave en curso, así que caben unos 4000 cobros a
la vez. `Liberar` sale de la interfaz `Almacen`.

### C#: `Aviso()` e `Idempotente()` (`PAG-001` a `PAG-033`)

`Servidor` suma `.Aviso(camino, secreto, accion)`, con la cabecera y la tolerancia opcionales, e
`.Idempotente()`, con un `IAlmacenIdempotente` opcional; el de memoria es
`AlmacenIdempotenteEnMemoria`. Solo con la biblioteca de clases: `HMACSHA256`, `SHA256` y
`CryptographicOperations.FixedTimeEquals`. Si la acción empezó, la clave se gastó: lo que respondió,
también un 5xx o el 500 de una respuesta que Cero no pudo formar, se guarda hasta 64 KiB y se repite;
por eso `IAlmacenIdempotente` no tiene `Liberar`. La reserva es atómica, aparta 64 KiB, no caduca
mientras la acción corre y devuelve una ficha: `Guardar` solo toca la reserva de esa ficha. La
identidad es `Authorization`, porque C# aún no tiene sesiones. Que una ruta sea de aviso lo dice la
ruta resuelta. Nada de lo que había cambia de firma. `pagos.py` da 32 vectores y 2 no aplican contra `Conforme`: esos dos usan `/pagos/protegido`, y C# aún no tiene
sesiones ni CSRF. Las pruebas citan de `PAG-001` a `PAG-033`.

### PHP: avisos firmados e idempotencia (`PAG-001` a `PAG-033`)

`servidor()->aviso($camino, $secreto, $accion)` y `->idempotente()`, en `php/cero/Pagos.php`, con
el contrato de [`spec/pagos.md`](../spec/pagos.md). El almacén de claves es `MemoriaDeClaves` por
omisión o `TablaDeClaves` sobre SQLite, como las sesiones. La acción sigue corriendo directamente en
el bucle: dos peticiones con la misma clave en un proceso se atienden una tras otra y la segunda
recibe la repetición. Una primera versión corría cada acción en una `Fiber` para dar 409 dentro del
proceso, y costaba entre un 12 y un 15 % de caudal en cada petición; se quitó. `conforme.php`
enciende CSRF con `/eco`, `/control` y `/pagos/cobro` exentas.

Revisión posterior: «en curso» ya no vence a los 60 s, que dejaba cobrar dos veces desde otro proceso
con una acción lenta, y vale mientras viva el proceso que la puso. La interfaz `Claves` cambia:
`tomar()` devuelve la reserva, `guardar()` la recibe y solo toca la propia, y `soltar()` desaparece:
si la acción empezó, la clave se gastó y su respuesta se repite con cualquier estado, también un 5xx
o el 500 de una respuesta que no se puede formar. Se guardan hasta 64 KiB por respuesta, cabeceras
incluidas; una mayor se entrega y la repetición recibe 409. Un `PATCH` en el camino de un `aviso()` pasa por `idempotente()` y por CSRF. Un
almacén caído es 503 antes de la acción y no tapa la respuesta después. `MemoriaDeClaves` admite
256 MiB y cada clave en vuelo cuenta 64 KiB, unas 4000 a la vez. `python3 spec/banco/pagos.py` da
34 de 34 contra `conforme.php`. La tabla de `TablaDeClaves` tiene una columna más: una
creada antes hay que borrarla.

### C++: `aviso()` e `idempotente()` (`PAG-001` a `PAG-033`)

`Servidor` suma `aviso(camino, secreto, accion)`, con un cuarto argumento `Firmado` opcional
(nombre de la cabecera, tolerancia y tope), e `idempotente()`, que recibe un `shared_ptr<Claves>`
y por omisión usa `ClavesEnMemoria`, como las sesiones. Van en `cero/pagos.hpp`; SHA-256,
HMAC-SHA256 y la comparación en tiempo constante, sin dependencias, en `cero/cripto.hpp`, con los
vectores de FIPS 180-4 y RFC 4231 en las pruebas. CSRF usa ahora esa misma comparación.
`python3 spec/banco/pagos.py` da 34 de 34 contra `conforme`, que activa CSRF con `/eco` y
`/pagos/cobro` exentas, y las pruebas citan de `PAG-001` a `PAG-033`.

Las acciones corren en hilos, así que reservar una clave es insertar si no existe bajo un candado.
`Claves::reservar` devuelve `Nueva{ficha}`, y `cerrar` recibe esa ficha: solo toca la reserva propia,
y una acción que termina tarde no pisa la de otra petición. `Claves` ya no tiene `soltar`: si la
acción empezó, la clave se gastó, y lo que respondió se guarda y se repite, también un 5xx. En
`ClavesEnMemoria` la marca «en curso» no vence mientras la acción corre; un almacén compartido
declara `arriendo()` y Cero llama a `renovar` cada medio arriendo mientras la acción sigue. Por
omisión, 100 000 claves y 256 MiB, y cada clave en curso aparta 64 KiB, así que caben más de
4000 cobros a la vez; los octetos cuentan cuerpo, tipo y cabeceras, y una respuesta de más de 64 KiB
no se guarda (409 al repetir). Lo vencido se purga como mucho cada 5 s. Si el almacén falla al reservar, 503 con
`Retry-After`; si falla al guardar, la respuesta se entrega igual y el fallo va al log. Un estado
fuera de 100 a 599 es una respuesta que no se pudo formar: un 500, que se repite igual. El 400 de
`variable_como` sale de dentro de la acción y gasta la clave, como el de `cuerpo_json`.

El tope del aviso vale por patrón de ruta antes de leer el cuerpo, con `Content-Length`, con trozos
y, en HTTP/2, con el `content-length` anunciado y los DATA.

Cambios que se ven fuera de pagos:

- **`Peticion` tiene un campo más, `repetidas`**, al final, y `anadir(nombre, valor)` para
  armarla; quien la arma con llaves no cambia nada. Con él, dos cabeceras de firma o dos `Idempotency-Key` son 400
  aunque se junten en una.
- **Varios campos `Cookie` en HTTP/1.1 se juntan con `"; "`**, como ya pasaba en HTTP/2.
- **`leer(lector, tope)`** acepta una función que decide el tope del cuerpo después de leer las
  cabeceras; `http2::servir` recibe la misma función.
- **`Json::escribir` lanza `invalid_argument` ante NaN o infinito**; antes escribía `nan`, que no es
  JSON. La respuesta es 500, y con `idempotente()` la clave queda usada (`PAG-031`).
- `razon()` nombra 401, 409 y 422.

### Java: avisos firmados e idempotencia (`PAG-001` a `PAG-033`)

`Cero` suma `aviso(camino, secreto, accion)`, `aviso(camino, Firma, accion)`, `idempotente()` e
`idempotente(Idempotencia)`, y las clases públicas `Firma` e `Idempotencia`. Nada de lo que había
cambia de firma. `python3 spec/banco/pagos.py` da 34 de 34 contra `cero.core.Conforme`, y las
pruebas de `cero-core` citan de `PAG-001` a `PAG-033`.

Tras una revisión independiente: el principal resuelto entra en la identidad, `@RequireAuth` y el enlace de
argumentos van antes de reservar, la huella separa camino y
consulta, y una respuesta escrita por la acción deja la clave usada con 409. `Json.write` rechaza más de 256 niveles, y `Request.body()` vuelve a
dar el cuerpo después de `bodyBytes()`.

Cambia un comportamiento de `cero-http`: una respuesta 413 dada sin leer todo el cuerpo lleva
`Connection: close` y cierra la conexión, en vez de quedarse a leer un cuerpo que se rechazó.

En la tercera ronda, la marca en curso dejó de vencer con `handlerTimeoutMillis`: en memoria vive
hasta que la acción termina, y en un almacén compartido Cero la renueva. `Idempotencia` lleva una
`ficha` por reserva, y solo su dueño la guarda o la libera.
Un almacén caído es 503 antes de la acción y no estorba la respuesta después. El de memoria
admite 256 MiB por omisión.

En la cuarta, la regla es una: si la acción empezó, la clave se gastó. Su respuesta se repite con
cualquier estado, 5xx y redirecciones incluidos, y con sus cabeceras menos `Set-Cookie`.
`Idempotencia` pierde `liberar`, y `Guardada` lleva `cabeceras` en vez de `tipo`. Se guardan hasta
64 KiB por respuesta y cada clave en curso aparta eso mismo: caben unos 4000 cobros a la vez.

Un aviso cuya respuesta no se puede mandar (un ciclo, una cabecera con caracteres de control) ya no
cuenta como visto: el reintento del proveedor vuelve a ejecutar la acción. Fuera de pagos cambian
dos cosas: un estado fuera de 100 a 599 es 500 en cualquier ruta, y HTTP/2 rechaza las cabeceras de
respuesta con caracteres de control, como ya hacía HTTP/1.1.

### `RUT-038`: `//admin` no esquiva un guardia sobre `/admin`

Requisito nuevo en [`spec/ruteo.md`](../spec/ruteo.md): un camino que no empieza por `/` o que tiene
un segmento vacío es 400 antes del middleware, en HTTP/1.1 y en HTTP/2. Rust y PHP atendían
`GET //admin` con 200 aunque un middleware cortara todo lo que empieza por `/admin`, y PHP también
`GET http://x//admin`. Ahora los dos responden 400, como C++. El banco suma cuatro vectores, y Java, Python, Go, C# y
TypeScript fallan dos: `GET //eco` y `GET http://x//eco` reciben 200, o 404 en C#.

### Rust: `aviso()` e `idempotente()` (`PAG-001` a `PAG-030`)

`Servidor` suma `aviso(camino, secreto, accion)`, `idempotente()` e `idempotente_en(almacen)`; el
crate, los módulos `pagos` (`Firma`, `Operaciones`, `Memoria`) y `cripto` (SHA-256 y HMAC-SHA256 con
la biblioteca estándar), y `peticion::leer_con_tope`, que decide el tope del cuerpo después de leer
las cabeceras. `peticion::leer` no cambia. Nada se rompe: una aplicación que no llama a `aviso` ni
a `idempotente` se comporta igual. `conforme` activa CSRF con `/eco` y `/pagos/cobro` exentas, y
`razon()` nombra 401, 409 y 422.

Dos cambios de comportamiento y uno incompatible, de la revisión de seguridad:

- **`Peticion` tiene un campo más, `repetidas`**, con los nombres de los campos que llegaron más de
  una vez. Quien arma una `Peticion` a mano tiene que darlo (`repetidas: Vec::new()`). Con él, dos
  cabeceras de firma son 400 aunque se junten en una.
- **Varios campos `Cookie` se juntan con `"; "`**, en HTTP/1.1 y en HTTP/2, no con `", "`. Con coma
  la cookie de sesión dejaba de encontrarse: se perdía la sesión, y con `idempotente()` dos usuarios
  compartían identidad.
- **Devolver un `Json` con un número que JSON no representa** (`NaN`, infinito) es 500, no `null`.
  `Json::escribir` sigue escribiendo `null`. `http2::conexion::servir_con_tope` se suma a `servir`,
  que no cambia.
- **`Operaciones` cambia** (`PAG-026`): `reservar` devuelve `Result<Reserva, String>` y
  `Reserva::Nueva(ficha)`; `guardar(llave, ficha, Option<Respuesta>)` sustituye a `terminar` y solo
  toca la reserva propia. Salen `Desenlace` y `Guardada`: se guarda la `Respuesta`, o `None` si pasa
  de 64 KiB, y no hay forma de liberar una clave. Se suman `arriendo()` y `renovar()`, con valores
  por omisión, para que un almacén compartido renueve la marca en curso mientras la acción corre.
  `Memoria::default()` pasa de 64 a 256 MiB, una clave en curso aparta 64 KiB y lo guardado cuenta
  también el tipo y las cabeceras.
- **Si la acción empezó, la clave se gastó** (`PAG-024`, `PAG-031`): también un 5xx se guarda y se
  repite. `pagos.py` da 34 de 34.
- **Un estado fuera de 100 a 599 o una cabecera de respuesta imposible** (un nombre que no es un
  token, un valor con un salto de línea) es 500 en cualquier ruta; antes salía tal cual al cliente.

### `HTTP-027`: el cuerpo ocupa lo que llega, no lo que se anuncia

Requisito nuevo en [`spec/conformidad.md`](../spec/conformidad.md), de una revisión: un
`Content-Length` o un tamaño de trozo dentro del tope no puede reservar memoria antes de que lleguen
los octetos, y un cuerpo en trozos de un octeto no puede ocupar más por cada trozo. `ataques.py`
suma cuatro vectores que miden la memoria residente del servidor y un quinto que pide con cuerpos
anunciados colgados. Rust reservaba el tamaño del trozo y ya no, y lo cuenta más abajo.

Java ya lo cumple. `bodyBytes()` reservaba el `Content-Length` anunciado, porque el `available()`
del cuerpo lo devolvía; ahora lee por tandas, y `available()` ya no promete lo que no ha llegado.
Cada línea de trozo se leía como una cadena, y HTTP/2 guardaba un arreglo por trama DATA; ahora la
línea se lee sobre el búfer y las DATA van a un solo búfer que crece. Con `ataques.py` en el Apple
M1 Pro: 64 conexiones con 10 MiB anunciados, +362 MiB antes y +1 MiB ahora; 2 MiB en trozos de un
octeto, entre +26 y +151 MiB antes según la corrida y +3 MiB ahora.

De paso, el tamaño de trozo es solo hexadecimal: `+5` y `-0`, que `Long.parseLong` aceptaba,
ahora son 400. Los trailers se cuentan como las cabeceras, 100 como mucho (`maxHeaderCount`, y
pasarse es 431), y un cuerpo que se acaba antes de la línea vacía final es 400 en vez de darse por
bueno. Una petición HTTP/1.0 con `Transfer-Encoding` cierra la conexión al responder, como en PHP.

PHP no reservaba memoria, pero cargaba lo anunciado a su presupuesto: 12 conexiones que anunciaban
10 MiB y mandaban un octeto hacían que una subida de 64 KiB de otro cliente recibiera 503 mientras
duraba `plazoCuerpo`. Ahora el presupuesto cuenta lo que llega, y el 503 sale cuando lo que llega no
cabe. De la misma revisión, en PHP: un nombre de cabecera terminado en salto de línea pasaba el
filtro de nombres, en la respuesta y en una petición h2, y `?n=5%0A` se vinculaba como el entero 5:
a las expresiones les faltaba `D`, y ahora la llevan todas las que anclan con `$`. Una petición
HTTP/1.0 con `Transfer-Encoding` deja la conexión cerrada tras responder (RFC 9112 §6.1), y
`Connection: keep-alive, close` también la cierra en HTTP/1.0.

### C# cumple de `HTTP-028` a `HTTP-032`

`Connection: keep-alive, close` cierra también en HTTP/1.0. Una respuesta tiene que avanzar 1 MiB, o
lo que le falte, por cada plazo de `.Espera()`; antes el plazo empezaba de nuevo cada 64 KiB y un
lector lento la sostenía. `PUERTO` vacío ya no equivale a no ponerlo: es un error al arrancar, como
cualquier valor que no sean dígitos de 1 a 65535. Con `SIGTERM`, `Escuchar()` termina lo empezado
dentro de `.Apagado(plazo)`, 10 s por defecto, y el proceso sale con 0; antes moría con la
señal. Una conexión que no manda nada se cierra al pasar `.Inactividad()`, sin el 408 de antes.

### Go: lector lento, `PUERTO` estricto y parada con `SIGTERM`

Go cumple de `HTTP-028` a `HTTP-032`, y cada uno tiene su prueba. `HTTP-028` y `HTTP-029` ya los
cumplía. Lo que cambia para quien lo usa:

- **Una respuesta avanza 1 MiB, o lo que le falte, por plazo de escritura** (`HTTP-030`). El plazo
  se renovaba cada 16 KiB, y un lector lento sostenía la conexión. Con los 60 s por defecto, quien
  lee a menos de unos 17 KiB/s una respuesta de más de 1 MiB pierde la conexión.
- **`PUERTO` son solo dígitos, de 1 a 65535** (`HTTP-031`). `+8080` y un `PUERTO` vacío, que antes
  arrancaban, ahora son un error al arrancar.
- **`SIGTERM` ya no corta las peticiones a medias** (`HTTP-032`): `Escuchar()` deja de aceptar, las
  termina en 10 s como mucho y el proceso sale con 0. `.Apagado(margen)` cambia ese margen.
  `Servir(oyente)` hace lo mismo al cerrarse el oyente, en vez de volver en el acto.

### Java cumple de `HTTP-029` a `HTTP-032`

Una respuesta HTTP/1.1 tiene que avanzar 1 MiB, o lo que le falte, por cada `writeTimeoutMillis`;
antes un lector lento recibía los 32 MiB a su ritmo. Solo cuenta el tiempo que la escritura pasa
bloqueada, así que una respuesta que se genera despacio, como SSE, no se corta. `PUERTO` vacío es
un error al arrancar, y `ServerOptions.portFrom(texto)` es la regla que usan `listen()` y el
servidor de conformidad. Con `SIGTERM`, `listen()` y `Server.awaitSigterm()` dejan de aceptar,
cierran las conexiones ociosas, terminan lo empezado dentro de `shutdownGraceMillis`, 10 s por
defecto, y el proceso sale con 0; antes salía con 143. `start()` sigue como en la 0.8.0: no toca
la señal.

### La orden y los dos instaladores hablan inglés

Cero se escribió entero en castellano —el código, los mensajes, la documentación— y eso se
queda. Lo que no se sostiene es que la primera línea que alguien ve al instalarlo solo exista en
castellano: quien llega desde fuera no puede ni leer en qué paso falló.

El guion `cero`, `instalar.sh`, `instalar.ps1` y los mensajes de `cero new` eligen idioma con la
misma regla, para que las cuatro piezas digan lo mismo en la misma terminal:

    CERO_LANG  manda sobre todo lo demás      CERO_LANG=en ./cero test
    si no está, LC_ALL, LC_MESSAGES o LANG
    y en la orden `cero new`, la configuración regional de la JVM

Sin coincidencia se sirve inglés; sin traducción para una clave concreta se cae al castellano. Un
hueco tiene que verse raro, no quedarse en blanco.

Dos cosas que la traducción sacó a la luz y que ya estaban mal:

- Las columnas se alineaban con `%-24s`, que cuenta **bytes**. Una etiqueta con tilde ocupa un
  byte más que caracteres tiene, así que `versión` y `entorno` no quedaban en la misma columna.
  Ahora se rellena contando caracteres.
- Las tablas de texto devolvían su cadena con `printf '%s'`… sin `'%s'`: `printf 'Cero %s
  instalado'` sin argumentos **se come el hueco**, y el resumen final decía «Cero  instalado» sin
  número de versión.

### Java asigna la mitad por petición

En el banco de Docker, con `-Xmx256m` para todos, Cero ocupó 307.9 MB de RSS y el siguiente,
176.5 MB. No era una fuga: el montón vivo tras cada pausa era de unos 5 MB, pero cada petición
asignaba unos 1.4 KB y G1 agrandaba el montón hasta el tope. Ahora las cabeceras se leen desde los
bytes del búfer (antes cada línea se copiaba a un `String` y el valor se volvía a copiar con
`substring`), `Headers` guarda nombres y valores en un solo arreglo más corto, comprobar `Host` y
`Content-Length` ya no crea listas, una ruta sin variables se compara sin partir el camino y
`Context` crea su mapa de atributos solo si alguien lo usa.

    benchmarks/memoria-local.sh 25 64      macOS arm64 (M1 Pro, 10 núcleos), portátil, sin contenedor
                                           JDK 25.0.5, -Xmx256m -XX:MaxRAM=1g -XX:ActiveProcessorCount=2

                 asignado por petición    pausas en ~20 s    RSS mediana       rps
    antes /json        1441-1452 B           95-204           88-95 MB      33.3-33.5 mil
    ahora /json          766-767 B           62-64            90-93 MB      33.4-33.5 mil
    antes /plaintext   1414-1443 B           80-112           94-100 MB     33.2-33.5 mil
    ahora /plaintext     728-753 B           40-53            99-103 MB     33.0-33.6 mil

Dos corridas de cada una. En este portátil el RSS no cambia: el cliente no pasa de 33 mil rps y G1
deja el montón en 18-32 MB antes y después, así que lo que queda es memoria fuera del montón. Lo
que baja es lo que hacía crecer el montón en Docker, a 94 mil rps con dos núcleos: la asignación
por petición y el número de pausas. Si eso basta para bajar de los 307.9 MB se sabrá al repetir el
banco de Docker; las tablas del README siguen siendo las de esa corrida. `-XX:MaxRAM=1g` hace que
la JVM calcule el montón inicial como dentro del contenedor de 1 GB (16 MB); sin él, en una
máquina de 32 GB, el montón empieza en 256 MB y el RSS mide eso y nada más.

### Una conexión ociosa ya no guarda 32 KB

Cada conexión HTTP/1.1 tenía, toda su vida, un búfer de lectura de 16 KB y otro de escritura de
16 KB, también mientras esperaba la siguiente petición. Ahora los dos se piden a una reserva por
servidor y vuelven a ella cuando quedan vacíos. El de lectura se suelta antes de llamar al
manejador y mientras se espera la siguiente petición o el siguiente marco de WebSocket: esa espera
lee un solo octeto sin búfer y después pide uno y toma lo que ya haya llegado. Dentro de una
petición, por ejemplo al leer un cuerpo, cada lectura sigue siendo una sola llamada sobre el mismo
búfer. El de escritura se suelta en cada `flush()`, también en WebSocket, SSE y HTTP/2. La reserva
guarda como mucho 64 de cada tamaño; si no hay ninguno libre se crea uno nuevo. Lo que ya llegó y
no se ha leído, como peticiones encadenadas, nunca se suelta. Leer y soltar pasan por el monitor
del lector, así que si el manejador le pasa el cuerpo a otro hilo y vuelve, ese hilo y la conexión
pueden estropear los datos de esa misma conexión, pero no escribir ni leer en un búfer que ya tiene
otra.

    macOS arm64 (M1 Pro, 10 núcleos), portátil, sin contenedor, JDK 25.0.5
    antes = e850977, ahora = esta versión; la carga y la subida, en corridas alternadas

    benchmarks/memoria-ociosas.sh 5000     -Xmx512m -XX:MaxRAM=1g -XX:ActiveProcessorCount=2

                 montón tras GC, 5000 ociosas    por conexión    RSS con 5000 ociosas
    antes               185.3-185.6 MB             38.4 KB         282.7-285.7 MB
    ahora                26.0-26.1 MB             4.9-5.0 KB       101.2-102.9 MB

    benchmarks/memoria-local.sh 25 64      -Xmx256m -XX:MaxRAM=1g -XX:ActiveProcessorCount=2

                 asignado por petición         rps
    antes /json          748 B            31.8-31.9 mil
    ahora /json          763 B            31.8-31.9 mil
    antes /plaintext   758-766 B          31.8-32.3 mil
    ahora /plaintext   756-760 B          31.4-31.6 mil

    java -cp java/cero-http/target/classes benchmarks/load/Subida.java 2048
    (2 GB por un socket plano, el manejador lee de 8 KB en 8 KB; cinco rondas tras una de calentamiento)

    antes          5361-6320 MB/s
    ahora          5347-6131 MB/s

Dos corridas de cada cosa. Sin conexiones el montón queda en 2.4 MB antes y después. La
asignación sube 0-15 B por petición. Las rps de `/json` quedan igual y las de `/plaintext` bajan
un 1-3 %, cerca del ruido entre corridas: esperar sin búfer cuesta, entre peticiones, una lectura
de un octeto y una consulta de `available()` además de la lectura de siempre. Un primer intento
hacía eso en cada lectura, y subir un cuerpo grande iba entonces un 27 % más lento de media
(3690-4571 MB/s con `Subida`, frente a 5550-6023 MB/s de e850977 en la misma sesión); por eso
ahora solo se hace entre peticiones.

### PHP, la quinta implementación

`php/`, con PHP 8.5 en la línea de órdenes y lo que trae dentro: HTTP/1.1 y HTTP/2, en claro y sobre
TLS, ruteo y despacho, sesiones, seguridad, observabilidad, estáticos, subidas y gzip, WebSocket y
eventos del servidor, y datos sobre PDO. 23 de 23 vectores del banco, 17 de 17 ataques, h2spec 145
de 146 y 185 requisitos citados, todos los aplicables, en 462 pruebas. Se usa como los otros:
`cero new mi-api --lenguaje php`, un solo `cero.phar` con `php -d phar.readonly=0
php/empaquetar.php`, `Prueba` para probar una aplicación sin socket, y su trabajo en la integración
continua y en `./cero verificar`. La aplicación se arma con funciones del espacio `Cero`, sin
`::`: `servidor()->get(...)`, `json(...)`, `prueba($servidor)`. `ruta($verbo, …)` deja de ser pública: las rutas se registran con `get`, `post`, `put`,
`delete` y `patch`.

### PHP cumple de `HTTP-029` a `HTTP-032`

- **El lector lento se corta:** una respuesta avanza 1 MiB, o lo que le falte, en cada plazo `espera`,
  y no 16 KiB. En HTTP/2 se pide a cada flujo.
- **`PUERTO` son solo dígitos de 1 a 65535:** `0` y el valor vacío ya no arrancan.
- **`SIGTERM` para con margen:** `escuchar()` termina lo empezado y vuelve, así que su tipo pasa de
  `never` a `void`. El margen es `plazos(apagado:)`, 10 s. Necesita `pcntl`; sin ella, `SIGTERM` corta en el
  acto y el servidor lo avisa al arrancar.

Pasa los 21 ataques y cita 189 requisitos, en 469 pruebas.

### Python habla HTTP/2

`python/` atiende HTTP/2 en el mismo puerto que HTTP/1.1, por conocimiento previo y por
`Upgrade: h2c`, sin que la aplicación escriba ni configure nada: HPACK con sus topes de lista y de
campos, control de flujo en las dos direcciones, tope de flujos y las defensas de HTTP/2 Bomb. h2spec
145 de 146 (falla el `3.5.2`, como en las otras cuatro), 21 de 21 en `ataques.py` y 23 de 23 en el
banco; 188 requisitos citados en 463 pruebas, con 60 de los `H2-`. Una conexión h2 ociosa ocupa 59 KiB
y una de HTTP/1.1, 54 KiB (`python3 medir/ociosas.py 26113 200` en un Apple M1 Pro con Python
3.15.2). `Servidor` gana un ajuste opcional, `en_vuelo`, el presupuesto de `H2-054`, con 32 MiB por
defecto. El servidor del banco responde `cero, conforme` en `/`, como los otros cuatro, en vez de
`ok`. Sin TLS ni ALPN.

### Cambio incompatible en Python: todo sale de `cero`, una sola forma de cada cosa

Python nunca se publicó en PyPI; se instalaba solo desde el repositorio. La API se arma como en PHP
y C++:

```python
from cero import json, servidor

servidor().get("/", lambda p: {"hola": "mundo"}).escuchar()
```

- `servidor(**ajustes)` crea el servidor, y `get`, `post`, `put`, `delete`, `patch` y
  `ruta(verbo, patrón, acción)` registran en él y lo devuelven. `Servidor` ya no recibe un `Router`
  y `Router` deja de ser público: `Router().get(...)` y `router.agregar(...)` salen.
- `en_json` pasa a llamarse `json`.
- `escuchar()` sin puerto lee `PUERTO` (de 1 a 65535, en cifras ASCII; si no, también vacío,
  `ValueError` que lo nombra) o usa 8080, en `127.0.0.1`.
- `peticion.variable(nombre)` lee una variable del patrón, o `None`.
- `python3 -m cero.empaquetar carpeta app.pyz app` acepta un módulo como entrada, además de
  `modulo:funcion`.
- `limite_json`, 1 MiB, limita lo que lee `peticion.json()`, y
  `Memoria(maximo=100_000)`, las sesiones en memoria.
- Con `SIGTERM`, `escuchar()` termina lo empezado dentro de `margen_apagado`, 10 s, y vuelve. Una
  respuesta avanza 1 MiB, o lo que le falte, en cada `espera`.
- Un `Host` vacío o mal formado es 400, la autoridad de un destino absoluto sustituye a `Host`, y
  una respuesta que no se puede enviar es un 500 en vez de una conexión cortada.
- Un camino que no empieza por `/` o que tiene `//` es 400 al leer el destino, en HTTP/1.1 y
  HTTP/2, antes de cualquier capa (`RUT-038`): `//admin` ya no casa `/admin` sin pasar por la capa.
- `import cero` carga toda la API: el ejemplo pasa de 23,5 a 23,8 MiB en reposo.

### PHP: el registro tiene formato propio

`$servidor->registro(fn(string $linea) => ...)` sigue aceptando una función, pero la línea que
recibe cambió. Antes era `cero: GET /x falló: RuntimeException: mensaje\n`; ahora es la de
`Registro`, con fecha, nivel y origen, el archivo y la línea donde saltó, los caracteres de control
escapados y **sin el `\n` final**: `2026-11-20T21:02:04.123+00:00 ERROR cero GET /x falló |
RuntimeException: mensaje en app.php:12`. Quien la partía o la volvía a escribir tal cual tiene que
añadir el salto de línea. `->registro()` acepta también un `Registro`.

### Rust suelta lo que guardaba de un flujo cortado

En HTTP/2, `Sesion::recibir` avisa con un `Cortado` cuando corta un flujo, por ejemplo porque su
cuerpo no mide lo que dijo `content-length` (`H2-043`), pero la conexión no lo leía: la petición a
medias y la ventana de crédito del flujo se quedaban hasta que se cerraba la conexión. Un cliente
podía abrir y cortar flujos sin parar en una sola conexión y hacer crecer la memoria sin tope. Lo
mismo pasaba con un flujo que se desbordaba de crédito (`H2-041`): recibía `RST_STREAM` y se
quedaba guardado. Y la ventana de cada flujo contestado no se soltaba nunca, aunque eso es una
entrada de un mapa por flujo y con 100 000 peticiones en una conexión no se distingue en la RSS.
Ahora los tres casos olvidan el flujo como lo hace C++. Un flujo que ya tiene su respuesta en marcha
conserva su hueco en el tope de 128 flujos hasta que la respuesta acaba, aunque se desborde: si lo
soltara, `HEADERS` con fin de flujo seguido de un `WINDOW_UPDATE` desbordado, en bucle, lanzaba
respuestas sin tope. Y cada `RST_STREAM` que el servidor manda por un desborde cuenta para el tope
de 200 anulados, como los que manda el cliente. Los hilos de los flujos se cuentan con un
contador y una condvar en lugar de guardar cada `JoinHandle`; la lista ya se podaba al lanzar cada
hilo, así que eso no cambia la memoria, solo quita el recorrido. La conexión sigue sin cerrarse
hasta que acaban.

En HTTP/1.1, la línea de una cabecera que repetía nombre no contaba para el tope de 100: se
añadía al valor de la anterior y el tope solo veía nombres distintos. Ahora cuenta cada línea,
como en C++, y la que pasa de 100 recibe 431. Los campos de cola que siguen al último trozo de
`chunked` no tenían tope de cantidad: se leían sin fin, de 8 KB en 8 KB. Ahora tienen el mismo, 100
líneas, y la que pasa recibe 431.

    macOS arm64 (M1 Pro, 10 núcleos), portátil, sin contenedor, rustc release
    antes = 8bf316c, ahora = esta versión; dos corridas de cada una, conforme en 127.0.0.1

    python3 rust/mediciones/flujos-cortados.py <puerto> rust/target/release/conforme 20000
    (20 000 flujos en una conexión, cada uno con 4 KB de cabeceras y cortado por H2-043)

                 RSS al empezar     RSS tras los 20 000 flujos
    antes           2.1-2.2 MB          95.0-95.7 MB
    ahora           2.1 MB               2.3 MB

    python3 rust/mediciones/cabeceras-repetidas.py <puerto> rust/target/release/conforme 20000
    (una petición con 20 000 líneas `X-Repe` de 100 octetos)

                 respuesta     tiempo        RSS
    antes          200        1.0-1.1 s    134-136 MB
    ahora          431        0.00 s       2.2 MB

El cuerpo de HTTP/1.1 se reservaba entero con lo que anunciaba `Content-Length`, y cada trozo de
`chunked` con lo que anunciaba su tamaño, antes de que llegara un solo octeto. Ahora crece con lo
que llega (`HTTP-027`); el tope de 10 MiB y el 413 siguen igual (`HTTP-026`). En macOS la reserva era sobre
todo memoria virtual: las páginas a cero no cuentan en la RSS hasta que se escriben, así que la
RSS casi no cambia y lo que baja es la virtual.

    python3 rust/mediciones/cuerpos-anunciados.py <puerto> rust/target/release/conforme 100 longitud
    (100 conexiones que anuncian 10 MiB y mandan 1 octeto; con `trozos` en vez de `longitud`, un
    trozo de 10 MiB; las dos formas dan lo mismo, dos corridas)

                 RSS tras las 100     virtual, cuánto sube
    antes            7 MB                 1232-1233 MB
    ahora            4 MB                  218-219 MB

En `spec/banco/ataques.py`, que arranca el binario él mismo y mide la RSS, Rust pasa de 14 a 15 de
15: el vector de los 64 trozos de 10 MiB sin datos era el que fallaba.

    cd rust && cargo build --release --bin conforme && python3 ../spec/banco/ataques.py ./target/release/conforme

Dos cambios de comportamiento en Rust, de la misma revisión:

- **Un `panic!` en una acción o en un middleware es un 500.** Antes no se atrapaba: en HTTP/1.1
  moría el hilo de la conexión y el cliente veía un cierre sin respuesta, y en HTTP/2 el flujo se
  quedaba sin contestar. Ahora sale como cualquier `Fallo::interno`, con la ruta en el cuerpo, sin
  el mensaje (`RUT-024`, `RUT-025`) y pasando por `al_fallar`; la conexión sigue. Si el propio
  `al_fallar` entra en pánico, sale un 500 con `error interno`. Una sesión que estaba cogida
  cuando saltó el pánico queda envenenada y se descarta del almacén en la siguiente petición: el
  cliente recibe una sesión nueva.
- **Las peticiones que no casan con ninguna ruta van a una sola serie de `Metricas`,
  `(sin ruta)`**, como en Java. Antes cada 404 abría una serie con su camino, y quien mandara
  caminos al azar hacía crecer las series sin tope (`OBS-014`). Un 405 contaba en la serie del
  patrón cuyo camino casaba, y ahora va también a `(sin ruta)`. Las sondas `/cero/vivo` y
  `/cero/listo` siguen con su camino, así que `metricas().ignorar("/cero/vivo")` las sigue
  quitando (`OBS-017`). Y cada serie guardaba todas sus
  latencias; ahora guarda las últimas 1024, de donde salen los percentiles (`OBS-015`). Quien
  leía `m.peticiones("/lo/que/sea")` de un 404 tiene que leer `m.peticiones(SIN_RUTA)`.
- **`Content-Length: +3` y un trozo `+3` se rechazan con 400**, y en HTTP/2 un `content-length`
  con signo es malformado. El analizador de enteros admitía el signo delante, y un intermediario
  que no lo admite lee otro largo: es una vía de contrabando de peticiones (`HTTP-019`,
  `HTTP-021`).

Lo que sigue sin tope en Rust, igual que en C++: no hay plazo para la petición entera. Cada
lectura tiene `inactividad`, 120 s por omisión, así que un cliente que manda un octeto cada 119 s
retiene su conexión y su hilo sin fin, y tampoco hay tope de conexiones por cliente. Arreglarlo
pide un requisito nuevo y un campo nuevo en `Plazos`, que es público.

### PHP: la ley de la simplicidad

PHP no se había publicado, así que estos cambios no rompen a nadie; se anotan para quien siguiera la
rama:

- **`escuchar()` sin argumentos** toma el puerto de `PUERTO`, o 8080, y atiende en `127.0.0.1`. Un
  `PUERTO` que no es un número de 0 a 65535 es `InvalidArgumentException`. `escuchar(9000)` sigue
  fijando el puerto.
- **El ejemplo pide la variable de ruta por su nombre,** `fn(string $nombre)`. El eco sigue con
  `json($p->json())`, para que también `"hola"` y `null` vuelvan como JSON.
- **`manejar(fn(NoEncontrado $e) => ...)`** toma la excepción del tipo del primer parámetro, en vez de
  escribirla dos veces con `manejar(NoEncontrado::class, ...)`. Un manejador sin ese tipo no se deja
  registrar.
- **Los límites solo se cambian con `plazos()` y `topes()`.** `$servidor->limiteCuerpo` y los demás
  se siguen leyendo, pero ya no se asignan desde fuera; `respuestasEnVuelo`, que solo se asignaba,
  pasa a `topes(respuestas: ...)`. `$servidor->guardia` y `$servidor->gzip` dejan de ser públicos: la
  seguridad se configura con `cabeceras()`, `cors()`, `csrf()` y `limitador()`, y gzip con
  `comprimir()`.
- **`Recibida::ok()` se va:** era `es(200)` con otro nombre.

### C++: una sola forma, y lo repetido lo hace Cero

La API de C++ no se había publicado, pero quien la use desde el código tiene que cambiar esto:

- **`escuchar()` sin argumentos** toma el puerto de `PUERTO`, o 8080; `escuchar(9000)` sigue
  valiendo. **Por defecto atiende en `127.0.0.1`**, no en `0.0.0.0`: para abrir la máquina a la
  red, `.direccion("0.0.0.0")`.
- **Fuera la forma larga**: `Servidor(Router)` y `.accion(nombre, …)` ya no son públicos. Las rutas
  se registran solo con `get`, `post`, `put`, `delete_` y `patch`. `Router` sigue, como pieza de
  ruteo.
- **`.limite(cupo, ventana)` pasa a ser `.limitador(cupo, ventana)`**, como en Rust y PHP.
- **`Objeto` y `Lista` viven en `cero`**, no dentro de `Json`, y sale `Json::objeto(...)`: se
  escribe `Objeto{{"hola", "mundo"}}`. `Json::como_objeto()` pasa a ser `Json::objeto()`.
- **Una acción que devuelve algo que es `Json`** —un `Objeto`, una `Lista`, un número— responde
  JSON; antes solo valía un `Json`. `por_defecto` acepta lo mismo que `get`.
- **`Respuesta::json` recibe un `Json` y un estado**, `Respuesta::json(valor, 409)`, en vez del
  texto ya formado: antes había que llamar a `escribir()` y poner el estado aparte.
- **`c.variable("x")` devuelve la variable como `string`**, no un `optional`; pedir una que el
  patrón no tiene da 500. El miembro público `variables` y `consulta_o` salen:
  `c.consulta("q").value_or("")` hace lo mismo.

### Rust: la ley de la simplicidad

Los crates de Rust no están en crates.io; quien los traiga por `git` desde el código tiene que
cambiar esto:

- **`servidor()`** crea el servidor. Salen `Servidor::vacio()`, `Servidor::nuevo(router)` y
  `.accion(nombre, …)`: las rutas se registran solo con `get`, `post`, `put`, `delete` y `patch`.
  `Router::nuevo`, `Router::ruta` y `Resolucion` dejan de ser públicos.
- **`escuchar()` sin argumentos** toma el puerto de `PUERTO`, o 8080, y devuelve `Err` si `PUERTO`
  no es un número de 1 a 65535. Para fijarlo, `.puerto(9000)` antes de `escuchar()`. **Por defecto
  atiende en `127.0.0.1`**, no en `0.0.0.0`: para abrir la máquina a la red,
  `.direccion("0.0.0.0")`.
- **La acción devuelve lo que convenga:** un `Json` es JSON; `&str` y `String` son texto; `()` es
  204; una `Respuesta` sale tal cual, y `Result<T, Fallo>` vale para cualquiera de ellos. Antes solo
  valían `Respuesta` y `Result<Respuesta, Fallo>`. El eco es `|c| c.cuerpo_json()`, y devuelve
  también `"hola"`, `null` o `3` tal cual. `por_defecto` recibe el `Contexto` y acepta lo mismo que
  `get`, en vez de un `Fn(&Peticion) -> Respuesta`.
- **`json!`** escribe un `Json` como en el propio JSON: `json!({"hola": "mundo", "n": [1, 2]})`.
  Salen `Json::objeto(vec![...])` y `Json::lista(...)`, que era `Json::Lista` con otro nombre.
  `Json` gana `From` para `i32`, `u64`, `usize` y `Vec<T>`.
- **`Respuesta::estado(estado, texto)` pasa a ser un método**, `.estado(409)`, que vale para
  cualquier respuesta: `Respuesta::texto("no está").estado(404)`, `Respuesta::html(..).estado(201)`.
  Antes, para un JSON con otro estado, había que escribir `Respuesta { estado: 422,
  ..Respuesta::json(v) }`. `texto` y `html` aceptan `&str` o `String`, sin `&format!(..)`.
  `Respuesta::json_crudo` deja de ser pública.
- **`c.variable("x")` devuelve `&str`**, no un `Option`: el patrón garantiza que la variable está,
  y pedir una que no tiene es un 500. El campo público `variables` y `consulta_o` salen:
  `c.consulta("q").unwrap_or_default()` hace lo mismo.
- **`.limite(cupo, ventana)` pasa a ser `.limitador(cupo, ventana)`**, como en PHP: al lado de
  `.limites(Limites)` los dos nombres se confundían.
- **`Fallo::interno(m)` sale**: era `Fallo::nuevo(500, m)`. `Fallo::contable()` deja de ser
  pública.
- **`cero-data`:** `Fila::de` acepta un array, `Fila::de([("id", 1.into())])`, sin `vec!`, y `Valor`
  gana `From<i32>`. Su `Fallo` se convierte en el de `cero-http` como un 500, así que un `?` dentro
  de una acción basta.

`h2spec` sigue en 145 de 146, `correr.py` en 23 de 23 y `ataques.py` en 15 de 15.

### Rust: cierre, puerto y parada (`HTTP-028` a `HTTP-032`)

- `Connection: keep-alive, close` cierra: `close` vale en cualquier posición y en líneas repetidas.
- Una respuesta de HTTP/1.1 tiene que avanzar 1 MiB, o lo que le falte, por plazo de escritura.
  Antes bastaban 16 KiB, y un lector lento la sostenía.
- **`PUERTO` vacío, con signo o que no es UTF-8 ya no arranca.** Antes el vacío y el que no es UTF-8
  eran 8080, y `+8080` valía.
- **`SIGTERM` para con margen:** termina lo empezado y `escuchar()` devuelve `Ok(())`. `Plazos` gana
  el campo `apagado`, 10 s por defecto; quien lo construya con todos los campos tiene que añadirlo
  o acabar en `..Plazos::default()`.

### Lo que llega junto a un `Upgrade: h2c` ya no se pierde

Un cliente que mandaba la petición del cambio y, en la misma escritura, el preámbulo de HTTP/2
se quedaba sin respuesta hasta el plazo de inactividad: el lector de HTTP/1.1 ya había guardado
esos octetos y HTTP/2 leía del socket. Y si la petición tenía cuerpo, el manejador del flujo 1 y
HTTP/2 leían a la vez del mismo socket. Ahora el cuerpo se lee entero antes del 101, con el plazo
del manejador, y HTTP/2 empieza por lo que el lector tenía y sigue con el socket (`H2-056`).

Y hay casos en los que ya no se cambia, y la petición se atiende por HTTP/1.1 como si no llevara
`Upgrade`: una petición HTTP/1.0, un `Upgrade` que, juntas sus líneas, no es solo `h2c`, o un
`Connection` que no nombra `Upgrade` y `HTTP2-Settings` (`H2-057`); un `HTTP2-Settings` que falta,
vacío, repetido, que no es base64url, que lleva relleno o cuya carga no mide un múltiplo de seis
octetos (`H2-058`); una conexión con TLS, donde h2 se acuerda por ALPN
(`H2-059`), y un cuerpo de más de 65 535 octetos, la ventana inicial de un flujo, que llega entero
al manejador (`H2-060`). Antes se guardaban hasta 10 MiB por conexión mientras se esperaba un
preámbulo que el cliente podía no mandar nunca. Java aceptaba casi todos; C++ ya rechazaba la
mayoría, salvo un `HTTP2-Settings` con un último grupo de un solo carácter o con relleno, y PHP
aceptaba `h2c, websocket`, el relleno y cualquier cuerpo.

Un `HTTP2-Settings` bien formado con un valor imposible, como `ENABLE_PUSH` a 2, recibe tras el
101 los SETTINGS del servidor y, cuando llega el preámbulo, GOAWAY PROTOCOL_ERROR (`H2-061`). Java cerraba la conexión sin
decir nada y la excepción salía por la salida de errores, una vez por petición; PHP no cambiaba y
atendía la petición por HTTP/1.1. `H2-056` a `H2-061` no aplican a Rust, que no tiene el cambio
por `Upgrade: h2c`.

`Connection` es una lista de fichas, y C++ y Rust la comparaban entera con `close`: con
`keep-alive, close`, o con dos líneas, la conexión seguía abierta después de la respuesta y el
cliente que esperaba el cierre se quedaba hasta el plazo de inactividad. `HTTP-028` lo pide, con su
vector en `ataques.py`; C++ y Rust ya lo cumplen. Con `HTTP-029` a `HTTP-032`, el contrato pasa de 183
requisitos a 194.

### C++: cierre, puerto y parada (`HTTP-029` a `HTTP-032`)

- Una prueba fija que HTTP/1.0 con `Transfer-Encoding` cierra la conexión aunque pida `keep-alive`.
- Una respuesta de HTTP/1.1 tiene que avanzar 1 MiB, o lo que le falte, por plazo de escritura.
  Antes bastaban 16 KiB, y un lector de unos 500 KiB/s la sostenía.
- **`PUERTO` que no vale ya no arranca:** `escuchar()` lo dice en stderr y devuelve 1. Antes se
  convertía en 8080 sin avisar. El servidor de conformidad sin argumentos llama a `escuchar()`.
- **`SIGTERM` para con margen:** termina lo empezado, en HTTP/1.1 y en h2, y `escuchar()` devuelve 0.
  `Plazos` gana el campo `apagado`, 10 s por defecto.

### `RUT-038`: un camino con barras dobles es 400 antes de las rutas

- Go: `Responder` da 400 a `//admin`, que antes casaba con `/admin` y no lo veía la acción que miraba el camino.
- C#: `Responder` da 400 a `//admin`, que antes llegaba a las rutas con un camino que la acción no reconocía como `/admin`.
- TypeScript: `new Peticion` rechaza con 400 un camino con `//`, que antes casaba con la ruta sin la barra de más.

### Python: pagos, `aviso()` e `idempotente()`

`python/` es la primera implementación de [`spec/pagos.md`](../spec/pagos.md). `Servidor` gana dos
métodos y nada más: `aviso(camino, secreto, accion)` registra un `POST` que solo ejecuta la acción
si la cabecera `Firma` verifica, con `cabecera=`, `tolerancia=` y `tope=` opcionales para otro
proveedor; `idempotente()` hace que un `POST` o `PATCH` con `Idempotency-Key` repetido reciba la
primera respuesta, con un almacén en memoria (`Claves`) que se cambia por uno compartido como el de
sesiones. Solo la biblioteca estándar (`hmac`, `hashlib`). El servidor del banco suma
`/pagos/aviso`, `/pagos/cobro` y `/pagos/cuenta`, y ahora tiene CSRF activo, con `/eco`,
`/control` y `/pagos/cobro` eximidas, y `/pagos/protegido`, que abre sesión antes de CSRF. Si la acción
empezó, la clave se gastó: también un 5xx se guarda y se repite, hasta 64 KiB por respuesta. Un almacén
propio tiene `reservar(clave, huella, ficha)` y `guardar(clave, ficha, respuesta)`, y uno compartido
además `arriendo` y `renovar(clave, ficha)`; `liberar` ya no existe. 34 de 34 en
`spec/banco/pagos.py`, 27 de 27 en el banco, 21 de 21 en `ataques.py` y h2spec 145 de 146, igual que
antes; 518 pruebas, que citan `PAG-001` a `PAG-033`.

---

## 0.8.0 · 25 de septiembre de 2026

### Un cuerpo que llegaba tras la respuesta dejaba de validarse

Terminar de responder cierra **nuestra** mitad de un flujo HTTP/2, no el flujo: el RFC 9113 §5.1
lo deja en *half-closed (local)* y el cliente puede seguir mandando cuerpo hasta que ponga
`END_STREAM`. El servidor lo olvidaba en cuanto el handler terminaba, así que una trama `DATA`
posterior no encontraba flujo y **la comprobación de `content-length` dejaba de existir**.

Un desajuste entre lo declarado y lo que llega es la puerta del contrabando de peticiones cuando
hay un proxy delante: dos intermediarios leen dos peticiones distintas de los mismos octetos.

Se colaba por intermitente. Solo fallaba cuando la respuesta le ganaba la carrera a la petición:
h2spec caía una de cada cinco veces y las 432 comprobaciones del módulo pasaban siempre, porque
ninguna esperaba a recibir la respuesta antes de mandar el cuerpo. No fue un descuido al
escribir: fue un camino de salida entero sin ejercitar, igual que la cookie de sesión de la
0.7.0.

Ahora el flujo se retiene hasta el `END_STREAM` del cliente, con tres cuidados que la retención
obliga a tomar: los respondidos no cuentan para el tope de concurrencia, se podan si se acumulan
—esperar un `END_STREAM` que quizá no llegue es memoria que decide el cliente— y se sueltan si la
conexión cae.

**Si sirves HTTP/2 detrás de un proxy, actualiza.**

### 40 % menos asignación en el parseo de cabeceras

Perfilado con Flight Recorder: el 80 % de lo que se asignaba bajo carga salía del parseo de la
petición, y dentro de él, de las cabeceras. Por cada línea se creaban cuatro cadenas —la línea, el
nombre, el valor y el recorte del valor—; con once cabeceras de un navegador real son cuarenta y
cuatro por petición.

El nombre se busca ahora en una tabla de las veintinueve habituales: si casa, se devuelve la
constante y no se asigna nada. El valor pasa de `substring().trim()` a un solo recorte con los
bordes calculados antes. Medido: 234,8 MB asignados → 141,0 MB.

### `cero new` recomienda un tope de montón

La orden que se enseña al crear un proyecto es la que se copia para siempre, así que ahora lleva
`-Xmx64m` y explica por qué en la misma salida. Sin tope, la JVM toma el 25 % de la memoria de la
máquina y no la devuelve mientras haya carga.

Medido: con `-Xmx64m` el RSS baja de 194 a 131 MB y el rendimiento no se mueve. La guía de
producción gana una sección con las cifras, con el desglose de memoria nativa —las estructuras de
G1 cuestan 52,9 MB, casi tanto como el montón que administran— y con **lo que no funciona**:
reducir la asignación un 40 % dejó el pico de RSS igual, porque quien decide crecer es el
recolector y el tope es lo que lo limita.

---

## 0.7.0 · 24 de septiembre de 2026

Publicada en Maven Central: los siete módulos, firmados.

### La cookie de sesión no salía por HTTP/2

Una sesión nueva se crea durante la petición y su cookie queda pendiente de emitir. El camino de
HTTP/1.1 la recogía al componer las cabeceras; el de HTTP/2 no, así que **sobre h2 la sesión se
creaba entera en cada petición**: el identificador cambiaba, el token CSRF con él y el formulario
siguiente fallaba la validación. En claro no se veía, porque ningún navegador habla h2 sin TLS.

Ahora `Http2Respuesta` emite la cookie pendiente al construir el bloque de cabeceras, que es el
único punto por el que pasan las dos salidas de una respuesta h2.

### `@Query(orElse = "")` no podía pedir la cadena vacía

El valor por omisión de `orElse` era la cadena vacía, y el vinculador la usaba como «no se declaró
defecto». Así que declarar `orElse = ""` —querer exactamente eso, que es lo normal en un filtro de
búsqueda— no daba `""` sino `null`, y con un parámetro `String` la acción recibía `null` donde su
autor había escrito lo contrario.

El centinela es ahora `Query.SIN_DEFECTO`, una cadena imposible de escribir por accidente. Mismo
arreglo en `@Form`. La corrección es compatible: quien nunca declaró `orElse` sigue recibiendo
`null`.

### Fechas y horas de SQL en `Json`

`java.sql.Date`, `java.sql.Time` y `java.sql.Timestamp` heredan de `java.util.Date`, y al
serializarse caían en la rama genérica: una fecha salía como instante UTC —con hora y zona que
nadie pidió— y una hora salía como una fecha de 1970. El síntoma de fuera era que las consultas se
llenaban de `to_char(...)` para no tocar el serializador.

Los tres se reconocen antes que `java.util.Date` y salen en su forma ISO: `2026-09-22`,
`14:30:00` y el instante completo, respectivamente.

### `Row` es un `Map`

`Row` implementa ahora `Map<String, Object>` de solo lectura: anidada dentro de una respuesta
JSON se serializa como objeto en vez de introspeccionarse por getters, y encaja en cualquier API
que pida un mapa. Las operaciones de escritura del contrato lanzan `UnsupportedOperationException`
—una fila se construye con `Row.of(...)` o `Row.from(...)`— y `get` sigue siendo insensible a
mayúsculas. Los accesores con tipo (`text`, `integer`, `date`, `as`…) no cambian.

### Aviso por variables `CERO_*` que no se aplican

Una variable de entorno mal escrita, o con el nombre de una clave en camelCase —que el traductor
pasa a minúsculas, así que nunca casa—, se leía y no tenía efecto, en silencio. Al arrancar, Cero
avisa ahora de toda variable `CERO_*` que no haya acabado en ninguna clave consultada, y si la
diferencia es solo de mayúsculas lo dice con el nombre correcto delante.

Es un aviso, no un fallo: el arranque sigue.

### `ServerOptions.http2(boolean)`

Apagarlo deja el servidor solo en HTTP/1.1: ni ALPN anuncia `h2`, ni se acepta `h2c` por
conocimiento previo ni por `Upgrade`. Viene encendido. Sirve para descartar el protocolo como
causa de un fallo sin cambiar nada más, y para un despliegue detrás de un proxy que ya termina h2.

### Migraciones: el troceador de SQL, `repair()` y `verify()`

`Migrations` parte cada archivo por punto y coma porque muchos drivers no aceptan varias
sentencias en un `execute`. El corte era literal, así que un `;` dentro de una cadena, de un
comentario de bloque o de un cuerpo `$$ … $$` partía la sentencia por la mitad y el motor
respondía con un error de sintaxis que no se parecía en nada al archivo escrito. Ahora el
troceador reconoce literales, identificadores entre comillas, comentarios de línea y de bloque
—anidados, como en PostgreSQL— y cadenas con etiqueta de dólar.

Dos métodos nuevos:

- **`repair()`** reescribe la huella de las migraciones ya aplicadas que hayan cambiado, sin
  reejecutar nada, y devuelve los nombres que tocó. Es la salida para una migración corregida que
  no altera lo que dejó en el esquema: sin esto, el arranque se para en todos los entornos y solo
  queda editar la tabla a mano.
- **`verify(fuenteDesechable)`** aplica el lote entero contra otro origen —una base vacía, pensada
  para integración continua— y devuelve una `Verificacion` en vez de lanzar: si algo falla, dice
  cuál es la migración y con qué mensaje.

### `cero-test`, un módulo nuevo

Pruebas de una aplicación Cero sin cablear nada, y sin dependencias fuera del JDK. Va en `scope`
de prueba.

- **`TestServer`** levanta la aplicación en un puerto libre —`start(Cero)` o
  `start(Class<?>...)`— y se cierra sola con try-with-resources.
- **`TestClient`** pide con las cookies conservadas entre llamadas, y elige protocolo con
  `http1()` o `http2()`.
- **`TestResponse`** afirma encadenando: `ok()`, `status(…)`, `header(…)`, `contains(…)` y
  `json(ruta, valor)`.
- **`TestDatabase`** registra un origen de datos para la prueba y aplica las migraciones.

### El fallback se saltaba la cadena de middlewares

**Rompiente en el comportamiento.** `withFallback` resolvía la ruta antes del despachador y, si no
había ninguna, llamaba al fallback y volvía — pero la cadena de middlewares vive dentro del
despachador. Resultado: en una aplicación de una sola página, el documento HTML y todos sus
estáticos no pasaban por ningún middleware.

El efecto era del revés de lo que uno espera: la API salía con `X-Frame-Options: DENY` y la
página, lo único que de verdad se puede meter en un iframe, sin ninguna cabecera. `RateLimit`
tampoco veía los estáticos.

Ahora el fallback es la terminal de la cadena cuando no hay ruta, así que los middlewares lo
envuelven por construcción y no por disciplina de quien configura la aplicación.

---

## 0.6.0 · 5 de septiembre de 2026

**La primera que se publica.** Las tres anteriores existieron y están documentadas, pero ninguna
llegó a un repositorio: quien quisiera usar el framework tenía que clonarlo y compilarlo. Con
esta, `dev.ginit.cero:cero-core` se declara como cualquier otra dependencia.

Trae además lo que faltaba para poder decir que el servidor está completo: habla HTTP/2, y lo
demuestra contra una suite escrita por otros.

### Java 25

**Rompiente: sube el mínimo de JDK 21 a 25.**

**Sube el mínimo de JDK 21 a JDK 25**, y es lo único de esta versión capaz de impedir que
arranque una aplicación que hoy funciona. Va aquí arriba y no entre los arreglos por eso: el resto
se resuelve recompilando, pero un servidor que corre un JRE 21 no ejecuta este jar.

El motivo es de plataforma, no de código: nada del framework usa una función posterior a la 21.
Se sube para no sostener dos objetivos de compilación a la vez, y porque el despliegue de
referencia ya corre sobre Temurin 25.

Comprueba las dos máquinas, que no son la misma: la que compila y la que ejecuta. Ver
[migrar-a-cero.md](migrar-a-cero.md).

### Licencia: de MIT a Apache 2.0

MIT es la más permisiva que existe: cualquiera puede coger esto, cerrarlo y venderlo sin devolver
nada y sin nombrar a nadie. Apache 2.0 permite exactamente lo mismo y añade tres cosas que MIT no
tiene: **concesión expresa de patentes** —con retirada automática para quien demande por patentes
a este proyecto—, **obligación de declarar los cambios** al redistribuir una versión modificada, y
una **cláusula de marca** que impide que un fork se presente como si fuera este proyecto.

Es además la de Spring, Quarkus, Micronaut y Javalin, así que no introduce fricción de adopción
frente a lo que compite con esto. Los avisos de terceros se conservan en el NOTICE, como exige
Apache 2.0.

### HTTP/2

**Las tres puertas:** conocimiento previo, `Upgrade: h2c` y **ALPN sobre TLS**. Esta última es la
que importa de cara a internet — ningún navegador habla h2 en claro, así que sin ALPN el módulo no
llegaba a un navegador nunca.

Capa de tramas, HPACK completo, multiplexación de verdad —24 peticiones de 120 ms en 129 ms sobre
una conexión—, control de flujo por conexión y por flujo, respuestas por `stream()` saliendo en
tramas según se escriben, CONTINUATION, trailers, SETTINGS negociados, PING, RST_STREAM y GOAWAY
con el código exacto que pide el RFC en cada caso.

Para la aplicación no cambia nada: recibe el mismo `Request` y el mismo `Response`.

**Las tablas de HPACK no están escritas a mano.** Se generan de los apéndices A y B del RFC 7541 y
se validan al parsearlas: la estática tiene que dar 61 entradas y la suma de Kraft del código de
Huffman tiene que valer 1 exacto, que es lo que demuestra que es un código prefijo completo. Una
tabla de 257 filas copiada a mano no revienta cuando se equivoca — decodifica mal, en silencio.

**Lo que no va a estar, y por qué:** PUSH_PROMISE está en desuso y los navegadores lo retiraron;
PRIORITY lo deprecó el RFC 9113; WebSocket sobre h2 es otro RFC y `switchProtocols()` falla con un
501 explícito en vez de devolver un 101 que en h2 no significa nada.

### Conformidad y seguridad de HTTP/2

**`h2spec`, la suite del ecosistema, dio 124 de 146 la primera vez.** Veintidós fallos que ninguna
prueba propia veía — que es exactamente para lo que sirve correr una escrita por otros: las de
casa comprueban lo que se nos ocurrió comprobar.

La causa grande era que no había máquina de estados de flujo. Hoy pasa **145 de 146**, y el que
falta —`3.5.2`— no aplica: manda `INVALID CONNECTION PREFACE` y espera un GOAWAY, pero en un
puerto compartido con HTTP/1.1 eso es una petición con un método que no existe y la respuesta
correcta es 501. Asume un puerto dedicado a h2c. Corre en integración continua en cada cambio.

**Las cuatro inundaciones conocidas del protocolo, con tope y prueba.** Ninguna es una entrada
malformada —cada trama es válida por separado— así que no las caza ningún control de sintaxis:

- **CVE-2024-27316**, CONTINUATION sin fin: el bloque de cabeceras crecía hasta agotar la memoria.
- **CVE-2023-44487**, Rapid Reset: anular un flujo lo sacaba del tope de concurrencia al instante,
  así que abrir-y-anular en bucle pedía trabajo sin límite.
- **Amplificación por tramas de control:** PING y compañía obligan a contestar y no cuestan nada.
- **Bomba de expansión en HPACK**, la que menos se ve venir: limitar el bloque comprimido no basta
  porque tres kilobytes en el cable pueden ser trescientos al salir.

Los cinco topes son configurables en `ServerOptions`, con javadoc que dice contra qué protege cada
uno.

### Trazado distribuido

**`Trace` — W3C Trace Context.** La cabecera `traceparent` entra, se hereda y sale:

```java
Cero.app().use(Trace.middleware()).start();
```

Desde ahí el identificador **aparece solo** en cada línea de `Log`, en el log de acceso y en las
llamadas salientes de `Http`. Ese es el punto: un trazado que hay que pasar a mano de método en
método se pierde en el primer método que no lo pasa, y entonces no sirve para nada.

La respuesta lleva `Trace-Id`, que convierte «me dio error» en «me dio error, aquí tienes el
número». `Trace.middlewareCallado()` lo omite si el servicio da a internet.

Una cabecera inválida no tumba la petición: se descarta y se empieza traza propia — un proxy mal
configurado no debe convertirse en una caída. Se validan versión, longitudes, hex en minúscula y
los identificadores todo a ceros, con 10 vectores.

**No trae exportador de tramos ni mide duraciones por operación.** Para eso está un agente de
OpenTelemetry, que no es asunto de un framework sin dependencias. Cero pone lo que solo Cero
puede poner: que el identificador entre, viaje y salga.

### Arreglado por el camino

- **Un `index.html` inmutable dejaba el sitio congelado.** `StaticFiles` aplicaba el mismo
  `Cache-Control` a todo, y para una SPA eso nunca es correcto: el documento no tiene huella en el
  nombre, así que servirlo inmutable significa que quien ya visitó el sitio no vuelve a pedirlo
  nunca — y como los nombres de los assets viven dentro, tampoco se entera de que existen. Los
  despliegues eran invisibles. Ahora los documentos se revalidan y los assets siguen inmutables.
- **Apagar esperaba diez segundos sin esperar a nadie.** `stop()` gastaba la ventana de gracia
  entera si quedaba una conexión con keep-alive ociosa, aunque no hubiera nada en vuelo. De 10 011
  ms a 2. La batería de pruebas pasó de doce minutos a cuarenta y cinco segundos.
- **`Messages` perdía el idioma base** si no se encadenaba `base(...)`: la negociación lo elegía y
  la búsqueda no lo encontraba, así que la página salía con los nombres de las claves.
- **`Textos` decía ser un `Map` y no cumplía el contrato:** `containsKey` era cierto para
  cualquier clave y `entrySet()` volvía vacío, así que un `if` sobre una clave inexistente era
  cierto y un `for` no recorría nada. Sin dar error.
- La subida a Java 25 estaba a medias: CI corría una matriz con JDK 21 que no podía compilar, los
  dos lanzadores dejaban pasar un 21 que luego fallaba, y el banco de pruebas no podía construirse.

### Ruido dirigido

1 200 entradas malformadas por corrida contra los dos parsers: peticiones HTTP/1.1 rotas por un
sitio al azar, tramas de h2 con tipos y longitudes inventados, y bytes puros detrás de un preámbulo
válido. El criterio no es qué contesta a cada una —cerrar es una respuesta válida— sino que después
de todas siga atendiendo.

La semilla es fija a propósito: un fuzzer con semilla del reloj falla un día de cada cincuenta en
integración continua y nadie puede reproducirlo.

### El contrato empieza a existir

`spec/` deja de ser un directorio que el LEEME cita y no existe. Va como borrador y lo dice en su
primera línea —hoy sigue mandando `java/`— con dos bloques numerados: los 23 vectores de RFC 9112
para HTTP/1.1 y 39 requisitos para HTTP/2, separando los que rompen la conexión de los que solo
cortan un flujo. La regla es que no se especifica lo que no está probado.

### Estado

**1 835 aserciones en verde**, ocho módulos, sin fallos. Eran 1 584 en 0.5.0.

---

## 0.5.0 · sin publicar

**La versión de la auditoría de seguridad.** Se revisó el código entero, y de ahí salen los diez
hallazgos de abajo. Cuatro de los cinco primeros estaban en lo añadido en 0.4.0, que era lo menos
rodado.

### Seguridad

- **`Sanitize.html` no saneaba.** Era una lista negra a base de expresiones regulares, y una
  lista negra de HTML siempre tiene un agujero más: `<svg/onload=alert(1)>` salía intacto porque
  el patrón de los manejadores exigía un espacio antes de `on…` y una barra no lo es.

  Ahora **nada de la entrada llega a la salida tal cual**: se reconoce lo que hay y se reescribe
  la salida solo con las etiquetas y los atributos de una lista de permitidos. Un atributo que no
  está en la lista no se examina para ver si es peligroso — no se emite. Las direcciones se
  juzgan tras deshacer las entidades y quitar los caracteres de control, porque el navegador
  también las deshace. Hay **166 aserciones** con un corpus de vectores conocidos.

- **`Live` repartía zonas privadas a cualquiera.** Una zona es un canal de difusión y el nombre
  lo manda el navegador, así que `pedidos-42` se lo llevaba quien escribiera `pedidos-42`. Nuevo
  `Live.autorizar((peticion, zona) -> …)`, que decide por conexión y por zona.

- **El apretón de manos de WebSocket no miraba `Origin`.** Un WebSocket lleva las cookies del
  sitio y la política del mismo origen no lo protege, así que cualquier web podía abrir el canal
  con la sesión de quien la visitara. Ahora solo el mismo origen, más los que se declaren con
  `Live.origenes(...)`.

- **`Live` crecía sin freno.** Sin tope de zonas por conexión, y el conjunto vacío se quedaba en
  el mapa para siempre. Tope de 32 zonas por socket, y la zona desaparece cuando se va el último
  oyente.

- **CORS admitía comodín con credenciales.** `Cors.anyOrigin().credentials(true)` devolvía el
  `Origin` de quien preguntara junto a `Access-Control-Allow-Credentials: true`, que es
  exactamente el agujero que el navegador prohíbe al vetar `*` con credenciales. Ahora falla al
  construirse, no al ejecutarse.

- **OAuth no comprobaba el `state`.** El javadoc mandaba guardarlo en la sesión y el ejemplo no
  lo comparaba nunca. Nuevos `autorizar(ctx)` e `intercambiar(ctx)`: guardan el verificador de
  PKCE y el estado en la sesión, los comparan en tiempo constante y los borran antes de canjear,
  así que el retorno vale una vez y solo para la sesión que lo pidió.

- **`Json` sin tope de anidamiento.** Un cuerpo de 50 KB de `[[[[…` agotaba la pila del hilo.
  Tope de 64 niveles.

- **`/cero/listo` publicaba el mensaje del fallo**, que en un fallo de conexión lleva el host y
  el puerto de la base de datos. Nuevo `Health.checks().publico()`: el código y el estado, nada
  más.

- **Un separador codificado en la ruta se decodificaba en silencio.** `/a%2Fb` se convertía en
  `/a/b` *después* de enrutar, así que un filtro por prefijo veía una cosa y el sistema de
  archivos otra. Ahora da 400.

- **UTF-8 mal formado en un marco de texto** se sustituía en silencio en vez de cerrar con 1007,
  y las longitudes de marco no exigían la forma más corta. Los dos según RFC 6455.

### Arreglado por el camino

- La versión que se escribía en el pom de cada proyecto nuevo estaba clavada en una constante y
  se quedaba atrás en cada subida. Ahora sale del pom, filtrada por Maven, y no hay un segundo
  número que acordarse de cambiar.
- La prueba del log de acceso leía la línea sin esperarla y fallaba de vez en cuando con la
  máquina cargada: el cliente puede volver antes de que el hilo que atendió acabe de desenrollar
  la cadena.

### Estado

**1 584 aserciones en verde**, ocho módulos, sin fallos. Eran 1 317 en 0.4.0.

> **Esta versión no se publicó.** Los arreglos se hicieron y se probaron, pero antes de
> etiquetarla llegaron HTTP/2, el trazado y el salto a Java 25, y salieron todos juntos en la
> [0.6.0](#060--5-de-septiembre-de-2026).

---

## 0.4.0 · sin publicar

**El `groupId` pasa a ser `dev.ginit.cero`**, un dominio propio, que es lo que exige Maven Central
y antes no se cumplía. Es un cambio rompiente en las coordenadas, y por eso va en una versión
propia. Las anteriores no se tocan: `0.2.0` y `0.3.0` siguen siendo exactamente lo que eran, y las
aplicaciones que las usan no se enteran.

> **Esta versión nunca se publicó.** El trabajo existió y se conserva la entrada, pero antes de
> etiquetarla llegó la auditoría de seguridad —ver [0.5.0](#050--sin-publicar)— y todo salió junto
> más tarde.

### Añadido

- **Respuestas binarias.** `Result.bytes(datos, tipo)` y `Result.download(datos, nombre, tipo)`
  devuelven bytes tal cual desde un controlador: un PDF, una imagen, un zip armado al vuelo.

  Antes no había forma de hacerlo sin bajar a `Response.send(byte[])` a mano, y el atajo obvio
  —devolver el binario como `String`— lo rompe en silencio: el cuerpo se escribe en UTF-8 y todo
  byte por encima de `0x7F` sale convertido en otra cosa. El archivo llega, pesa parecido y no
  abre. La prueba manda los 256 valores de un byte y los compara uno a uno, porque un «hola» en
  ASCII habría pasado sin enterarse de nada.

  `download` además sanea el nombre del archivo antes de meterlo en `Content-Disposition`: unas
  comillas o un salto de línea en un nombre que venga de fuera partirían la respuesta en dos.

### Arreglado por el camino

- `Registry.get` resolvía dentro de `computeIfAbsent` y `build()` vuelve a entrar en `get()`, así
  que las cadenas de servicios hondas lanzaban `IllegalStateException: Recursive update`.
- `Config` recortaba el prefijo de las variables de entorno con una longitud escrita a mano en
  vez de la del prefijo, así que la clave salía truncada —`CERO_SERVER_PORT` acababa en
  `o.server.port`— y la aplicación arrancaba con los valores por defecto en silencio. Ese camino
  no lo cubría ninguna prueba; ahora sí.

---

## 0.3.0 · 4 de agosto de 2026

Cierra la **fase 2** y recoge la auditoría externa completa. Es la primera versión que se
recomienda usar.

### Seguridad

| | |
|---|---|
| **Fijación de sesión** | `Session.regenerateId()` cambia el identificador conservando el contenido —token CSRF incluido—, y la cookie se reemite. Hay que llamarlo al identificarse. Antes el identificador de antes de entrar seguía valiendo después |
| **Agotamiento de memoria por estáticos** | el caché de recursos del classpath guardaba las ausencias, con la ruta pedida como clave: cada 404 dejaba dos entradas permanentes en un mapa sin tope. Un bucle sin autenticar llenaba el montón |
| **Limitador esquivable** | la ruta entraba en la clave, así que repartiendo la carga entre URLs se multiplicaba la cuota, y el mapa crecía con cada ruta inventada |
| **Enlaces simbólicos** | `readAttributes` los seguía aunque la línea de al lado declarara lo contrario |
| **Caducidad absoluta** | `sessionMaxLifetime(Duration)`. Antes solo contaba la inactividad: una sesión tocada de vez en cuando vivía para siempre |
| **CSRF** | `exempt` casaba por prefijo pelado: eximir `/api/publico` eximía `/api/publicoSECRETO` |

### Nuevo

- **`Controller`** — base **opcional** para controladores, con `param`, `query`, `form`, `session`,
  `usuario`, `view`, `json`, `redirect`, `fallo`… Quien no hereda sigue recibiendo el `Context`
  por parámetro. No guarda la petición en un campo: hay una instancia y un hilo virtual por
  conexión, así que sería una carrera.
- **`JdbcSessions`** — sesiones en tabla, para que sobrevivan al despliegue y las compartan varias
  instancias. Con `UPDATE` condicional: dos peticiones simultáneas no se pisan.
- **`ServerOptions.trustProxy(...)`** — `X-Forwarded-For` solo desde los proxies declarados. Sin
  esto, detrás de un proxy el limitador cuenta a todos juntos y el primero que llegue al tope
  bloquea el sitio.
- **`StaticFiles.cacheControl(...)`** — antes se emitían `ETag` y `Last-Modified` pero ninguna
  directiva de caché.
- **`Tx.setRollbackOnly()`** — una transacción anidada que falla condena a la externa. Antes, si
  quien la llamaba capturaba la excepción, la externa confirmaba con el trabajo a medias dentro.

### Corregido

- Un `Range` de más de 1 MB anunciaba en `Content-Range` un intervalo que el cuerpo no traía.
  Rompía vídeos y PDF grandes.
- Dos peticiones sobre la misma sesión se pisaban los datos, en silencio.
- El pool devolvía conexiones sin sanear: con una transacción abierta o `autoCommit` en `false`.
- Una carpeta del classpath se servía con 200 y el cuerpo vacío en vez de su `index.html`. Es lo
  que necesita una exportación estática, donde cada sección es una carpeta.
- `Jobs` pasa a llamarse **`Tasks`**.

### Renombrados

`Jobs` → `Tasks`. Sin alias: la clase nació esta misma semana y nunca se publicó.

### Añadido después de etiquetar la 0.3.0

Lo que sigue entró tras la etiqueta y saldrá en la **0.4.0**; el paquete `0.3.0` publicado no lo
lleva:

- **`Migrations`** — migraciones de esquema. Aplica los `.sql` de un directorio en orden y una
  sola vez, cada uno en su transacción, y **falla si un archivo ya aplicado cambió de huella**.
- **`Mail`** — cliente SMTP sobre `Socket`, con STARTTLS y AUTH LOGIN. JavaMail no es parte de
  Java SE, así que mandar un correo obligaba a traerse una dependencia.
- **`Sse`** — eventos del servidor al navegador. El panel del sitio ya no pregunta cada dos
  segundos: el servidor empuja.
- **`StaticFiles.spa()`** — respaldo para React, Svelte y Vue con rutas de cliente.
- **`cero new … --front`** — genera el proyecto separado en `backend/` y `frontend/`, con CORS de
  desarrollo y el respaldo de SPA ya puestos.

### Cifras

| | 0.2.0 | 0.3.0 |
|---|---|---|
| Pruebas | 1 262 | **1 292** |
| Núcleo (cuatro módulos) | 308 KB | **317 KB** |
| Clases de producción | 145 | **149** |

---

## 0.2.0 · 2 de agosto de 2026

Primera versión desplegada. El framework ya se sostiene entero: servidor HTTP/1.1 propio con
un hilo virtual por conexión, router, pipeline, inyección, JSON, plantillas, capa de datos,
WebSocket, TLS recargable, instalador de una orden para los tres sistemas.

**No usar.** Su contenido cambió varias veces bajo el mismo número, y arrastra los defectos que
corrige la 0.3.0 — dos de ellos explotables desde fuera sin credenciales.
