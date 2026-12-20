# Cero en TypeScript

Octava implementación del contrato de [`spec/`](../spec), escrita contra los requisitos numerados y
no traduciendo el código de otro lenguaje. Corre en Node 26, que ejecuta los `.ts` quitando los
tipos: no hay `tsc`, ni paso de compilación, ni un solo paquete de npm, tampoco de desarrollo.

**Estado: en marcha.** HTTP/1.1, ruteo, pagos, sesiones, CSRF, límite de peticiones, cabeceras de seguridad, CORS y saneado. Pasa los 27 vectores del banco, los 14
ataques de HTTP/1.1, los 34 de pagos, los 3 de `limite.py`, los 6 de `cabeceras.py` y los 6 de `cors.py`, y sus pruebas citan 124 requisitos. Todavía no habla HTTP/2.

| Hito | Qué cubre | Estado |
|---|---|---|
| 1 | HTTP/1.1, ruteo, petición y respuesta, JSON | 27 de 27 vectores · 14 de 14 ataques de HTTP/1.1 · 54 requisitos citados |
| 2 | Sesiones y CSRF | `SES-001`–`SES-010`, `SES-012`, `SEG-015`–`SEG-019`, con 50 000 pasos al azar contra un modelo |
| 3 | Límite de peticiones | `SEG-020`–`SEG-022`, con 20 000 pasos al azar contra un modelo y 3 de 3 en `limite.py` |
| 4 | Cabeceras de seguridad | `SEG-001`–`SEG-007`, con 2000 pasos al azar y 6 de 6 en `cabeceras.py` |
| 5 | CORS | `SEG-008`–`SEG-014`, con 6 de 6 en `cors.py` |
| 6 | Saneado | `SEG-023`–`SEG-026` |

## Cómo se usa

```ts
import { json, servidor } from "cero"

servidor()
  .get("/", () => ({ hola: "mundo" }))
  .get("/saludo/{nombre}", (p) => ({ saludo: `hola, ${p.variable("nombre")}` }))
  .post("/eco", (p) => json(p.json()))
  .escuchar()
```

Lo que devuelve una acción decide la respuesta: una `Respuesta` sale tal cual, una cadena como
`text/plain`, unos octetos (`Buffer` o `Uint8Array`) como `application/octet-stream`, `undefined`
o `null` como 204 y cualquier otro valor, objeto o lista, como JSON. Una acción puede ser `async`.
`p.json()` responde 400 por su cuenta si el cuerpo no es JSON, sin `try` en la aplicación, y un
`Rechazo` con otro estado conserva ese estado y su mensaje.

Para otro estado o para un valor que por sí solo no sería JSON, como una cadena o `null`, están
`json(valor, estado)`, `texto(contenido, estado)` y `redirigir(destino, estado)`, como en PHP. Por
eso el eco es `json(p.json())`: devuelve `"hola"` como `"hola"` y `null` como `null`, no como
texto ni como 204. `.con(nombre, valor)` añade una cabecera; con `Content-Type` o `Date` reemplaza
la que hubiera en vez de repetirla.

Cualquier otra excepción da 500 con `error interno en <verbo> <camino>`. Su mensaje no sale del
proceso ni se anota: `servidor.avisar` recibe solo el verbo, el patrón y la clase del error
(`cero: GET /f/{x} falló: TypeError`), lo mismo que anotan PHP y Go, y por omisión lo escribe en
stderr. El camino no se anota, porque puede llevar datos personales.

`escuchar()` atiende en `127.0.0.1`, en el puerto de la variable `PUERTO` o en el 8080, y devuelve
una promesa con el puerto; un `PUERTO` que no son solo dígitos, de 1 a 65535, lanza un `RangeError` que
lo nombra, también vacío (`HTTP-031`).
`escuchar(puerto)` usa otro, y con `.direccion("0.0.0.0")` atiende en todas las interfaces. No
hace falta `await`: si el puerto está ocupado, lo escribe en stderr y deja `process.exitCode` en 1,
así que el proceso termina con error aunque nadie espere la promesa.

