# Banco de conformidad

Los vectores son **bytes sobre un socket**. No saben en qué lenguaje está escrito quien responde,
y por eso el mismo juez vale para `java/`, para `rust/` y para las implementaciones que vengan.
Es lo que convierte `spec/` en un contrato comprobable en vez de un documento.

```bash
python3 spec/banco/correr.py 127.0.0.1 8777
```

Los dos guiones corren con Python 3.9 o posterior, sin nada fuera de la biblioteca estándar.

## Lo que el servidor bajo prueba tiene que ofrecer

No basta con que escuche. Seis vectores esperan 200 y varios ejercitan el encuadre del cuerpo, y
**el encuadre solo se comprueba si alguien lee el cuerpo**. Un servidor que responde sin leerlo
pasa por válido sin haber parseado nada.

| Ruta | Verbo | Qué tiene que hacer |
|---|---|---|
| `/` | GET | responder 200 |
| `/eco` | GET, POST | **leer el cuerpo entero** y devolverlo |
| `/grande` | GET | responder 1 MiB, que es lo que usa `H2-054` |
| `/cabecera` | POST | responder 200 con el cuerpo, como texto, en la cabecera `X-Valor`; sin CSRF |
| `/descarga` | GET | responder 32 MiB, para el vector legítimo de `H2-038` y para `HTTP-030` |

Esto se aprendió fallando: el primer servidor de prueba contestaba `ok` a todo sin tocar el
cuerpo, y el vector del trozo no hexadecimal daba 200 en vez de 400. La implementación estaba
bien; el arnés no ejercitaba el camino. Es la misma lección que el banco de rendimiento dio esa
misma semana, en otra capa.

## Los vectores

27, sobre 16 apartados de RFC 9112, RFC 9110 y RFC 3986: 23 extraídos de la batería de Java y cuatro de `RUT-038`, en
`conformidad-http1.json`. Cada uno lleva el apartado que lo exige, los octetos que se mandan y el
estado que se espera.

## Los ataques: `ataques.py`

Veintiún vectores más, para los requisitos que solo se ven con el reloj en la mano, con un tope, con
la memoria del proceso o con el proceso mismo: los seis de HTTP/2 Bomb (`H2-050` a `H2-055`), los doce de HTTP/1.1
(`HTTP-024` a `HTTP-032`) y tres legítimos, para que el juez vigile también el exceso de defensa:
una descarga de 32 MiB tiene que terminar, anular una descarga a medias y pedir otra por la misma
conexión no es pasarse del presupuesto, y una subida de 4 MiB tiene que volver entera. Este
no se conecta a un servidor que ya corre: **lo arranca él**, porque necesita plazos cortos y porque
`HTTP-025` y `HTTP-031` comprueban justo que el servidor se niegue a arrancar, y `HTTP-032`, cómo se para.

```bash
python3 spec/banco/ataques.py ./c++/build/conforme
python3 spec/banco/ataques.py ./rust/target/release/conforme
python3 spec/banco/ataques.py java -cp java/cero-http/target/classes:java/cero-http/target/test-classes cero.http.Conforme
(cd python && python3 ../spec/banco/ataques.py --solo-http1 python3 -m cero.conforme)
(cd csharp && python3 ../spec/banco/ataques.py --solo-http1 dotnet Conforme/bin/Release/net10.0/Conforme.dll)
(cd typescript && python3 ../spec/banco/ataques.py --solo-http1 node conforme.ts)
```

`--solo-http1`, delante de la orden, es para una implementación que todavía no habla HTTP/2, como
la de Python: corre los trece de HTTP/1.1 y marca los ocho de h2 como «n/a», sin contarlos ni como
pasados ni como fallados. El resumen lo dice en una línea aparte.

A la orden le añade `<puerto> <plazo en ms>`, y se conecta a `127.0.0.1`: los tres servidores de
conformidad escuchan solo ahí. En macOS, un socket que escucha en `0.0.0.0` con `SO_REUSEADDR`
comparte el puerto con otro proceso que ya escucha en `127.0.0.1`, y entonces contesta el otro. El servidor de conformidad tiene que usar ese plazo
para esperar crédito y para escribir, y el doble para la inactividad; con 0 o con un número
negativo tiene que terminar con un código distinto de cero sin llegar a escuchar. **Sin argumentos**, tiene que llamar a `escuchar()` sin puerto, que es lo que comprueba `HTTP-031`. El banco usa un
segundo, y tarda unos veinte con C++ o Rust en un Mac con Apple Silicon; algo más con Java, por el arranque de la JVM.

