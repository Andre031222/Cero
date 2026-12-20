# Cero en C#

Séptima implementación del contrato de [`spec/`](../spec), en C# sobre .NET 10. Como las otras, se
escribe contra los requisitos numerados y no traduciendo el código de otro lenguaje, y la juzgan los
mismos vectores: bytes sobre un socket que no saben en qué lenguaje está escrito quien responde.

**Estado: en marcha.** HTTP/1.1, ruteo, pagos, sesiones, CSRF, límite de peticiones, cabeceras de seguridad, CORS y saneado. **27 de 27
vectores del banco**, **14 de 14 en los ataques de HTTP/1.1** (los nueve de HTTP/2 no aplican
todavía), **34 de los 34 de pagos**, **3 de 3 en `limite.py`**, **6 de 6 en `cabeceras.py`**, **6 de 6 en `cors.py`** y **125 requisitos citados** por 189
pruebas.

| Hito | Qué cubre | Estado |
|---|---|---|
| 1 | HTTP/1.1, ruteo, petición, respuesta y JSON | 27 de 27 · 14 de 14 · `HTTP-001`–`HTTP-033`, `RUT-001`–`RUT-013`, `RUT-017`, `RUT-019`–`RUT-021`, `RUT-023`–`RUT-026`, `RUT-038` |
| 2 | Sesiones | `SES-001`–`SES-010` y `SES-012`, con 50 000 pasos al azar contra un modelo |
| 3 | Seguridad transversal | Cabeceras (`SEG-001`–`SEG-007`), CORS (`SEG-008`–`SEG-014`), CSRF (`SEG-015`–`SEG-019`), límite (`SEG-020`–`SEG-022`) y saneado (`SEG-023`–`SEG-026`); falta validación |
| 4 | Observabilidad | por hacer |
| 5 | Manejo de fallos y el resto del ruteo | por hacer; los medios ya están |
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
128 no caben, lo baja y lo dice por la salida de errores. Así, con `ulimit -n 256`, atiende 112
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
| Almacén de claves | en memoria, 100 000 claves y 256 MiB contando clave, huella, cabeceras y cuerpo, y 64 KiB por cada clave en curso, unos 4000 cobros a la vez; lleno, 503 con `Retry-After` antes de la acción | `.Idempotente(almacen)` con un `IAlmacenIdempotente` |
| Retención | 24 h desde que terminó la acción | fijo |
| Marca «en curso» | en memoria, vive hasta que la acción termina; en un almacén compartido, la renueva Cero cada media `Concesion` | la `Concesion` del almacén |

La firma se comprueba con `HMACSHA256` y `CryptographicOperations.FixedTimeEquals` sobre los octetos
del hexadecimal, sin paquetes. Un aviso repetido dentro de la tolerancia se responde 200 sin
ejecutar la acción; uno que llega mientras el primero sigue en curso, 409; uno cuya acción falló no
cuenta como visto. Lo visto y lo que está en curso viven en un solo mapa: marcar un aviso como en
curso es un único insertar si no existe, así que dos copias a la vez no corren la acción dos veces.
Un JSON con claves repetidas es 400, como en `Peticion.Json()`. La tolerancia es de 1 s como mínimo.

**Si la acción empezó, la clave se gastó.** Lo que respondió se guarda con su estado, su cuerpo y sus
cabeceras menos `Set-Cookie`, y se repite: también un `Rechazo(402)`, una redirección, un 5xx devuelto
o lanzado y el 500 que sale cuando Cero no puede formar la respuesta (un NaN, un estado fuera de 200 a
599). La acción no vuelve a correr con esa clave. Una respuesta de más de 64 KiB, cabeceras incluidas,
se entrega sin guardarla y la repetición da 409. Las rutas de `.Aviso()` no pasan por
`.Idempotente()`: lo decide la ruta resuelta, así que un `PATCH` en el mismo camino que un aviso sí
pasa por `.Idempotente()` y por el tope de cuerpo de siempre.