`servidor` es lo único que hace falta traer: las rutas se encadenan sobre él con `get`, `post`,
`put`, `delete` y `patch`, sin un enrutador aparte. Lo demás del servidor es privado; lo público
son esas rutas, `direccion`, `escuchar`, `cerrar`, `avisar` y `responder(peticion)`, que contesta
sin socket y es como se prueba el ruteo. Un patrón mal escrito, como `/saludo/{nombre` sin cerrar, falla en `get()`, antes de
escuchar. Los plazos y topes se pasan en milisegundos a `servidor({ ... })`:

| Ajuste | Por omisión | Qué limita |
|---|---|---|
| `plazoCabecera` | 10 000 | la línea de petición y las cabeceras, enteras |
| `plazoCuerpo` | 60 000 | el cuerpo entero |
| `espera` | 30 000 | cada lectura, y cada MiB de la respuesta, o lo que le falte (`HTTP-030`) |
| `inactividad` | 10 000 | una conexión keep-alive sin la siguiente petición |
| `limiteCuerpo` | 10 MiB | el cuerpo, declarado o por trozos (`HTTP-026`) |
| `maximoConexiones` | 256 | las conexiones abiertas; la siguiente recibe 503 |
| `plazoAccion` | 30 000 | lo que tarda una acción en responder |
| `apagado` | 10 000 | lo que espera `SIGTERM` a que acaben las peticiones en curso (`HTTP-032`) |

Un valor de 0, negativo, `NaN` o infinito lanza `RangeError` al construir el servidor (`HTTP-025`).

Una acción que pasa de `plazoAccion` pierde su conexión sin respuesta y el cupo queda libre; la
promesa no se puede cancelar, y si termina después, su respuesta ya no va a ninguna parte. Es lo
que hace `handlerTimeoutMillis` en Java, que también cierra el socket. El contrato todavía no tiene
requisito para esto, y por eso ninguna prueba cita un número.

## Instalar

El código fuente es `.ts`, y lo que se ejecuta es `.js`: `node empaquetar.ts` pasa cada archivo de
`cero/` por `stripTypeScriptTypes`, de `node:module`, y deja en `dist/` el `.js` y, al lado, el
mismo `.ts` con las importaciones apuntando a `.js`. No usa nada fuera de Node, y `npm pack` lo
corre solo (`prepack`). `package.json` exporta `dist/indice.js` para Node y `dist/indice.ts` como
tipos (`exports.types`), así que el editor y `tsc` de quien lo instala ven los tipos de Cero sin
`.d.ts` generados. Como `tsc` comprueba esos `.ts` con las opciones del proyecto que los usa, Cero
compila limpio también con las más estrictas (`noUncheckedIndexedAccess`,
`exactOptionalPropertyTypes`, `noPropertyAccessFromIndexSignature`). `conforme.ts`, el servidor
del banco, está fuera de `cero/` y no se empaqueta.

**La instalación en una línea es un tarball**, porque npm no sabe instalar una subcarpeta de un
repositorio de git y el paquete vive en `typescript/`. Con el `.tgz` que deja `npm pack` subido a
una versión de GitHub, sería:

```bash
npm install https://github.com/Andre031222/Cero/releases/download/<versión>/cero-0.9.0.tgz
```

Comprobado con el `.tgz` en local (`npm pack` y `npm install ./cero-0.9.0.tgz` en un proyecto
vacío: 15 archivos, 18,0 kB empaquetado y 63,0 kB instalado; responde `{"hola":"mundo"}` y `tsc`
encuentra los tipos). La URL no existe hasta que el autor publique esa versión.

**Sin tarball**, se trae la carpeta, se empaqueta y se enlaza:

```bash
git clone --depth 1 --filter=blob:none --sparse https://github.com/Andre031222/Cero
git -C Cero sparse-checkout set typescript
node Cero/typescript/empaquetar.ts
npm install ./Cero/typescript
```

`npm install github:Andre031222/Cero` no funciona por lo de la subcarpeta. Y no se podía instalar el
`.ts` tal cual: Node no quita los tipos de un archivo dentro de `node_modules`
(`ERR_UNSUPPORTED_NODE_MODULES_TYPE_STRIPPING`), comprobado con Node 26.13. Por eso `dist/`.