Tres de los de `HTTP-027` miden la memoria residente del proceso que arrancan, y de sus hijos, con
`ps -A -o pid=,ppid=,rss=`, que vale igual en macOS y en Linux. La comparan con la de justo antes
del vector y fallan si crece más de 64 MiB: mucho menos que los 640 MiB que anuncian las 64
conexiones, y mucho más que lo que cuesta atenderlas. En Windows no hay `ps`, y esos tres salen
«n/a», contados aparte como los de h2.

| Vector | El ataque | Lo que se espera |
|---|---|---|
| `H2-050` | una `cookie` en la tabla dinámica y sus referencias de un octeto: 256 campos, y después 303 en 314 octetos; antes comprueba que la lista anunciada cabe | 256 se atienden; 303, GOAWAY ENHANCE_YOUR_CALM |
| `H2-051` | una cabecera de 4 000 octetos referenciada hasta justo el tope anunciado, y una vez más | la primera se atiende; la segunda, GOAWAY ENHANCE_YOUR_CALM |
| `H2-052` | ventana inicial 0 y un `WINDOW_UPDATE` de un octeto cada cuarto de plazo | RST_STREAM CANCEL antes de que salga la respuesta entera, y no antes de ¾ del plazo |
| `H2-053` | ningún flujo y `PING`, `WINDOW_UPDATE`, `SETTINGS` y `PRIORITY` cada cuarto de plazo | GOAWAY NO_ERROR al pasar la inactividad, y no antes de ¾ de ella |
| `H2-054` | una petición a `/grande` sola, y después 40 con la ventana inicial a 0 | la sola se atiende; las 40, GOAWAY ENHANCE_YOUR_CALM |
| `H2-055` | un `content-length` de 11 MiB sin cuerpo; después 11 MiB sin declarar a `/eco` y a `/`, respetando el control de flujo | 413 y RST NO_ERROR al declarado; a los otros, 413 o RST NO_ERROR |
| `H2-038` (legítimo) | `GET /descarga`, 32 MiB, con un `WINDOW_UPDATE` de flujo y de conexión por cada DATA | la descarga termina: el crédito no es una inundación |
| `H2-054` (legítimo) | `GET /descarga`, `RST_STREAM CANCEL` en cuanto llega el primer DATA, y otra `GET /descarga` por la misma conexión | la segunda termina: un flujo anulado suelta su parte del presupuesto (RFC 9113 §5.1) |
| `HTTP-024` | una petición keep-alive, otra a media inactividad por la misma conexión, y silencio | las dos se atienden; la conexión se cierra, no antes de ¾ de la inactividad |
| `HTTP-026` | `Content-Length` de 11 MiB y ningún octeto de cuerpo | 413 sin esperar al cuerpo |
| `HTTP-028` | `GET /` con `Connection: keep-alive, Close`, y otra con `close` en una segunda línea `Connection` | 200, y la conexión se cierra antes de media inactividad |
| `HTTP-027` | 64 conexiones con `Content-Length: 10485760`, dentro del tope, que gotean un octeto cada décima de segundo durante 1,5 s | la memoria no crece más de 64 MiB; un 413 también vale |
| `HTTP-027` | lo mismo con `Transfer-Encoding: chunked` y un trozo de `a00000` | la memoria no crece más de 64 MiB; un 413 también vale |
| `HTTP-027` | 2 MiB a `/eco` en trozos de un octeto, 12 MiB en el cable | el eco vuelve entero o 413, y la memoria no crece más de 64 MiB |
| `HTTP-027` | hasta 64 conexiones que anuncian 10 MiB, una por `Content-Length` y la siguiente por tamaño de trozo, y mandan un octeto; cuando una recibe respuesta, la siguiente anuncia la mitad, hasta 1 KiB. Con ellas colgadas, `GET /` y dos `POST /eco` de 5 octetos y de 64 KiB | las tres reciben 200: lo anunciado no ocupa el presupuesto de nadie |
| `HTTP-027` (legítimo) | 4 MiB a `/eco` con `Content-Length` y otros 4 en trozos de 64 KiB | los dos vuelven enteros |
| `HTTP-025` | arrancar con un plazo de 0 y de -1 | el proceso termina con error y nadie escucha |
| `HTTP-029` | `POST /eco` en HTTP/1.0 con `Connection: keep-alive` y `Transfer-Encoding: chunked`, y otra petición por la misma conexión | la conexión se cierra tras la primera respuesta |
| `HTTP-030` | `GET /descarga` leído a 512 KiB/s durante 5 s, y después deprisa | la conexión se corta con un RST, pasado al menos un plazo, sin que lleguen los 32 MiB; una respuesta parada con la conexión abierta no vale |
| `H2-031` | una respuesta con la ventana a 0, abierta 0,3 s después con `SETTINGS` y con `WINDOW_UPDATE` | DATA en menos de 0,4 s las dos veces |
| `HTTP-033` | seis valores con CR, LF o NUL a `/cabecera`, 2000 al azar (`CERO_AZAR` los cambia) y, con HTTP/2, cuatro más | 500 a los prohibidos y ninguna cabecera que la ruta no puso; `bien` vuelve tal cual |
| `HTTP-031` | arrancar sin argumentos con `PUERTO` a `abc`, `0`, `65536`, `-1`, vacío y un puerto libre con `+` delante, con un espacio delante, con uno detrás y en dígitos árabes; y con ese puerto bien escrito | los nueve terminan con error y un mensaje que nombra `PUERTO`; el bueno escucha en `127.0.0.1` |
| `HTTP-032` | con un plazo de 10 s, un `GET /` y, por la misma conexión, la mitad de un cuerpo a `/eco`; `SIGTERM` y, cuando deja de aceptar o a los 5 s, la otra mitad | la conexión nueva se rechaza, el eco vuelve entero y el proceso sale con 0 |

