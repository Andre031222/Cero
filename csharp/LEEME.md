# Cero en C#

Séptima implementación del contrato de [`spec/`](../spec), en C# sobre .NET 10. Como las otras, se
escribe contra los requisitos numerados y no traduciendo el código de otro lenguaje, y la juzgan los
mismos vectores: bytes sobre un socket que no saben en qué lenguaje está escrito quien responde.

**Estado: en marcha, hito 1, y pagos.** HTTP/1.1, ruteo, avisos firmados e idempotencia. **27 de 27
vectores del banco**, **13 de 13 en los ataques de HTTP/1.1** (los ocho de HTTP/2 no aplican
todavía), **31 de los pagos** (2 no aplican sin sesiones ni CSRF) y **87 requisitos citados** por 133
pruebas.

| Hito | Qué cubre | Estado |
|---|---|---|
| 1 | HTTP/1.1, ruteo, petición, respuesta y JSON | 27 de 27 · 13 de 13 · `HTTP-001`–`HTTP-032`, `RUT-001`–`RUT-013`, `RUT-017`, `RUT-019`–`RUT-021`, `RUT-023`–`RUT-026`, `RUT-038` |
| 2 | Sesiones | por hacer |
| 3 | Seguridad transversal | por hacer |
| 4 | Observabilidad | por hacer |
| 5 | Middleware, manejo de fallos y el resto del ruteo | por hacer |
| 6 | HTTP/2 | por hacer |

## Su propio servidor

Cero no usa Kestrel, ASP.NET Core, `HttpListener` ni las piezas de servidor de `System.Net.Http`.
Escucha con `System.Net.Sockets.Socket`, atiende cada conexión en una tarea asíncrona y lee las
peticiones con un parser propio de RFC 9112. Lo único que toma de la biblioteca de clases además de
los sockets es `System.Text.Json`. No hay ningún paquete de NuGet, tampoco en las pruebas, así que
`dotnet build` no necesita más red que la que ya usó el SDK al instalarse.

Ante una ambigüedad, el parser rechaza en vez de adivinar: 400, 431, 501 o 505, y cierra la
conexión. Todo lo que llega de la red tiene tope de tamaño, de cantidad y de tiempo:

| Qué | Por defecto | Cómo se cambia |
|---|---|---|
| Línea de petición y cada cabecera | 8 192 octetos, 431 si pasa | fijo |
| Número de cabeceras y de trailers | 100, 431 si pasa | fijo |
| Cabeceras o trailers en total | 32 KiB, 431 si pasa | fijo |
| Cuerpo | 10 MiB, 413 antes de leerlo | `.LimiteCuerpo(octetos)` |
| Espera por cada lectura, y por cada 1 MiB de respuesta o lo que le falte | 30 s, y se cierra | `.Espera(plazo)` |
| Cabeceras enteras | 10 s, 408 si no llegan | `.PlazoCabecera(plazo)` |
| Cuerpo entero | 60 s, 408 si no llega | `.PlazoCuerpo(plazo)` |
| Conexión ociosa, antes de la primera petición o entre dos | 10 s, y se cierra | `.Inactividad(plazo)` |
| Apagado con `SIGTERM` | 10 s para terminar lo empezado | `.Apagado(plazo)` |
| Conexiones a la vez | 256, 503 a la que sobra | `.MaximoConexiones(n)` |
| Rechazos con 503 a la vez | 16; las que pasan de ahí se cierran sin respuesta | fijo |

Un plazo o un tope a 0 o negativo lanza `ArgumentOutOfRangeException` al configurarlo, así que el
servidor no llega a escuchar (`HTTP-025`); también un plazo de más de 24 días, que el reloj de .NET
no sabe contar. El cuerpo ocupa lo que llega y no lo que se anuncia (`HTTP-027`): se lee en porciones
de 64 KiB como mucho, sobre un búfer que crece con los datos, y un trozo de un octeto no deja nada
detrás salvo ese octeto. Al parar el servidor con `Dispose()` se cierran también las conexiones
abiertas.