## Diseño

**Un servidor propio sobre `node:net`.** Ni `node:http` ni su parser: el contrato es justo lo que
ese parser decide por su cuenta, y usarlo sería pasar el banco con el trabajo de otro. `lector.ts`
guarda lo que llega del socket y lo entrega por líneas o por octetos contados, con dos relojes: un
límite para la fase entera (cabeceras o cuerpo) y una espera máxima por lectura. Si lo pendiente
pasa de 64 KiB, el socket se pausa hasta que se consuma, así que un cliente rápido no llena la
memoria.

**Un solo hilo y `async`.** Cada conexión es una función `async` que lee una petición, la responde
y espera la siguiente. Es el modelo de Node, no un hilo por conexión como Rust, C++ y Python. La
consecuencia es la contraria a la de esos tres: mil conexiones ociosas cuestan poco, pero una acción
que bloquea la CPU detiene a todas. Lo que tarde tiene que ser `await`.

**Ante cada ambigüedad, rechazar y cerrar.** 400, 501 o 505 con `Connection: close`; después se
cierra la escritura, se descarta lo que siga llegando durante un segundo como mucho y se destruye
el socket, para que la respuesta no se pierda con un RST. La cabecera y el cuerpo de la respuesta se
escriben por separado, sin copiar el cuerpo, en porciones de 64 KiB, y cada una, también la última, espera a que
Node la entregue al sistema: sin eso, cerrar cortaba la cola de la respuesta a quien lee despacio. Si en una
`espera` no sale 1 MiB, o lo que falte, se corta la conexión (`HTTP-030`): con un plazo por porción,
quien leía 64 KiB cada poco sostenía la respuesta durante horas.

**Las cabeceras de respuesta se comprueban antes de salir.** El nombre tiene que ser un *token* y el
valor no puede llevar controles (salvo el tabulador) ni caracteres por encima de `\xff`: la cabeza
se codifica en latin1, que se queda con el octeto bajo, y `U+010D U+010A` se convertían en CR LF.
`redirigir` codifica con `%` todo lo que no sea ASCII visible. Tampoco se envía un estado fuera de
200–599 (un 1xx no puede ser la respuesta final), ni unas cabeceras que no sean una lista de pares
de cadenas, ni un cuerpo que no sean octetos. Cualquiera de estos fallos da 500.

**El cuerpo ocupa lo que llega, no lo que se anuncia (`HTTP-027`).** Un `Content-Length` o un
tamaño de trozo dentro del tope no reserva nada: los octetos se copian a un solo búfer que empieza
en 4 KiB, o en lo anunciado si es menos, y dobla su tamaño cuando lo que ya llegó no cabe, sin pasar
nunca del anunciado ni del tope. Ocupa como mucho el doble de lo recibido. Lo pendiente del socket
se recorre con un índice, sin un búfer nuevo por cada trozo, y los trozos que ya están en memoria se
leen sin `await`: con 2 MiB en trozos de un octeto el banco ve crecer la memoria unos 9 MiB, y con
una promesa por trozo crecía más de 40, casi todo la generación joven del recolector.

**Un cuerpo por trozos tiene dos topes.** Los datos, `limiteCuerpo`; y lo que ocupa en el cable
—tamaños, extensiones, saltos de línea y datos—, el doble. Pasado cualquiera de los dos, 413. Sin
el segundo, un millón de trozos de un octeto ocupaba 6 MB en el cable y mucha más memoria en el
servidor. Un `Content-Length` o un tamaño de trozo que no cabe en el tope, por largo que sea el
número, es 413; los ceros a la izquierda valen.

**Las cabeceras de la petición tienen tres topes.** 8 KiB por línea, 100 líneas y 64 KiB entre
todas; pasado cualquiera, 431. El contrato todavía no fija el tercero, y sin él una petición podía
llegar a 800 KB de cabeceras. Los trailers de un cuerpo por trozos se validan como las cabeceras
(un octeto nulo o un nombre que no es *token* es 400) y después se descartan. Un `Host` con
espacios es 400, y en *absolute-form* la autoridad acaba en `/`, `?` o `#`, así que
`http://x?a=1` conserva su consulta.

