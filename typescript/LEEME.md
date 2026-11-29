# Cero en TypeScript

Implementación del contrato de [`spec/`](../spec) en TypeScript, escrita contra los requisitos numerados
y no traduciendo el código de otro lenguaje. Corre en Node 26, que ejecuta los `.ts` quitando los
tipos: no hay `tsc`, ni paso de compilación, ni un solo paquete de npm, tampoco de desarrollo.

**Estado: hito 1, HTTP/1.1 y ruteo.** Pasa los 23 vectores del banco y los siete ataques de
HTTP/1.1, los cuatro de `HTTP-027` incluidos, y sus pruebas citan 47 requisitos. Todavía no habla
HTTP/2.

| Hito | Qué cubre | Estado |
|---|---|---|
| 1 | HTTP/1.1, ruteo, petición y respuesta, JSON | 23 de 23 vectores · 7 de 7 ataques de HTTP/1.1 · 47 requisitos citados |

## Cómo se usa

```ts
import { servidor } from "cero"

await servidor()
  .get("/", () => ({ hola: "mundo" }))
  .get("/saludo/{nombre}", (p) => ({ saludo: `hola, ${p.variable("nombre")}` }))
  .post("/eco", (p) => p.json())
  .escuchar()
```

Lo que devuelve una acción decide la respuesta: una `Respuesta` sale tal cual, una cadena como
`text/plain`, unos octetos (`Buffer` o `Uint8Array`) como `application/octet-stream`, `undefined`
o `null` como 204 y cualquier otro valor, objeto o lista, como JSON. Una acción puede ser `async`.
`p.json()` responde 400 por su cuenta si el cuerpo no es JSON, sin `try` en la aplicación, y un
`Rechazo` con otro estado conserva ese estado y su mensaje. Cualquier otra excepción da 500 con `error interno en <verbo> <camino>` y el mensaje
no sale del proceso: va a `servidor.avisar`, que por omisión escribe en stderr el verbo y el
patrón, no el camino, que puede llevar datos personales.

`escuchar()` atiende en `127.0.0.1`, en el puerto de la variable `PUERTO` o en el 8080, y devuelve
el puerto; un `PUERTO` que no es un número de 0 a 65535 lanza `RangeError`. `escuchar(puerto)` usa
otro, y con `.direccion("0.0.0.0")` atiende en todas las interfaces. `servidor` es lo único que
hace falta traer: las rutas se encadenan sobre él con `get`, `post`, `put`, `delete` y `patch`, sin
un enrutador aparte. `responder(peticion)` contesta sin socket, que es como se prueba el
ruteo. Un patrón mal escrito, como `/saludo/{nombre` sin cerrar, falla en `get()`, antes de
escuchar. Los plazos y topes se pasan en milisegundos a `servidor({ ... })`:

| Ajuste | Por omisión | Qué limita |
|---|---|---|
| `plazoCabecera` | 10 000 | la línea de petición y las cabeceras, enteras |
| `plazoCuerpo` | 60 000 | el cuerpo entero |
| `espera` | 30 000 | cada lectura y cada escritura que no avanza |
| `inactividad` | 10 000 | una conexión keep-alive sin la siguiente petición |
| `limiteCuerpo` | 10 MiB | el cuerpo, declarado o por trozos (`HTTP-026`) |
| `maximoConexiones` | 256 | las conexiones abiertas; la siguiente recibe 503 |
| `plazoAccion` | 30 000 | lo que tarda una acción en responder |

Un valor de 0, negativo, `NaN` o infinito lanza `RangeError` al construir el servidor (`HTTP-025`).

Una acción que pasa de `plazoAccion` pierde su conexión sin respuesta y el cupo queda libre; la
promesa no se puede cancelar, y si termina después, su respuesta ya no va a ninguna parte. Es lo
que hace `handlerTimeoutMillis` en Java, que también cierra el socket. El contrato todavía no tiene
requisito para esto, y por eso ninguna prueba cita un número.

## Instalar

El código fuente es `.ts`, y lo que se instala es `.js`: `node empaquetar.ts` pasa cada archivo de
`cero/` por `stripTypeScriptTypes`, de `node:module`, y deja el resultado en `dist/`. No usa nada
fuera de Node, y `npm pack` lo corre solo (`prepack`). `package.json` exporta `dist/indice.js`.

**La instalación en una línea es un tarball**, porque npm no sabe instalar una subcarpeta de un
repositorio de git y el paquete vive en `typescript/`. Con el `.tgz` que deja `npm pack` subido a
una versión de GitHub, sería:

```bash
npm install https://github.com/Andre031222/Cero/releases/download/<versión>/cero-0.9.0.tgz
```

Comprobado con el `.tgz` en local (`npm install ./cero-0.9.0.tgz` en un proyecto vacío: 9 archivos,
8,7 kB, responde `{"hola":"mundo"}`). La URL no existe hasta que el autor publique esa versión.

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
escriben por separado, sin copiar el cuerpo, en porciones de 64 KiB esperando a `drain`; una porción
que no sale en `espera` corta la conexión.