Una respuesta avanza al menos 1 MiB, o lo que le falte, en cada plazo de `.Espera()`, contado para la
cabeza y el cuerpo juntos (`HTTP-030`). Con los 30 s por defecto son unos 35 KiB/s: quien lee más
despacio pierde la conexión, aunque cada lectura suya llegue a tiempo.

Con `SIGTERM`, `Escuchar()` atiende las conexiones que ya esperaban en la cola del sistema, deja de
aceptar, cierra las ociosas que no manden nada en 100 ms, termina las
peticiones que ya habían empezado a llegar, también las canalizadas, y vuelve; el proceso sale con 0
(`HTTP-032`). Lo que siga a medias al acabar el margen se corta. La aplicación no escribe nada para
esto.

El tope de conexiones nunca pasa de lo que el sistema deja abrir: al arrancar, Cero lee el límite de
descriptores del proceso (`ulimit -n`) y, si el tope configurado más los 16 rechazos y una reserva de
64 no caben, lo baja y lo dice por la salida de errores. Así, con `ulimit -n 256`, atiende 176
conexiones y no se queda sin descriptores para el runtime. HTTP/1.0 con `Transfer-Encoding` se
responde y se cierra, como pide RFC 9112 §6.1 (`HTTP-029`), y `close` entre los tokens de `Connection`
cierra siempre, aunque también esté `keep-alive` (`HTTP-028`). El `Host`, y la autoridad de un destino en
absolute-form, tienen que ser `host[:puerto]`; una autoridad con `usuario@` da 400. Una acción que devuelve un estado fuera de 200 a 599, o una cabecera que no es un token o
lleva un carácter de control, responde 500. Un fallo en una acción responde 500 sin el mensaje interno
y no cierra la conexión; un cliente que corta a media respuesta no tumba nada.

## Empezar en C#

Cero todavía no está en NuGet. Se usa desde un clon del repositorio, con una referencia al proyecto:

```bash
git clone https://github.com/Andre031222/Cero
dotnet new console -o mi-api && cd mi-api
dotnet add reference ../Cero/csharp/Cero/Cero.csproj
```

Y una ruta es una línea:

```csharp
using Cero;

new Servidor()
    .Get("/", _ => new { hola = "mundo" })
    .Get("/saludo/{nombre}", c => new { saludo = $"hola, {c.Variable("nombre")}" })
    .Post("/eco", c => c.Json())
    .Escuchar();
```

Una sola línea trae Cero. `Escuchar()` toma el puerto de la variable `PUERTO`, o 8080, y atiende en
`127.0.0.1`. `PUERTO` son solo dígitos, de 1 a 65535; con cualquier otro valor, también vacío, no
arranca: una línea de error nombra `PUERTO` y el proceso sale con 1 (`HTTP-031`). `Escuchar(9000)` fija otro puerto y `.Direccion("0.0.0.0")` abre todas las interfaces.
El ejemplo, con su prueba de punta a punta y su memoria medida, está en
[`ejemplos/csharp/`](../ejemplos/csharp/).

Lo que devuelve una acción decide la respuesta:

| La acción devuelve | La respuesta |
|---|---|
| una `Respuesta` | esa, tal cual |
| `null` | 204 sin cuerpo |
| un `string` | 200, `text/plain; charset=utf-8` |
| un `byte[]` | 200, `application/octet-stream`, sin tocar un octeto |
| cualquier otro objeto, también un `JsonElement` que sea `null` | 200, `application/json`, con los nombres en camelCase y sin reescapar `ñ` ni `<&>'` |

Una acción puede ser `async`: `.Get("/x", async c => { await Algo(); return new { listo = true }; })`
se espera antes de responder. Una acción que devuelve una `Task` sin esperarla responde 500 y lo dice
en el registro.

`Respuesta.Texto`, `Respuesta.Json`, `Respuesta.Bytes`, `Respuesta.Vacia` y `Respuesta.Redirigir`
fijan el estado a mano, y `.Con(nombre, valor)` pone una cabecera, en lugar de la que tuviera ese
nombre. Una acción que lanza `new Rechazo(403, "motivo")` responde ese estado con ese texto.
`c.Json()` da un `JsonElement` y `c.Json<T>()` un tipo propio, también `JsonObject` o `JsonArray` si
se quiere esa forma; los dos responden 400 si el cuerpo no es JSON válido, repite una clave, trae un
número infinito o un sustituto UTF-16 suelto, no tiene esa forma o le falta un campo obligatorio, sin
`try` en la aplicación.