**Un camino sin barra inicial o con barras dobles es 400 (`RUT-038`).** `new Peticion` lo
rechaza antes de buscar la ruta, así que `//admin` no llega a la acción de `/admin` ni esquiva la
que mira el camino; en *absolute-form* se mira el camino que queda tras la autoridad. `OPTIONS *` sigue valiendo y la
consulta no cuenta: `/x?a=//b` es 200.

**HTTP/1.0 con `Transfer-Encoding` se cierra al responder,** aunque pida `keep-alive`: en 1.0 ese
encuadre no existe, y seguir leyendo por la misma conexión sería fiarse de él (`HTTP-029`,
RFC 9112 §6.1).

**Una promesa rechazada que nadie espera no tumba el proceso.** En Node sí lo tumba por omisión, y
`CONTRIBUIR.md` dice que un fallo del código de la aplicación nunca lo hace. `escuchar` instala una
vez un `unhandledRejection` que escribe en `servidor.avisar` una línea con la clase del error, no
su mensaje, y sigue atendiendo. Una
excepción lanzada fuera de toda promesa —en un `setTimeout`, por ejemplo— sí lo tumba: después de
eso Node no garantiza que el proceso esté sano.

**`SIGTERM` no corta peticiones a medias (`HTTP-032`).** `escuchar` instala una vez la señal: se
aceptan las conexiones que ya esperaban en la cola del sistema (Node toma una por vuelta, y cerrar
antes las cortaba; como mucho 511, lo que cabe en la cola), se deja de aceptar, a los 50 ms se cierran las conexiones ociosas (lo que tardaría en leerse una petición que llegó junto a
la señal), las que ya mandaron algo terminan con
`Connection: close`, y el proceso sale con 0 cuando acaban o cuando vence `apagado`. Vale para
todos los servidores del proceso. `cerrar()` sigue cortando en el acto.

**La comprobación de comentarios conoce `.ts`.** `herramientas/comentarios.py` sigue las plantillas
entre acentos graves y, dentro, cada `${…}` como código, con sus propias cadenas, plantillas y
comentarios. Distingue una expresión regular literal de una división por lo que la precede: tras
un operador, `(`, `,`, `=`, `return` y parecidos, `/` abre una expresión regular. Una palabra
clave detrás de un punto es una propiedad (`o.delete / 2`), `++` y `--` cierran un operando, y el
`)` que cierra la condición de un `if`, `while`, `for` o `with` deja empezar una expresión regular.

## Pagos

`servidor().aviso(camino, secreto, accion)` declara una ruta `POST` de avisos firmados y
`.idempotente()` enciende `Idempotency-Key` en todo el servidor, como pide
[`spec/pagos.md`](../spec/pagos.md). Están en `cero/pagos.ts` y solo usan `node:crypto`
(`createHmac`, `createHash` y `timingSafeEqual`).

```ts
servidor()
  .idempotente()
  .aviso("/pagos/aviso", process.env["SECRETO_PAGOS"] ?? "", (p) => ({ visto: p.json() }))
  .post("/pagos/cobro", (p) => cobrar(p.json()))
  .escuchar()
```

`aviso` acepta un cuarto argumento, `{ cabecera, tolerancia, tope }`: el nombre de la cabecera de
firma (un token; `Firma` por omisión), la tolerancia en segundos (300) y el tope del cuerpo (1 MiB).
El tope es de la ruta resuelta, verbo y patrón, y se aplica antes de leer el cuerpo, así que un
`Content-Length` mayor es 413 sin esperar los datos. Esa ruta no pasa por `idempotente()`; un
`PATCH` en el mismo patrón sí, con el tope de siempre. Un aviso en curso se apunta en un solo mapa
con su vencimiento, `t` más la tolerancia: el duplicado recibe 409 mientras corre, y la marca se
borra si la acción no da 2xx.

`idempotente()` usa `Memoria` (100 000 claves, 256 MiB, 24 h; cada clave en curso aparta
64 KiB en la cuenta, sin reservar memoria, y caben unas 4000 a la vez). `idempotente(almacen)` toma cualquier objeto con
la interfaz `Almacen`:

| Método | Qué hace |
|---|---|
| `reservar(clave, huella)` | inserta «en curso» solo si la clave no existe, en una operación atómica; devuelve `{ ficha }`, lo que ya había, o `"lleno"` |
| `guardar(clave, ficha, huella, respuesta)` | guarda solo si la entrada sigue siendo la reserva de esa `ficha` |
| `arriendo` y `renovar(clave, ficha)` | opcionales, para un almacén compartido: la marca caduca a los `arriendo` ms y Cero la renueva cada medio arriendo mientras la acción corre |

Cada método puede devolver el valor o una promesa. Node atiende todo en un solo hilo, pero una
acción asíncrona deja pasar a otra petición en cada `await`: `Memoria` reserva sin esperar nada, y
la segunda petición con la misma clave ve «en curso» y recibe 409. En `Memoria` la marca no caduca
mientras la acción corre, aunque pase el plazo de la acción y Cero corte la conexión: el reintento
que llega entonces recibe 409, no un segundo cobro. Una caída se la lleva con la memoria.

Si la acción empezó, la clave se gastó: lo que respondió se guarda y se repite con cualquier estado,
también un `Rechazo`, una excepción o un valor que no se puede convertir en respuesta (un ciclo, un
estado imposible), que son un 500. Lo guardado comparte los octetos del cuerpo enviado, sin copiarlos,
y lleva todas las cabeceras menos `Set-Cookie`. Una respuesta de más de 64 KiB, cabeceras incluidas,
se entrega y se anota, pero no se guarda: repetir la clave da 409. Si el almacén falla antes de la
acción, 503; si falla después, la respuesta sale igual y queda anotado. La identidad es la cabecera
`Authorization`, que tiene que llegar una sola vez, y la cookie de sesión; las demás no cuentan.
Todavía no tiene limitador: un cliente anónimo que manda claves nuevas sin parar
llena el almacén y los demás reciben 503 hasta que vencen.

`python3 ../spec/banco/pagos.py` da 34 de 34 contra `conforme.ts`.

## Sesiones y CSRF

```ts
servidor()
  .csrf("/api/publica")
  .get("/token", (p) => p.sesion().tokenCsrf())
  .post("/entrar", (p) => {
    const s = p.sesion()
    s.rotar()
    s.poner("usuario", "ana")
    return "dentro"
  })
  .get("/quien", (p) => p.sesion().leer("usuario") ?? "nadie")
```

- `sesion()` da la que trae la cookie o una nueva. Una nueva en la que no se escribe nada no se guarda ni
  manda cookie.
- Se guarda una vez, al final. Si la acción acaba en 5xx no se guarda nada; `invalidar()` sí vale siempre.
- **Llama a `rotar()` al iniciar sesión**, para que una cookie plantada antes del login no sirva después.
  Rotar también descarta el token CSRF.
- En memoria caben 100 000 sesiones de 30 minutos de inactividad; `new Sesiones({ inactividad, maximo })`
  lo cambia, y `.sesiones(almacen)` acepta otro que cumpla `AlmacenSesiones`, también asíncrono. Cambiar
  una sesión borrada no debe revivirla.
- Con `.csrf(...)`, escribir sin el token de la sesión es un 403. Va en `X-CSRF-Token` o en el campo
  `_csrf` de un formulario. Las exenciones casan por segmentos enteros.
- La cookie no lleva `Secure`, porque el servidor no habla TLS: detrás de un proxy con TLS, un medio puede
  poner `p.segura = true`.
- `.usar((p, siguiente) => …)` envuelve toda petición, también los 404.
- `SES-011` y `SES-013` no aplican: el primero no se ve desde fuera y no hay tabla que nombrar.

## Límite de peticiones

- `.limite(cupo, ventanaMs)` activa una ventana fija por cliente (`SEG-020`–`SEG-022`). Un cupo o una
  ventana de 0 o negativo lanzan `RangeError`.
- Se evalúa antes que `OPTIONS *`, el camino mal formado, la sesión, los medios, el ruteo y CSRF:
  al agotar el cupo responde 429 (`demasiadas peticiones`) sin abrir sesión ni ejecutar la acción.