## Los pagos: `pagos.py`

34 vectores para [`spec/pagos.md`](../pagos.md): avisos firmados (`PAG-001` a `PAG-016`) e
idempotencia (`PAG-017` a `PAG-024` y `PAG-030` a `PAG-032`). Se conecta a un servidor que ya corre, como `correr.py`:

```bash
python3 spec/banco/pagos.py 127.0.0.1 8777
```

**Los ocho lenguajes lo pasan entero (34 de 34).** `./cero verificar` lo corre en los ocho. El juez se escribió con el contrato y se probó contra un servidor simulado
de unas cien líneas que no está en el repositorio: la versión de 33 vectores dio con él 33 de 33, igual atendiendo de una en una que con hilos; la primera versión, de 28 vectores, dio 28 de 28 y, con tres defectos puestos
a propósito —tolerancia sin límite, sin memoria de avisos vistos y sin 409— dio 23 de 28.

El servidor de conformidad tiene que ofrecer, además de lo de arriba, estas rutas, con CSRF activo
y `/pagos/cobro` eximida de él (`/pagos/protegido`, no):

| Ruta | Verbo | Qué tiene que hacer |
|---|---|---|
| `/pagos/aviso` | POST | aviso con el secreto `cero-conformidad-pagos-no-es-un-secreto` y la tolerancia y el tope por defecto. La acción lee el JSON y espera `espera` ms si viene; después, si `tipo` es `falla`, falla; si no, suma uno a `avisos` y devuelve `{"id": <id del evento>}` |
| `/pagos/cobro` | POST | con `idempotente()` activo en el servidor. Lee `{"monto", "espera", "falla", "irrepresentable", "relleno"}` (un JSON roto es su 400), suma uno a `cobros`, espera `espera` ms si viene, falla si `falla` es verdadero; si `irrepresentable` es verdadero devuelve algo que Cero no puede serializar (un NaN, un ciclo); si no, `{"cobro": <cobros>, "monto": <monto>}`, y con `relleno` además `"relleno"`, un texto de esa cantidad de letras `a` |
| `/pagos/protegido` | POST | sujeta a CSRF y a `idempotente()`; sin token, su 403 abre sesión con `Set-Cookie`. La acción no se alcanza en el juez. Una implementación sin CSRF ni sesiones no la monta: con su 404, el vector de CSRF de `PAG-024` y el de cookies partidas de `PAG-023` no aplican |
| `/pagos/cuenta` | GET | `{"avisos": <n>, "cobros": <n>}` |