El pipeline se puede llamar sin socket: `await servidor.Responder(new Peticion("GET", "/saludo/ana"))`
devuelve la `Respuesta`, y así se prueban las rutas de una aplicación sin abrir un puerto.

## Pagos

`.Aviso(camino, secreto, accion)` registra un `POST` para los avisos firmados de un proveedor de
pagos, y `.Idempotente()` hace que un `POST` o `PATCH` con `Idempotency-Key` repetido reciba la
primera respuesta en vez de ejecutar la acción otra vez. Es el contrato de
[`spec/pagos.md`](../spec/pagos.md), y la guía está en [`docs/pagos.md`](../docs/pagos.md).

```csharp
new Servidor()
    .Aviso("/pagos/aviso", Environment.GetEnvironmentVariable("SECRETO_PAGOS")!, c => MarcarPagado(c.Json()))
    .Post("/cobros", c => CrearCobro(c.Json()))
    .Idempotente()
    .Escuchar();
```

| Qué | Por defecto | Cómo se cambia |
|---|---|---|
| Cabecera de firma | `Firma` | `.Aviso(camino, secreto, accion, "Stripe-Signature")`; tiene que ser un token |
| Tolerancia del reloj | 300 s | `.Aviso(..., tolerancia: TimeSpan.FromMinutes(2))` |
| Cuerpo de un aviso | 1 MiB, 413 antes de leerlo, por patrón de ruta | fijo |
| Secreto | 16 octetos como mínimo, si no, `ArgumentException` al registrar | — |
| Almacén de claves | en memoria, 100 000 claves y 256 MiB contando clave, huella, cabeceras y cuerpo, y 1 MiB por cada clave en curso; lleno, 503 con `Retry-After` antes de la acción | `.Idempotente(almacen)` con un `IAlmacenIdempotente` |
| Retención | 24 h desde que terminó la acción | fijo |
| Marca «en curso» | en memoria, vive hasta que la acción termina; en un almacén compartido, la renueva Cero cada media `Concesion` | la `Concesion` del almacén |

La firma se comprueba con `HMACSHA256` y `CryptographicOperations.FixedTimeEquals` sobre los octetos
del hexadecimal, sin paquetes. Un aviso repetido dentro de la tolerancia se responde 200 sin
ejecutar la acción; uno que llega mientras el primero sigue en curso, 409; uno cuya acción falló no
cuenta como visto. Lo visto y lo que está en curso viven en un solo mapa: marcar un aviso como en
curso es un único insertar si no existe, así que dos copias a la vez no corren la acción dos veces.
Un JSON con claves repetidas es 400, como en `Peticion.Json()`. La tolerancia es de 1 s como mínimo.

Todo lo que da la acción por debajo de 500 se guarda y gasta la clave, también un `Rechazo(402)` o el
400 de un JSON que la acción leyó; un 5xx de la acción la libera. Si la acción terminó y Cero no pudo
formar la respuesta (un NaN, un JSON demasiado hondo, un estado fuera de 200 a 599, también el de un
`Rechazo`) o la respuesta pasa de 1 MiB, la clave queda usada y la repetición da 409. `Set-Cookie` no se guarda. Las rutas de `.Aviso()` no pasan por
`.Idempotente()`: lo decide la ruta resuelta, así que un `PATCH` en el mismo camino que un aviso sí
pasa por `.Idempotente()` y por el tope de cuerpo de siempre.

**La identidad es `Authorization`.** C# todavía no tiene sesiones, así que no hay cookie de sesión ni
principal que sumar, y las demás cookies no cuentan: una cookie de un balanceador que cambia entre
un intento y su reintento no los vuelve dos cobros. Cuando lleguen las sesiones, la identidad será
`Authorization`, el valor de la cookie de sesión y el principal autenticado.

`IAlmacenIdempotente` tiene cuatro operaciones y una propiedad:

