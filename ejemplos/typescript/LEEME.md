# Ejemplo en TypeScript

Tres rutas con Node 26 o posterior, que ejecuta `.ts` sin compilar. Sin `tsc` y sin dependencias:
la única entrada de `package.json` es Cero.

| Ruta | Respuesta |
|---|---|
| `GET /` | `{"hola":"mundo"}` |
| `GET /saludo/{nombre}` | `{"saludo":"hola, <nombre>"}` |
| `POST /eco` | el JSON recibido tal cual, también `"hola"`, `null` o `3`; 400 si no es JSON |

Escucha en `127.0.0.1`, en el puerto 8080 o en el de la variable `PUERTO`. Para atender en todas
las interfaces —otra máquina, un contenedor—, añadir `.direccion("0.0.0.0")` antes de `escuchar`.

## Empezar en TypeScript

Lo que se instala es JavaScript generado desde el `.ts` con `node:module`, sin compilador. En una
línea, con el `.tgz` de `npm pack` subido a una versión de GitHub (todavía no hay ninguna):

```bash
npm install https://github.com/Andre031222/Cero/releases/download/<versión>/cero-0.9.0.tgz
```

`npm install github:Andre031222/Cero` no funciona, porque npm no instala una subcarpeta de un
repositorio de git. Sin tarball, se trae `typescript/`, se empaqueta y se enlaza:

```bash
git clone --depth 1 --filter=blob:none --sparse https://github.com/Andre031222/Cero
git -C Cero sparse-checkout set typescript
node Cero/typescript/empaquetar.ts
npm install ./Cero/typescript
```

El porqué está en [`typescript/LEEME.md`](../../typescript/LEEME.md#instalar).

Y `app.ts`:

```ts
import { json, servidor } from "cero"

servidor()
  .get("/", () => ({ hola: "mundo" }))
  .get("/saludo/{nombre}", (p) => ({ saludo: `hola, ${p.variable("nombre")}` }))
  .post("/eco", (p) => json(p.json()))
  .escuchar()
```

Arrancarlo y probarlo:

```bash
node app.ts
curl 127.0.0.1:8080/
curl 127.0.0.1:8080/saludo/ana
curl -d '{"a":1}' 127.0.0.1:8080/eco
```

## Esta carpeta

Aquí `package.json` apunta a `file:../../typescript`, para que el ejemplo corra contra el código del
repositorio. `npm install` solo crea el enlace, sin red:

```bash
node ../../typescript/empaquetar.ts
npm install --no-package-lock
node --test punta_a_punta.test.ts
```

La prueba arranca `app.ts` en un puerto libre de 127.0.0.1 y comprueba las tres rutas, el eco de
una cadena, de `null` y de un número, y el 400.

## Memoria en reposo

Recién arrancado y sin peticiones, con Node 26.13.1 en macOS 27.2.1 sobre arm64, tres arranques:

| Arranque | RSS |
|---|---|
| `node app.js` | **unos 44 MiB** (45 360, 45 040 y 45 264 KB) |
| `node app.ts` | unos 69 MiB (70 064, 70 624 y 70 432 KB) |

```bash
cp app.ts app.js
PUERTO=24434 node app.js & P=$!; sleep 1.5; ps -o rss= -p $P; kill $P
```

`app.js` es el mismo archivo: no lleva anotaciones de tipo. La diferencia es Node, que carga su
quitador de tipos en cuanto arranca un `.ts`, por pequeño que sea. El desglose está en
[`typescript/LEEME.md`](../../typescript/LEEME.md#memoria).