- Toda respuesta lleva `X-RateLimit-Limit` y `X-RateLimit-Remaining`, sin mutar la respuesta ni
  pisar las que ya traiga; el 429 añade `Retry-After` en segundos (al menos 1).
- La clave sale solo de la IP del cliente: una IPv4 mapeada en IPv6 (`::ffff:10.0.0.1`) se agrupa
  con su IPv4, y cualquier otra IPv6 con su `/64` en forma canónica. Cambiar de ruta no da cupo.
- La tabla guarda hasta 100 000 clientes en un `Map` por orden de llegada; cada petición saca
  primero los vencidos y, si hace falta sitio, echa al más viejo.
- El servidor de conformidad activa `.limite(n, 60_000)` cuando existe `CERO_CUPO=n`, y pasa
  `spec/banco/limite.py` (3 de 3).

## Cabeceras de seguridad

- Por defecto, toda respuesta (incluidos 404, 405, 429, 500, 503 y los rechazos del parser) lleva
  `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`,
  `Referrer-Policy: strict-origin-when-cross-origin` y
  `Permissions-Policy: camera=(), microphone=(), geolocation=()` (`SEG-001`–`SEG-004`).
- Sin TLS (`peticion.segura === false`) no se envía `Strict-Transport-Security` (`SEG-005`), y sin
  declarar una política no se inventa `Content-Security-Policy` (`SEG-006`).
- `.cabeceras({ enmarcado, csp, hsts })` permite cambiar cualquiera sin tocar el resto (`SEG-007`).
  Si la acción pone una cabecera, gana la suya sin duplicarse ni mutar la respuesta. Pasa
  `spec/banco/cabeceras.py` (6 de 6).

## CORS

- `.cors(origenes, { credenciales, metodos, cabeceras, maxAge })` responde
  `Access-Control-Allow-Origin` y `Vary: Origin` (combinado si ya existe `Vary`), deja pasar la
  petición simple ajena sin permiso, rechaza el preflight ajeno o no admitido con 403 y atiende el
  admitido con 204 (`SEG-008`–`SEG-014`).
- El comodín `*` con `credenciales: true` lanza `RangeError`.
- El servidor de conformidad activa CORS cuando existe `CERO_CORS=https://app.pe` y pasa
  `spec/banco/cors.py` (6 de 6).

## Saneado

- `sanearHtml(entrada)` aplica lista blanca de etiquetas y atributos, bloquea `javascript:` y
  otros esquemas peligrosos (tras decodificar entidades), descarta el contenido de `script`, `style`,
  `iframe` y similares, limita la profundidad a 100 y equilibra las etiquetas (`SEG-023`–`SEG-024`).
- `sanearTexto(entrada)` quita toda etiqueta sin dejar contenido de `script` (`SEG-025`).
- `sanearNombre(entrada)` quita rutas y separadores de Unix y Windows, evita nombres vacíos y
  protege los reservados de Windows (`SEG-026`).

## Pruebas

```bash
node --test "pruebas/*.test.ts"
python3 ../spec/banco/ataques.py --solo-http1 node conforme.ts
python3 ../spec/banco/limite.py node conforme.ts
python3 ../spec/banco/cabeceras.py node conforme.ts
python3 ../spec/banco/cors.py node conforme.ts
node conforme.ts 8777 & python3 ../spec/banco/correr.py 127.0.0.1 8777
python3 ../spec/banco/pagos.py 127.0.0.1 8777
```

`conforme.ts` es el servidor del banco: `/` y `/eco` como pide
[`spec/banco/LEEME.md`](../spec/banco/LEEME.md), más `/grande` y `/descarga` para cuando haya
HTTP/2, y las rutas de pagos `/pagos/aviso`, `/pagos/cobro` y `/pagos/cuenta`. Con un segundo argumento, el plazo en milisegundos, usa ese plazo de espera y el doble de
inactividad, y con 0 o un negativo sale con 2 sin escuchar. Sin argumentos llama a `escuchar()`,
que toma el puerto de `PUERTO`.

Los requisitos se cuentan en las pruebas, por el nombre de cada una:

```bash
grep -rhoiE '(HTTP|OBS|RUT|SEG|SES|H2|PAG)[-_][0-9]{3}' pruebas | tr a-z_ A-Z- | sort -u | wc -l
```

Da 124: `HTTP-001` a `HTTP-033`, `RUT-001` a `RUT-013`, `RUT-019` a `RUT-021`, `RUT-023` a
`RUT-026`, `RUT-038` y, en `pruebas/pagos.test.ts`, de `PAG-001` a `PAG-033`;
en `pruebas/sesiones.test.ts`, de `SES-001` a `SES-010`, `SES-012` y de `SEG-015` a `SEG-019`;
en `pruebas/limite.test.ts`, de `SEG-020` a `SEG-022`;
en `pruebas/cabeceras.test.ts`, de `SEG-001` a `SEG-007`;
en `pruebas/cors.test.ts`, de `SEG-008` a `SEG-014`;
en `pruebas/saneado.test.ts`, de `SEG-023` a `SEG-026`.

El tipado se comprueba con `tsc`, que no es parte del repositorio. Con `typescript` y
`@types/node` instalados en otra carpeta, y `strict`, `noUnusedLocals`, `noUnusedParameters`,
`noUncheckedIndexedAccess`, `exactOptionalPropertyTypes`, `noPropertyAccessFromIndexSignature`,
`noImplicitOverride`, `noImplicitReturns`, `erasableSyntaxOnly` y `allowImportingTsExtensions`,
`cero/`, `pruebas/`, `conforme.ts`, `empaquetar.ts` y el ejemplo dan cero errores con
TypeScript 7.0.2.

## Memoria

El mismo ejemplo de tres rutas, recién arrancado y sin peticiones, en tres formas. Tres arranques
de cada una, en macOS 27.2.1 sobre arm64 con Node 26.13.1:

| Aplicación | Cero | RSS en reposo |
|---|---|---|
| `app.js` | `dist/*.js` | **unos 44 MiB** (45 360, 45 040 y 45 264 KB) |
| `app.ts` | `dist/*.js` | unos 69 MiB (70 064, 70 624 y 70 432 KB) |
| `app.ts` | `cero/*.ts` | unos 77 MiB (80 384, 77 584 y 80 192 KB) |

```bash
PUERTO=24434 node app.js & P=$!; sleep 1.5; ps -o rss= -p $P; kill $P
```

`app.js` es `app.ts` sin anotaciones de tipo; el ejemplo no tiene ninguna, así que basta con
copiarlo. Casi todo es Node: en la misma máquina, un proceso que solo hace `setInterval` ocupa
unos 39 MiB como `.mjs` (39 984, 39 696 y 39 840 KB) y unos 63 MiB como `.ts` (64 784, 65 184 y
64 992 KB). Quitar los tipos al vuelo cuesta unos 25 MiB, y lo paga quien arranque un `.ts`, sea
suyo o de Cero; Cero añade unos 5 MiB.

**Bajo abuso**, con `conforme.ts` y el pico de RSS muestreado cada 50 ms, en la misma máquina,
una corrida de cada una:

| Abuso | Al arrancar | Pico |
|---|---|---|
| 1 conexión, 10 millones de trozos `1\r\na\r\n` | 79 584 KB | 89 664 KB, 413 |
| 4 conexiones, lo mismo | 78 288 KB | 109 584 KB, 413 |
| 100 clientes que piden `/descarga` (32 MiB) y no leen | 78 864 KB | 117 008 KB |

```bash
python3 ../benchmarks/memoria-abuso.py trozos 1 24700 node conforme.ts
python3 ../benchmarks/memoria-abuso.py trozos 4 24701 node conforme.ts
python3 ../benchmarks/memoria-abuso.py lentos 100 24702 node conforme.ts
```

## Lo que falta

Un requisito en `spec/` para el plazo de la acción. HTTP/2, el resto de la seguridad transversal, observabilidad y manejadores de error
(`RUT-027` a `RUT-031`), la conversión de variables a tipos (`RUT-014` a `RUT-018`) y el saneado de
nombres de descarga (`RUT-022`).