| Qué | Hace |
|---|---|
| `Reservar(clave, huella)` | insertar si no existe, en una sola operación (`SET NX` en Redis). Devuelve `Reserva.Hecha` con una ficha, `Reserva.Ocupada` con lo guardado o `Reserva.Llena` |
| `Guardar(clave, ficha, guardada, retencion)` | guarda la respuesta, o la marca de usada, solo si la reserva sigue siendo la de esa ficha |
| `Liberar(clave, ficha)` | borra la reserva, solo si sigue siendo la de esa ficha |
| `Renovar(clave, ficha)` | alarga la marca «en curso» de un almacén compartido, solo si sigue en curso y es la de esa ficha: puede llegar a la vez que `Guardar` y no debe acortar lo guardado |
| `Concesion` | lo que dura la marca en un almacén compartido; `null` en uno del proceso, donde no caduca |

Con la ficha, una acción que termina tarde no borra ni pisa la reserva de otra petición. Si el almacén
falla al reservar, la respuesta es 503 sin ejecutar la acción; si falla al guardar, la respuesta de
la acción llega igual y el fallo se anota en el log.

`pagos.py` da 31 vectores y 2 no aplican contra `Conforme`: `PAG-023` con cookies partidas y
`PAG-024` con el 403 de CSRF usan `/pagos/protegido`, que necesita sesiones y CSRF.

## Pruebas, banco y ataques

Las pruebas son un programa de consola con un ejecutor propio de unas 30 líneas: cada método público y
estático del espacio de nombres `Casos` es una prueba, y su nombre empieza por el requisito que
comprueba, como `Http_016_content_length_y_transfer_encoding`. Todas escuchan en `127.0.0.1`.

```bash
cd csharp
dotnet build -c Release
dotnet Pruebas/bin/Release/net10.0/Pruebas.dll           # todas
dotnet Pruebas/bin/Release/net10.0/Pruebas.dll Http_02  # las que contienen ese texto
```

El banco y los ataques, con el servidor de conformidad:

```bash
dotnet Conforme/bin/Release/net10.0/Conforme.dll 8777 &
python3 ../spec/banco/correr.py 127.0.0.1 8777
python3 ../spec/banco/pagos.py 127.0.0.1 8777
python3 ../spec/banco/ataques.py --solo-http1 dotnet Conforme/bin/Release/net10.0/Conforme.dll
```

Los ataques tardan unos 7 s en un Mac con M1 Pro, arranque de .NET incluido.

El proyecto apunta a `net10.0` y lleva `RollForward=Major`, así que corre también sobre un runtime
más nuevo si el 10 no está instalado. Compila con los avisos como errores.

## Cómo se cuentan los requisitos

La misma cuenta que hace `./cero verificar`: los identificadores distintos que aparecen en las
pruebas, con el guion bajo leído como guion.

```bash
grep -rhoiE '(HTTP|OBS|RUT|SEG|SES|H2|PAG)[-_][0-9]{3}' --include='*.cs' Pruebas | tr a-z_ A-Z- | sort -u | wc -l
```

Da 87: los 33 de pagos, los 32 de HTTP/1.1, `RUT-001` a `RUT-013`, y `RUT-017`, `RUT-019` a `RUT-021` y `RUT-023` a
`RUT-026`, que la forma corta de la API necesitaba para devolver JSON, 204, 302 y 500, y `RUT-038`.

**Un camino sin barra inicial o con barras dobles es 400 (`RUT-038`).** `Responder` lo comprueba
antes de buscar la ruta, así que `//admin` no llega a la acción de `/admin` ni esquiva la que mira
el camino; en *absolute-form* se mira el camino que queda tras la autoridad. `OPTIONS *` sigue
valiendo y la consulta no cuenta: `/x?a=//b` es 200.

## Lo que falta

- HTTP/2, y con él los ocho ataques de HTTP/2 Bomb y h2spec.
- Sesiones, seguridad transversal y observabilidad (`SES`, `SEG`, `OBS`).
- Del ruteo: conversión de variables a tipos (`RUT-014` a `RUT-016`), cabeceras vinculadas
  (`RUT-018`), descargas con nombre (`RUT-022`), manejadores de error, middleware y manejador por
  defecto (`RUT-027` a `RUT-031`) y el contenedor de dependencias.
- TLS, y un paquete en NuGet.