**La identidad es `Authorization` y la cookie de sesión.** Las demás cookies no cuentan: la de un
balanceador que cambia entre un intento y su reintento no los vuelve dos cobros.

`IAlmacenIdempotente` tiene tres operaciones y una propiedad:

| Qué | Hace |
|---|---|
| `Reservar(clave, huella)` | insertar si no existe, en una sola operación (`SET NX` en Redis). Devuelve `Reserva.Hecha` con una ficha, `Reserva.Ocupada` con lo guardado o `Reserva.Llena` |
| `Guardar(clave, ficha, guardada, retencion)` | guarda la respuesta, o la marca de usada, solo si la reserva sigue siendo la de esa ficha |
| `Renovar(clave, ficha)` | alarga la marca «en curso» de un almacén compartido, solo si sigue en curso y es la de esa ficha: puede llegar a la vez que `Guardar` y no debe acortar lo guardado |
| `Concesion` | lo que dura la marca en un almacén compartido; `null` en uno del proceso, donde no caduca |

Con la ficha, una acción que termina tarde no pisa la reserva de otra petición. Si el almacén
falla al reservar, la respuesta es 503 sin ejecutar la acción; si falla al guardar, la respuesta de
la acción llega igual y el fallo se anota en el log.

`pagos.py` da 34 de 34 contra `Conforme`.

## Sesiones y CSRF

```csharp
new Servidor()
    .Csrf("/api/publica")
    .Get("/token", p => p.TokenCsrf())
    .Post("/entrar", p =>
    {
        var s = p.Sesion();
        s.Rotar();
        s.Poner("usuario", "ana");
        return "dentro";
    })
    .Get("/quien", p => p.Sesion().Leer("usuario"))
    .Escuchar();
```

- `Sesion()` da la que trae la cookie o una nueva. Una nueva en la que no se escribe nada no se guarda
  ni manda cookie.
- Se guarda una vez, al final. Si la acción acaba en 5xx no se guarda nada, tampoco la rotación.
  `Invalidar()` borra en el acto.
- **Llama a `Rotar()` al iniciar sesión**, para que una cookie plantada antes del login no sirva después.
  Rotar también descarta el token CSRF.
- En memoria caben 100 000 sesiones de 30 minutos de inactividad; `new SesionesEnMemoria(plazo, maximo)`
  lo cambia y `.Sesiones(almacen)` acepta uno compartido con `IAlmacenSesiones`. Cambiar una sesión
  borrada no debe revivirla.
- Con `.Csrf(...)`, escribir sin el token de la sesión es un 403. Va en `X-CSRF-Token` o en el campo
  `_csrf` de un formulario. Las exenciones casan por segmentos enteros.
- La cookie no lleva `Secure`, porque el servidor no habla TLS: detrás de un proxy con TLS, un medio puede
  poner `p.Segura = true`.
- `.Usar(async (p, siguiente) => …)` envuelve toda petición, también los 404.
- `SES-011` y `SES-013` no aplican: el primero no se ve desde fuera y no hay tabla que nombrar.

## Límite de peticiones

- `.Limite(cupo, ventana)` activa una ventana fija por cliente (`SEG-020`–`SEG-022`). Un cupo o una
  ventana de 0 o negativo lanzan `ArgumentOutOfRangeException`.
- Se evalúa antes que `OPTIONS *`, el camino mal formado, la sesión, los medios, el ruteo y CSRF:
  al agotar el cupo responde 429 (`demasiadas peticiones`) sin abrir sesión ni ejecutar la acción.
- Toda respuesta lleva `X-RateLimit-Limit` y `X-RateLimit-Remaining`, sin pisar las que ya traiga; el
  429 añade `Retry-After` en segundos (al menos 1).
- La clave sale solo de la IP del cliente: una IPv4 mapeada en IPv6 (`::ffff:10.0.0.1`) se agrupa
  con su IPv4, y cualquier otra IPv6 con su `/64` en forma canónica. Cambiar de ruta no da cupo.
- La tabla guarda hasta 100 000 clientes en orden de llegada; cada petición saca primero los
  vencidos y, si hace falta sitio, echa al más viejo.
