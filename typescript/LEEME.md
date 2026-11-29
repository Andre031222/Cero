# Cero en TypeScript

Quinta implementación del contrato de [`spec/`](../spec), escrita contra los requisitos numerados y
no traduciendo el código de otro lenguaje. Corre en Node 26, que ejecuta los `.ts` quitando los
tipos: no hay `tsc`, ni paso de compilación, ni un solo paquete de npm, tampoco de desarrollo.

**Estado: hito 1, HTTP/1.1 y ruteo.** Pasa los 23 vectores del banco y los tres ataques de
HTTP/1.1, y sus pruebas citan 46 requisitos. Todavía no habla HTTP/2.

| Hito | Qué cubre | Estado |
|---|---|---|
| 1 | HTTP/1.1, ruteo, petición y respuesta, JSON | 23 de 23 vectores · 3 de 3 ataques de HTTP/1.1 · 46 requisitos citados |

## Cómo se usa

```ts
import { Servidor } from "cero"

await Servidor.vacio()
  .get("/", () => ({ hola: "mundo" }))
  .get("/saludo/{nombre}", (p) => ({ saludo: `hola, ${p.variable("nombre")}` }))
  .post("/eco", (p) => p.json())
  .escuchar(Number(process.env.PUERTO ?? 8080))
```

Lo que devuelve una acción decide la respuesta: una `Respuesta` sale tal cual, una cadena como
`text/plain`, unos octetos (`Buffer` o `Uint8Array`) como `application/octet-stream`, `undefined`
como 204 y cualquier otro valor como JSON. Una acción puede ser `async`. `p.json()` lanza un
`Rechazo(400)` si el cuerpo no es JSON, y un `Rechazo` con otro estado conserva ese estado y su
mensaje. Cualquier otra excepción da 500 con `error interno en <verbo> <camino>` y el mensaje
no sale del proceso: va a `servidor.avisar`, que por omisión escribe en stderr el verbo y el
patrón, no el camino, que puede llevar datos personales.

`escuchar` escucha en `127.0.0.1` y devuelve el puerto; con `.direccion("0.0.0.0")` atiende en
todas las interfaces. `servidor.responder(peticion)` contesta sin socket, que es como se prueba el
ruteo. Un patrón mal escrito, como `/saludo/{nombre` sin cerrar, falla en `get()`, antes de
escuchar. Los plazos y topes se pasan en milisegundos a `Servidor.vacio({ ... })`:

| Ajuste | Por omisión | Qué limita |
|---|---|---|
| `plazoCabecera` | 10 000 | la línea de petición y las cabeceras, enteras |
| `plazoCuerpo` | 60 000 | el cuerpo entero |
| `espera` | 30 000 | cada lectura y cada escritura que no avanza |
| `inactividad` | 10 000 | una conexión keep-alive sin la siguiente petición |
| `limiteCuerpo` | 10 MiB | el cuerpo, declarado o por trozos (`HTTP-026`) |
| `maximoConexiones` | 256 | las conexiones abiertas; la siguiente recibe 503 |

Un valor de 0, negativo, `NaN` o infinito lanza `RangeError` al construir el servidor (`HTTP-025`).

## Instalar desde GitHub

**`npm install github:Andre031222/Cero` no funciona, y no es un descuido.** Hay dos razones, y cada
una basta:

- npm no sabe instalar una subcarpeta de un repositorio de git, y el paquete vive en `typescript/`.
- Node se niega a quitar los tipos de un archivo que esté dentro de `node_modules`
  (`ERR_UNSUPPORTED_NODE_MODULES_TYPE_STRIPPING`). Comprobado con Node 26.4: el mismo paquete copiado
  dentro de `node_modules` falla, y enlazado desde fuera funciona.

Lo más simple que sí funciona es traer la carpeta y enlazarla. `npm install` de una carpeta local
deja un enlace simbólico, y Node resuelve el enlace a la ruta real, que ya no está bajo
`node_modules`:

```bash
git clone --depth 1 --filter=blob:none --sparse https://github.com/Andre031222/Cero
git -C Cero sparse-checkout set typescript
npm install ./Cero/typescript
```

Después, `import { Servidor } from "cero"`. Sin npm también vale importar la ruta directamente:
`import { Servidor } from "./Cero/typescript/cero/indice.ts"`.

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
el socket, para que la respuesta no se pierda con un RST. Las respuestas grandes se escriben en
porciones de 64 KiB esperando a `drain`, y una porción que no sale en `espera` corta la conexión.

**La comprobación de comentarios conoce `.ts`.** `herramientas/comentarios.py` trata las plantillas
entre acentos graves como cadenas, que pueden llevar `//` dentro. Las expresiones regulares
literales no las distingue: en el código no hay ninguna que contenga `//` ni comillas.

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

Da 46: `HTTP-001` a `HTTP-026`, `RUT-001` a `RUT-013`, `RUT-019` a `RUT-021` y `RUT-023` a
`RUT-026`.

## Memoria

Recién arrancado y sin peticiones, el ejemplo de [`ejemplos/typescript`](../ejemplos/typescript)
ocupa **unos 83 MiB de memoria residente** (85 216, 85 616 y 85 664 KB en tres arranques; 85 840 KB
tras una petición). Medido en macOS 26.6.2 sobre arm64 con Node 26.4.0:

```bash
PUERTO=18432 node app.ts & P=$!; sleep 1; ps -o rss= -p $P; kill $P
```

Casi todo es Node, no Cero. En la misma máquina, un proceso que solo hace `setInterval` ocupa unos
44 MiB como `.mjs` y unos 68 MiB como `.ts` (44 640 y 69 872 KB): quitar los tipos al vuelo cuesta
unos 25 MiB, y Cero añade unos 15. Es la cifra más alta de las cinco implementaciones, por encima de
los 57 MiB de Java.

## Lo que falta

HTTP/2, sesiones, seguridad transversal, observabilidad, middleware y manejadores de error
(`RUT-027` a `RUT-031`), la conversión de variables a tipos (`RUT-014` a `RUT-018`) y el saneado de
nombres de descarga (`RUT-022`).