El secreto es público a propósito: solo firma avisos de prueba. Las claves y los eventos llevan un
UUID nuevo en cada corrida, así que el juez puede repetirse contra el mismo proceso sin chocar con
lo que guardó la anterior.

| Vector | Lo que se manda | Lo que se espera |
|---|---|---|
| `PAG-001` | un aviso firmado ahora | 200 con su `id`, y `avisos` sube uno |
| `PAG-002` | JSON con espacios, tabuladores, otro orden y escapes `\u`, firmado tal cual | 200 |
| `PAG-003` | el aviso en dos trozos | 200 |
| `PAG-004` | sin `Firma`; `basura`, sin `t`, sin `v1`, solo `v0`, `t` con letras o con `+`, dos cabeceras | 400, y `avisos` no cambia |
| `PAG-005` | firma al azar, con otro secreto, con otra `t`, y un octeto del cuerpo cambiado | 401 con `WWW-Authenticate: Firma` |
| `PAG-006` | un `v1` malo, un `v0` y un `v1` bueno | 200 |
| `PAG-008` | `t` de hace 600 s y de dentro de 600 s, bien firmadas; y a ±240 s | 401 las dos primeras, 200 las otras |
| `PAG-009` | el mismo aviso dos veces | 2xx las dos, y `avisos` sube uno |
| `PAG-011` | 1 MiB y algo de cuerpo; y solo un `Content-Length` de 1 MiB + 1 | 413, el segundo en menos de 4 s |
| `PAG-012` | un cuerpo que no es JSON, bien firmado | 400 |
| `PAG-013` | un aviso cuya acción falla, dos veces | 500 las dos: el fallo no queda como visto |
| `PAG-014` | un aviso sin token CSRF | 200 y ningún `Set-Cookie` |
| `PAG-016` | dos 401, por firma y por tiempo | ninguno contiene la firma esperada ni el secreto, y dicen lo mismo |
| `PAG-017` | `GET /pagos/cuenta` con una clave inválida | 200 |
| `PAG-018` | dos cobros sin clave | 200 y `cobros` sube dos |
| `PAG-019` | clave vacía, de 256, con espacio, con `ñ`, con `/` y dos cabeceras; y una de 255 | 400 las seis, 200 la última; entre comillas y sin ellas, la misma |
| `PAG-020` | la misma clave y el mismo cuerpo | el mismo estado y cuerpo, `Idempotent-Replayed: true` solo en la segunda, y `cobros` sube uno |
| `PAG-021` | la misma clave con otro monto, y otra vez con el original | 422, y después la respuesta original |
| `PAG-022` | un cobro que espera 1,5 s y, a los 0,4 s, otro con la misma clave | la acción una vez; el de en medio, 409 o la copia con `Idempotent-Replayed: true` cuando la primera ya terminó |
| `PAG-023` | la misma clave con otro `Authorization` | otra operación: `cobros` sube dos |
| `PAG-009` | un aviso que espera 1,5 s y, a los 0,4 s, el mismo; y lo mismo con uno que falla | la acción una vez; el duplicado, 409 o un 2xx que llega cuando el primero ya terminó; con el que falla, el duplicado nunca 2xx |
| `PAG-024` | un cobro que falla, dos veces con la misma clave | 500 y el mismo 500 con `Idempotent-Replayed: true`, con la acción una vez |
| `PAG-024` | `POST /pagos/protegido` sin token con la clave, y después un cobro con ella | 403 y después 200: el 403 no la gastó |
| `PAG-024` | un JSON roto dos veces con la misma clave, y después uno bueno | 400, 400 con `Idempotent-Replayed: true`, y 422 |
| `PAG-023` | dos sesiones de `/pagos/protegido`; un cobro con `Cookie: preferencia=1` y otra `Cookie` con cada sesión, la misma clave | dos operaciones: `cobros` sube dos |
| `PAG-030` | un cobro con `relleno` de 60 000 octetos y otro de 70 000, cada uno dos veces con su clave | el primero se repite entero; el segundo, 200 y después 409; la acción, una vez cada uno |
| `PAG-031` | un cobro `irrepresentable`, dos veces con la misma clave | 500 y el mismo 500 repetido, con la acción una vez |
| `PAG-032` | un aviso con firma mala y una `Idempotency-Key`, y después bien firmado con la misma | 401 y 200 |