- El servidor de conformidad activa `.Limite(n, TimeSpan.FromMinutes(1))` cuando existe
  `CERO_CUPO=n`, y pasa `spec/banco/limite.py` (3 de 3).

## Cabeceras de seguridad

- Por defecto, toda respuesta (incluidos 404, 405, 429, 500, 503 y los rechazos del parser) lleva
  `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`,
  `Referrer-Policy: strict-origin-when-cross-origin` y
  `Permissions-Policy: camera=(), microphone=(), geolocation=()` (`SEG-001`–`SEG-004`).
- Sin TLS (`peticion.Segura == false`) no se envía `Strict-Transport-Security` (`SEG-005`), y sin
  declarar una política no se inventa `Content-Security-Policy` (`SEG-006`).
- `.Cabeceras(new CabecerasSeguridad(Enmarcado: ..., Csp: ..., Hsts: ...))` permite cambiar el
  enmarcado, la CSP o HSTS sin tocar el resto (`SEG-007`). Si la acción pone una cabecera, gana la
  suya sin duplicarse. Pasa `spec/banco/cabeceras.py` (6 de 6).

## CORS

- `.Cors(new Cors(origenes, credenciales, metodos, cabeceras, maxAge))` responde
  `Access-Control-Allow-Origin` y `Vary: Origin` (combinado si ya existe `Vary`), deja pasar la
  petición simple ajena sin permiso, rechaza el preflight ajeno o no admitido con 403 y atiende el
  admitido con 204 (`SEG-008`–`SEG-014`).
- El comodín `*` con `credenciales: true` lanza `ArgumentException`.
- El servidor de conformidad activa CORS cuando existe `CERO_CORS=https://app.pe` y pasa
  `spec/banco/cors.py` (6 de 6).

## Saneado

- `Saneado.Html(entrada)` aplica lista blanca de etiquetas y atributos, bloquea `javascript:` y
  otros esquemas peligrosos (tras decodificar entidades), descarta el contenido de `script`, `style`,
  `iframe` y similares, limita la profundidad a 100 y equilibra las etiquetas (`SEG-023`–`SEG-024`).
- `Saneado.Texto(entrada)` quita toda etiqueta sin dejar contenido de `script` (`SEG-025`).
- `Saneado.Nombre(entrada)` quita rutas y separadores de Unix y Windows, evita nombres vacíos y
  protege los reservados de Windows (`SEG-026`).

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
python3 ../spec/banco/limite.py dotnet Conforme/bin/Release/net10.0/Conforme.dll
python3 ../spec/banco/cabeceras.py dotnet Conforme/bin/Release/net10.0/Conforme.dll
python3 ../spec/banco/cors.py dotnet Conforme/bin/Release/net10.0/Conforme.dll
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

Da 125: `HTTP-001`–`HTTP-033`, `RUT-001`–`RUT-013`, `RUT-017`, `RUT-019`–`RUT-021`, `RUT-023`–`RUT-026`,
`RUT-038`, `SES-001`–`SES-010`, `SES-012`, `SEG-001`–`SEG-026` y `PAG-001`–`PAG-033`.

**Un camino sin barra inicial o con barras dobles es 400 (`RUT-038`).** `Responder` lo comprueba
antes de buscar la ruta, así que `//admin` no llega a la acción de `/admin` ni esquiva la que mira
el camino; en *absolute-form* se mira el camino que queda tras la autoridad. `OPTIONS *` sigue
valiendo y la consulta no cuenta: `/x?a=//b` es 200.

## Lo que falta

- HTTP/2, y con él los ocho ataques de HTTP/2 Bomb y h2spec.
- El resto de la seguridad transversal y la observabilidad (`SEG`, `OBS`).
- Del ruteo: conversión de variables a tipos (`RUT-014` a `RUT-016`), cabeceras vinculadas
  (`RUT-018`), descargas con nombre (`RUT-022`), manejadores de error y manejador por
  defecto (`RUT-027` a `RUT-031`) y el contenedor de dependencias.
- TLS, y un paquete en NuGet.
