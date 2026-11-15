# Ejemplo en TypeScript

Tres rutas con Node 26 o posterior, que ejecuta `.ts` sin compilar. Sin `tsc` y sin dependencias:
la única entrada de `package.json` es Cero.

| Ruta | Respuesta |
|---|---|
| `GET /` | `{"hola":"mundo"}` |
| `GET /saludo/{nombre}` | `{"saludo":"hola, <nombre>"}` |
| `POST /eco` | el JSON recibido, o 400 si no es JSON |

Escucha en `127.0.0.1`, en el puerto 8080 o en el de la variable `PUERTO`. Para atender en todas
las interfaces —otra máquina, un contenedor—, añadir `.direccion("0.0.0.0")` antes de `escuchar`.

## Empezar en TypeScript

`npm install github:Andre031222/Cero` **no funciona**: npm no instala una subcarpeta de un
repositorio de git, y Node no quita los tipos de un `.ts` que esté dentro de `node_modules`. Lo
más simple que funciona es traer la carpeta `typescript/` y enlazarla con `npm install`, que deja un
enlace simbólico fuera de `node_modules`:

```bash
git clone --depth 1 --filter=blob:none --sparse https://github.com/Andre031222/Cero
git -C Cero sparse-checkout set typescript
npm install ./Cero/typescript
```

Y `app.ts`:

```ts
import { Servidor } from "cero"

await Servidor.vacio()
  .get("/", () => ({ hola: "mundo" }))
  .get("/saludo/{nombre}", (p) => ({ saludo: `hola, ${p.variable("nombre")}` }))
  .post("/eco", (p) => p.json())
  .escuchar(Number(process.env.PUERTO ?? 8080))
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
npm install --no-package-lock
node --test punta_a_punta.test.ts
```

La prueba arranca `app.ts` en un puerto libre de 127.0.0.1 y comprueba las tres rutas y el 400.

## Memoria en reposo

**Unos 83 MiB de RSS** (85 216, 85 616 y 85 664 KB en tres arranques), recién arrancado y sin
peticiones, con Node 26.4.0 en macOS 26.6.2 sobre arm64:

```bash
PUERTO=18432 node app.ts & P=$!; sleep 1; ps -o rss= -p $P; kill $P
```

La mayor parte es de Node: un proceso vacío ocupa unos 44 MiB como `.mjs` y unos 68 MiB como `.ts`.
El desglose está en [`typescript/LEEME.md`](../../typescript/LEEME.md#memoria).
