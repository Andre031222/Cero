# Empezar en Rust

Una API de tres rutas con Cero, sin más dependencias que `cero-http`, que a su vez solo usa `std`.

## En un proyecto nuevo

```bash
cargo new mi-api && cd mi-api
cargo add cero-http --git https://github.com/Andre031222/Cero
```

Eso deja en `Cargo.toml` la línea:

```toml
cero-http = { git = "https://github.com/Andre031222/Cero" }
```

Cargo busca el crate dentro del repositorio, así que no hace falta indicar la carpeta `rust/`.
Después, `src/main.rs`:

```rust
use cero_http::{json, servidor};
use std::io;

fn main() -> io::Result<()> {
    servidor()
        .get("/", |_| json!({"hola": "mundo"}))
        .get("/saludo/{nombre}", |c| json!({"saludo": format!("hola, {}", c.variable("nombre"))}))
        .post("/eco", |c| c.cuerpo_json())
        .escuchar()
}
```

Y arrancarlo:

```bash
cargo run --release
curl 127.0.0.1:8080/
curl 127.0.0.1:8080/saludo/ana
curl -d '{"a":1}' 127.0.0.1:8080/eco
```

Las respuestas son `{"hola":"mundo"}`, `{"saludo":"hola, ana"}` y el mismo JSON que se mandó,
también si es un escalar suelto como `"hola"`, `null` o `3`. Un cuerpo que no es JSON da 400. En
PowerShell, sin depender de cómo pase las comillas a `curl.exe`:

```powershell
Invoke-RestMethod 127.0.0.1:8080/eco -Method Post -Body '{"a":1}'
```

`escuchar()` toma el puerto de `PUERTO`, o 8080 si no está: `PUERTO=9000 cargo run` en un shell
POSIX, `$env:PUERTO=9000; cargo run` en PowerShell. Un `PUERTO` que no es un número de 1 a 65535 no
arranca: `escuchar()` devuelve el error y el proceso sale con 1. Por defecto atiende solo en
`127.0.0.1`, la propia máquina, y así macOS y Windows no preguntan por el cortafuegos. Para atender
en todas las interfaces —otra máquina, un contenedor—, añadir `.direccion("0.0.0.0")` antes de
`escuchar()`.

## Lo que devuelve la acción

La acción devuelve lo que tenga sentido, y Cero lo convierte en la respuesta:

| Devuelve | Responde |
|---|---|
| `json!({...})`, `json!([...])` o cualquier `Json` | JSON, 200 |
| `&str` o `String` | texto, 200 |
| `()` | 204, sin cuerpo |
| `Respuesta` | tal cual, por ejemplo `Respuesta::html("<p>hola</p>").estado(201)` |
| `Result<T, Fallo>` | `T` si es `Ok`; el estado del `Fallo` si es `Err` |

Por eso `/eco` es `|c| c.cuerpo_json()`: un cuerpo que no es JSON es un `Fallo` de 400, y el `?`
lo sube sin más dentro de una acción más larga. `c.variable("nombre")` devuelve el `&str` sin
`Option`, porque el patrón garantiza que la variable está; pedir una que el patrón no tiene es un
500.

## Las rutas en una línea

`get`, `post`, `put`, `delete` y `patch` registran la ruta y su acción en una sola llamada; es la
única forma. Si un patrón está mal escrito, por ejemplo `/saludo/{nombre` sin cerrar, `escuchar`
devuelve un error que nombra el patrón, en lugar de arrancar con una ruta de menos. Sin socket,
`Servidor::responder` contesta 500 con el mismo motivo.

## Esta carpeta

Aquí `Cargo.toml` usa `path = "../../rust/cero-http"`, para que la prueba corra contra el código del
repositorio y no contra la última versión subida. `tests/punta_a_punta.rs` arranca el ejemplo en un
puerto libre de `127.0.0.1` y comprueba las tres rutas, el eco de `"hola"`, `null` y `3`, y que un
`PUERTO` inválido no arranca:

```bash
cargo test
```

## Memoria

En reposo, recién arrancado y sin haber atendido ninguna petición, el ejemplo ocupa **2,0 MB de
memoria residente** (2080 KB, igual en tres arranques, escuchando en `127.0.0.1`). Tras una
petición sube a 2,1 MB (2160 KB). Medido en macOS 27.2 sobre arm64, con Rust 1.100.1 y el binario
de `--release`. Antes de la ley de la simplicidad el mismo ejemplo daba 2048 KB y 2176 KB con este
compilador: la subida desde los 1712 KB que se anotaron con Rust 1.96.1 es del compilador, no del
código. Se mide así:

```bash
cargo build --release
PUERTO=18080 ./target/release/ejemplo & P=$!; sleep 1; ps -o rss= -p $P; kill $P
```