## El límite de peticiones: `limite.py`

Tres vectores para `SEG-020`, `SEG-021` y `SEG-022` de [`spec/seguridad.md`](../seguridad.md). Arranca el servidor de conformidad con la variable de entorno `CERO_CUPO=5` (ventana de 60 s) y manda cada petición por su propia conexión:

```bash
(cd python && python3 ../spec/banco/limite.py python3 -B -m cero.conforme)
(cd go && python3 ../spec/banco/limite.py ./conforme)
(cd csharp && python3 ../spec/banco/limite.py dotnet Conforme/bin/Release/net10.0/Conforme.dll)
(cd typescript && python3 ../spec/banco/limite.py node conforme.ts)
```

| Vector | Lo que se manda | Lo que se espera |
|---|---|---|
| `SEG-021` | cinco `GET /` por conexiones distintas | 200 con `X-RateLimit-Limit: 5` y `X-RateLimit-Remaining` de 4 a 0 |
| `SEG-020` | una sexta `GET /` | 429 con `X-RateLimit-Remaining: 0` y `Retry-After` entre 1 y 60 |
| `SEG-022` | siete rutas y verbos fijos (incluidos `/nada` y `OPTIONS *`) y 2000 peticiones al azar (`CERO_AZAR` los cambia) | todas 429 |

## Las cabeceras de seguridad: `cabeceras.py`

Seis vectores para `SEG-001` a `SEG-006` de [`spec/seguridad.md`](../seguridad.md). Arranca el servidor de conformidad con su configuración por defecto y comprueba las cabeceras en respuestas normales, errores y un rechazo del parser:

```bash
(cd python && python3 ../spec/banco/cabeceras.py python3 -B -m cero.conforme)
(cd go && python3 ../spec/banco/cabeceras.py ./conforme)
(cd csharp && python3 ../spec/banco/cabeceras.py dotnet Conforme/bin/Release/net10.0/Conforme.dll)
(cd typescript && python3 ../spec/banco/cabeceras.py node conforme.ts)
```

| Vector | Lo que se comprueba | Lo que se espera |
|---|---|---|
| `SEG-001` | `GET /`, `GET /nada`, `OPTIONS *`, `GET /` sin `Host` y 2000 al azar | todas llevan `X-Content-Type-Options: nosniff` |
| `SEG-002` | `GET /` | `X-Frame-Options` impide el enmarcado (`DENY` o `SAMEORIGIN`) |
| `SEG-003` | `GET /` | `Referrer-Policy` declarada |
| `SEG-004` | `GET /` | `Permissions-Policy` incluye `camera=()`, `microphone=()`, `geolocation=()` |
| `SEG-005` | `GET /` sin TLS | sin `Strict-Transport-Security` |
| `SEG-006` | `GET /` sin CSP declarada | sin `Content-Security-Policy` |

## CORS: `cors.py`

Seis vectores para `SEG-008` a `SEG-013` de [`spec/seguridad.md`](../seguridad.md). Arranca el servidor de conformidad con `CERO_CORS=https://app.pe`:

```bash
(cd python && python3 ../spec/banco/cors.py python3 -B -m cero.conforme)
(cd go && python3 ../spec/banco/cors.py ./conforme)
(cd csharp && python3 ../spec/banco/cors.py dotnet Conforme/bin/Release/net10.0/Conforme.dll)
(cd typescript && python3 ../spec/banco/cors.py node conforme.ts)
```

| Vector | Lo que se comprueba | Lo que se espera |
|---|---|---|
| `SEG-008` | `GET /` con `Origin: https://app.pe` | 200 con `Access-Control-Allow-Origin: https://app.pe` |
| `SEG-009` | `GET /` con origen permitido y ajeno | `Vary: Origin` |
| `SEG-010` | `GET /` con origen ajeno | 200 sin cabeceras `Access-Control-*` |
| `SEG-011` | `GET /` sin `Origin` | 200 sin cabeceras `Access-Control-*` |
| `SEG-012` | preflight `POST` y `PROPFIND` | 204 con métodos, cabeceras y `Max-Age`; `PROPFIND` 403 |
| `SEG-013` | preflight de origen ajeno | 403 sin cabeceras `Access-Control-*` |