**Las cabeceras de respuesta se comprueban antes de salir.** El nombre tiene que ser un *token* y el
valor no puede llevar controles (salvo el tabulador) ni caracteres por encima de `\xff`: la cabeza
se codifica en latin1, que se queda con el octeto bajo, y `U+010D U+010A` se convertían en CR LF.
`Respuesta.redirigir` codifica con `%` todo lo que no sea ASCII visible. Un estado fuera de 100–599
tampoco se envía. Cualquiera de estos fallos da 500.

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
llegar a 800 KB de cabeceras.

**Una promesa rechazada que nadie espera no tumba el proceso.** En Node sí lo tumba por omisión, y
`CONTRIBUIR.md` dice que un fallo del código de la aplicación nunca lo hace. `escuchar` instala una
vez un `unhandledRejection` que escribe una línea en `servidor.avisar` y sigue atendiendo. Una
excepción lanzada fuera de toda promesa —en un `setTimeout`, por ejemplo— sí lo tumba: después de
eso Node no garantiza que el proceso esté sano.

**La comprobación de comentarios conoce `.ts`.** `herramientas/comentarios.py` sigue las plantillas
entre acentos graves y, dentro, cada `${…}` como código, con sus propias cadenas, plantillas y
comentarios. Distingue una expresión regular literal de una división por lo que la precede: tras
un operador, `(`, `,`, `=`, `return` y parecidos, `/` abre una expresión regular.

## Pruebas

```bash
node --test "pruebas/*.test.ts"
python3 ../spec/banco/ataques.py --solo-http1 node cero/conforme.ts
node cero/conforme.ts 8777 & python3 ../spec/banco/correr.py 127.0.0.1 8777
```

`cero/conforme.ts` es el servidor del banco: `/` y `/eco` como pide
[`spec/banco/LEEME.md`](../spec/banco/LEEME.md), más `/grande` y `/descarga` para cuando haya
HTTP/2. Con un segundo argumento, el plazo en milisegundos, usa ese plazo de espera y el doble de
inactividad, y con 0 o un negativo sale con 2 sin escuchar.

Los requisitos se cuentan en las pruebas, por el nombre de cada una:

```bash
grep -rhoiE '(HTTP|OBS|RUT|SEG|SES|H2)[-_][0-9]{3}' pruebas | tr a-z_ A-Z- | sort -u | wc -l
```

Da 47: `HTTP-001` a `HTTP-027`, `RUT-001` a `RUT-013`, `RUT-019` a `RUT-021` y `RUT-023` a
`RUT-026`.

El tipado se comprueba con `tsc`, que no es parte del repositorio. Con `typescript` y
`@types/node` instalados en otra carpeta, y `strict`, `noUnusedLocals`, `noUnusedParameters`,
`erasableSyntaxOnly` y `allowImportingTsExtensions`, `cero/`, `pruebas/`, `empaquetar.ts` y el
ejemplo dan cero errores con TypeScript 7.0.2.

## Memoria

El mismo ejemplo de tres rutas, recién arrancado y sin peticiones, en tres formas. Tres arranques
de cada una, en macOS 27.2.1 sobre arm64 con Node 26.13.1:

| Aplicación | Cero | RSS en reposo |
|---|---|---|
| `app.js` | `dist/*.js` | **unos 44 MiB** (44 992, 44 960 y 45 104 KB) |
| `app.ts` | `dist/*.js` | unos 69 MiB (70 384, 70 576 y 70 240 KB) |
| `app.ts` | `cero/*.ts` | unos 77 MiB (77 808, 79 136 y 79 072 KB) |

```bash
PUERTO=24434 node app.js & P=$!; sleep 1.5; ps -o rss= -p $P; kill $P
```

`app.js` es `app.ts` sin anotaciones de tipo; el ejemplo no tiene ninguna, así que basta con
copiarlo. Casi todo es Node: en la misma máquina, un proceso que solo hace `setInterval` ocupa
unos 39 MiB como `.mjs` (39 984, 39 696 y 39 840 KB) y unos 63 MiB como `.ts` (64 784, 65 184 y
64 992 KB). Quitar los tipos al vuelo cuesta unos 25 MiB, y lo paga quien arranque un `.ts`, sea
suyo o de Cero; Cero añade unos 5 MiB.

**Bajo abuso**, con `cero/conforme.ts` y el pico de RSS muestreado cada 50 ms, en la misma máquina,
una corrida de cada una:

| Abuso | Al arrancar | Pico |
|---|---|---|
| 1 conexión, 10 millones de trozos `1\r\na\r\n` | 79 024 KB | 88 464 KB, 413 |
| 4 conexiones, lo mismo | 79 600 KB | 106 848 KB, 413 |
| 100 clientes que piden `/descarga` (32 MiB) y no leen | 78 992 KB | 117 360 KB |

```bash
python3 ../benchmarks/memoria-abuso.py trozos 1 24700 node cero/conforme.ts
python3 ../benchmarks/memoria-abuso.py trozos 4 24701 node cero/conforme.ts
python3 ../benchmarks/memoria-abuso.py lentos 100 24702 node cero/conforme.ts
```

## Lo que falta

Un requisito en `spec/` para el plazo de la acción. HTTP/2, sesiones, seguridad transversal, observabilidad, middleware y manejadores de error
(`RUT-027` a `RUT-031`), la conversión de variables a tipos (`RUT-014` a `RUT-018`) y el saneado de
nombres de descarga (`RUT-022`).
