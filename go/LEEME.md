# Cero en Go

Sexta implementación del contrato de [`spec/`](../spec). Como las de Rust, C++, Python y PHP, se escribe
contra los requisitos numerados y no traduciendo el código de otro lenguaje, y la juzgan los mismos
vectores: bytes sobre un socket, que no saben en qué lenguaje está escrito quien responde.

**Estado: en marcha.** HTTP/1.1, HTTP/2, ruteo, plazos, pagos, sesiones, CSRF, límite de peticiones,
cabeceras de seguridad, CORS, saneado, validación, manejadores de error, variables con tipo y observabilidad. **27 de 27 vectores del banco**, **23 de 23 ataques** (HTTP/1.1 y HTTP/2), **145 de 146 en `h2spec`** (solo `3.5.2`), 34 de 34 en `pagos.py`, 3 de 3 en `limite.py`, 6 de 6 en `cabeceras.py`, 6 de 6 en
`cors.py` y 186 pruebas propias, que citan 149 requisitos.

| Hito | Qué cubre | Estado |
|---|---|---|
| 1 | HTTP/1.1, ruteo, plazos y topes | 27 de 27 vectores · 14 de 14 ataques · `HTTP-001`–`HTTP-033`, `RUT-001`–`RUT-016`, `RUT-018`, `RUT-022`, `RUT-024`–`RUT-031`, `RUT-038` |
| 2 | Sesiones | `SES-001`–`SES-010` y `SES-012` · 12 pruebas, una de 50 000 pasos al azar contra un modelo |
| 3 | Seguridad transversal | completo: `SEG-001`–`SEG-028` |
| 4 | Observabilidad | completo: `OBS-001`–`OBS-023` (salud, registro, métricas y acceso) |
| 5 | HTTP/2 | conocimiento previo, `Upgrade: h2c`, HPACK, control de flujo · 23 de 23 ataques · `h2spec` 145/146 |

## El servidor es de Cero, no de `net/http`

La biblioteca estándar de Go trae un servidor HTTP completo, y usarlo habría sido lo cómodo. No se
usa: si lo atendiera `net/http`, el banco juzgaría a Go y no a Cero. El paquete solo usa `net` para
escuchar y aceptar conexiones; la línea de petición, las cabeceras, el encuadre del cuerpo, los
plazos y la respuesta son código propio, escrito contra `spec/conformidad.md`. Del resto de la
biblioteca estándar sí se usa lo que no decide nada del protocolo: `encoding/json`, `bufio`,
`strings`, `net/url` para la consulta.

Las pruebas de punta a punta del ejemplo usan el cliente de `net/http`, que es justo lo que hace
falta ahí: un cliente que no escribió Cero.

## Usarlo

```bash
go get github.com/Andre031222/Cero/go
```

El módulo vive en la carpeta `go/` del repositorio, y `go get` lo encuentra por la ruta. Todavía no
hay etiquetas `go/vX.Y.Z`, así que trae la última versión de `main` como pseudo-versión.

```go
package main

import cero "github.com/Andre031222/Cero/go"

func main() {
	cero.Servidor().
		Get("/usuarios/{id}", func(p *cero.Peticion) any {
			return map[string]string{"id": p.Variable("id")}
		}).
		Escuchar()
}
```

- `cero.Servidor()` crea la aplicación; `Get`, `Post`, `Put`, `Delete` y `Patch` registran una
  ruta y se encadenan; `Escuchar()` arranca. Un patrón mal escrito no detiene la cadena, pero
  `Escuchar` no arranca con una ruta de menos: escribe el motivo y sale con 1. `Responder` contesta
  500 con el mismo motivo.
- `Escuchar()` toma el puerto de la variable `PUERTO`, o 8080 si no está, y atiende solo en
  `127.0.0.1`. Para salir de la máquina es `.Direccion("0.0.0.0")`, y la decisión queda a la vista.
  `PUERTO` son solo dígitos ASCII, de 1 a 65535. Cualquier otro valor, también `+8080` o uno vacío,
  no se cambia por 8080: como cuando no puede escuchar, escribe por qué y sale con 1 (`HTTP-031`).
- Con `SIGTERM`, `Escuchar()` deja de aceptar, termina lo que tiene a medias y vuelve, así que el
  proceso sale con 0 (`HTTP-032`). `.Apagado(margen)` cambia los 10 s que espera como mucho.
- Una acción es `func(*cero.Peticion) any`, y lo que devuelve decide la respuesta: un texto sale
  como `text/plain`, unos `[]byte` como `application/octet-stream`, `nil` como 204 y cualquier
  otro valor (mapa, estructura, lista) como JSON. Una `Respuesta`, o un puntero a ella, sale tal
  cual. `cero.Estado(código, valor)` es lo mismo con otro estado; con un `error` como valor, el
  cuerpo es su mensaje. `.Con(nombre, valor)` le añade una cabecera, y `.Con("Content-Type", …)`
  cambia el tipo en vez de repetirlo. El encuadre lo pone el servidor: una
  acción que añade `Content-Length`, `Transfer-Encoding` o `Connection`, una cabecera con bytes de
  control (salvo el tabulador) o un estado fuera de 200–599 recibe 500 en su lugar, y el motivo va
  al registro.
- `cero.JSON[T](p)` lee el cuerpo como JSON en un `T`: `cero.JSON[any](p)` para lo que venga,
  `cero.JSON[Usuario](p)` para un tipo propio. Con `any`, un mapa, una lista o un número llegan
  como valores de Go; un texto o `null` de primer nivel llegan marcados como JSON, para que
  devolverlos sea un eco exacto (`"hola"` vuelve como `"hola"` en `application/json`, no como
  texto). Un cuerpo que no es JSON, o que trae algo detrás, sale como 400 sin que la acción lo
  compruebe: `JSON` corta la acción con `panic(cero.ErrJSON)`, y el servidor lo convierte en la
  respuesta. Solo vale dentro de la goroutine de la acción; un middleware que recupere pánicos
  tiene que volver a lanzar `cero.ErrJSON`.
- Devolver `cero.Falla(estado, mensaje)` sale con ese estado y ese mensaje (`RUT-026`). Devolver
  cualquier otro `error`, o un `panic`, sale como 500 con
  `{"error":"error interno","ruta":"<patrón>"}` y sin el mensaje interno (`RUT-024`, `RUT-025`). El
  mensaje va al registro de errores, no al cliente.
- `Servir(oyente)` atiende un `net.Listener` que ya existe y devuelve el error. Cerrar el oyente lo
  para igual que `SIGTERM` a `Escuchar()`: vuelve cuando acaba lo que tenía, o al agotar el margen.
- `Responder(peticion)` contesta sin socket, para probar una aplicación sin red.
- `ConPlazos(cero.Plazos{...})`, `CuerpoMaximo(octetos)`, `Conexiones(n)` y `Apagado(margen)` cambian los
  plazos y los topes. Un valor de 0 o negativo hace que `Escuchar` y `Servir` no lleguen a atender (`HTTP-025`).

Las rutas se registran antes de `Escuchar`. Después, las rutas solo se leen.

## Pagos

```go
cero.Servidor().
	Aviso("/pagos/aviso", os.Getenv("SECRETO_PAGOS"), func(p *cero.Peticion) any { ... }).
	Idempotente().
	Post("/cobros", crearCobro).
	Escuchar()
```

- `Aviso(camino, secreto, accion)` registra un `POST` que solo ejecuta la acción con una firma
  `Firma: t=<segundos>,v1=<hex>` correcta y reciente ([`spec/pagos.md`](../spec/pagos.md),
  `PAG-001` a `PAG-016`). `cero.CabeceraFirma("Stripe-Signature")` y `cero.Tolerancia(d)` cambian el
  nombre de la cabecera y los 300 s. Un secreto de menos de 16 octetos no arranca. El tope de 1 MiB
  vale para el patrón de la ruta y se comprueba con el `Content-Length` o mientras llegan los trozos,
  antes de leer el cuerpo entero.
- `Idempotente()` hace que un `POST` o `PATCH` con `Idempotency-Key` repetido reciba la primera
  respuesta (`PAG-017` a `PAG-033`). La memoria tiene tope de 100 000 claves y 256 MiB, contando las
  cabeceras guardadas y 64 KiB por clave en curso, así que caben unos 4000 cobros a la vez (con
  `Conexiones` subido a esa cifra); llena, da 503 con `Retry-After` antes de la acción.
  Una clave en curso no vence: vive hasta que la acción termina.
- Las rutas de `Aviso` no pasan por `Idempotente()`. Cuenta la ruta que resuelve la petición, no el
  camino: `Post("/pagos/cobro")` junto a `Aviso("/pagos/{proveedor}")` sigue siendo idempotente.
- La identidad es `Authorization`, sin distinguir mayúsculas en el esquema, y la cookie de sesión. Las
  demás cookies no cuentan.
- Si la acción empezó, la clave se gastó. Lo que respondió se guarda con sus cabeceras, menos
  `Set-Cookie`, y se repite: un 4xx, un 5xx, un `error`, un `panic` o el 500 de una respuesta que no
  se puede formar (un `NaN`, un estado 600, una cabecera con un salto de línea). Para intentarlo de
  nuevo hace falta otra clave. Una respuesta de más de 64 KiB se entrega y no se guarda: repetirla
  da 409.

Con más de una instancia, `IdempotenteEn(almacen)` recibe un almacén compartido que cumpla
`cero.Almacen`:

| Método | Qué tiene que hacer |
|---|---|
| `Reservar(clave, entrada)` | insertar si no existe, en una sola operación atómica; si existe, devolver la que hay |
| `Renovar(clave, ficha, vence)` | mover el vencimiento, solo si la entrada sigue `EnCurso` con esa ficha |
| `Guardar(clave, entrada)` | reemplazar la reserva, solo si sigue `EnCurso` con la ficha de la entrada |

La reserva llega con un arriendo de 30 s y Cero la renueva cada 15 s mientras la acción corre, así
que la caída de una instancia bloquea la clave 30 s como mucho. Si `Reservar` falla, la respuesta es
503 y la acción no corre; si falla `Guardar`, la respuesta se entrega y el fallo va al
log. En ese caso la clave queda libre al vencer el arriendo. Los avisos vistos viven siempre en la
memoria de cada proceso.

## Decisiones

**Una goroutine por conexión.** Es lo natural en Go y cuesta pocos KiB por conexión, así que no
hace falta un bucle de eventos propio. Una goroutine que falla se recupera sola: un `panic` en una
acción da 500, y uno en cualquier otro punto de la conexión la cierra sin tumbar el proceso.

**Un camino sin barra inicial o con barras dobles es 400 (`RUT-038`).** `Responder` lo comprueba
antes de buscar la ruta, así que `//admin` no llega a la acción de `/admin` ni esquiva la que mira
el camino; en *absolute-form* se mira el camino que queda tras la autoridad. `OPTIONS *` sigue valiendo y la
consulta no cuenta: `/x?a=//b` es 200.

**Los plazos.**

| Plazo | Por defecto | Qué corta |
|---|---|---|
| Inactividad | 120 s | una conexión que espera la siguiente petición (`HTTP-024`) |
| Sin avance | 30 s | la cabeza de una petición que no termina de llegar, en total; y cada lectura del cuerpo |
| Cuerpo | 60 s | el cuerpo entero, por lento que avance |
| Escritura | 60 s | cada MiB de la respuesta, o lo que le falte (`HTTP-030`) |
| Apagado | 10 s | lo que sigue a medias tras `SIGTERM` (`HTTP-032`) |

Una cabeza o un cuerpo que no llegan a tiempo reciben 408. La cabeza tiene un plazo total y no por
lectura porque, con un plazo por lectura, un octeto cada 29 segundos mantendría la conexión abierta
para siempre. El cuerpo tiene los dos: cada lectura tiene que avanzar antes de «sin avance», y el
cuerpo entero tiene que llegar antes de «cuerpo».

El de escritura se renueva por MiB, no por cada escritura: con un plazo por cada 16 KiB, quien leía
32 KiB cada 40 ms con un plazo de 400 ms, menos de un tercio del ritmo mínimo, recibía los 8 MiB
enteros; ahora se corta. La cabeza y el primer MiB salen juntos, sin copiar el cuerpo.

**La parada.** Al cerrarse el oyente, una conexión ociosa tiene 50 ms de última lectura y se cierra.
No se cierra en el acto porque una petición que ya está en el socket se perdería. La que se está
leyendo o atendiendo termina y sale con `Connection: close`; si detrás ya habían llegado otras por la
misma conexión, también se atienden. Pasado el margen, el proceso sale con lo que quede sin acabar.

**Los topes.** Como mucho 256 conexiones a la vez, como Python; la siguiente recibe 503, y el servidor
cierra su lado de escritura y descarta lo que llegue durante 250 ms, hasta 64 KiB, para que un
cliente que ya mandaba un cuerpo lea el 503 en vez de un RST. El cuerpo se guarda a medida que llega, no según lo que declara `Content-Length` o el tamaño
de un trozo, así que la memoria es proporcional a lo recibido (`HTTP-027`). Un trozo solo guarda
sus datos: la línea del tamaño se lee sin copiarla, y un cuerpo en trozos de un octeto ocupa lo
mismo que en uno solo. Medido con el binario de [`ejemplos/go`](../ejemplos/go), 100 conexiones que
declaran 10 MiB y mandan un octeto llevan la memoria residente de 5456 KB a 8000 KB; 257 la llevan
de 5616 KB a 12 448 KB (macOS 27.2.1, arm64, Go 1.27.4; el guion es «Cien cuerpos de un octeto»,
más abajo).

La línea de petición y cada cabecera, 8 KiB; las cabeceras, 100. Pasarse da 431,
como pide el último vector del banco. El cuerpo, 10 MiB por defecto: un `Content-Length` mayor
recibe 413 antes de leer un octeto, y uno por trozos que se pasa deja de leerse (`HTTP-026`). Tras
un rechazo, el servidor cierra su lado de escritura y descarta lo que quede por llegar durante un
segundo como mucho, para que un cliente que ya mandaba el cuerpo lea el 413 en vez de un RST.

**Estricto ante la ambigüedad.** Una sola línea vacía antes de la línea de petición se ignora
(RFC 9112 §2.2); dos dan 400. Un `Host` con espacios, `/`, `\`, `?`, `#`, `@` o `,` da 400. Los
elementos vacíos de `Transfer-Encoding` (`, chunked`) se descartan, como pide la sintaxis de
listas, y una extensión de trozo con bytes de control da 400. Una petición HTTP/1.0 se responde y
la conexión se cierra, también si llegó por trozos. El esquema de la forma absoluta no distingue mayúsculas. Los remolques
de un cuerpo por trozos se descartan, pero antes se validan como las cabeceras. Las líneas terminan en CRLF; un LF suelto o un CR dentro de la
línea dan 400. `Transfer-Encoding` con otra codificación delante de `chunked` da 501, porque no se
implementa; `chunked` repetido o no al final da 400. `Expect: 100-continue` manda el 100 justo
antes de leer el cuerpo, y solo si la petición ya pasó todas las comprobaciones.

## Las pruebas y el banco

```bash
cd go
go vet ./...
go test -count=1 -race ./...
go build -o /tmp/conforme ./cmd/conforme
/tmp/conforme 23777 &
python3 ../spec/banco/correr.py 127.0.0.1 23777
python3 ../spec/banco/pagos.py 127.0.0.1 23777
python3 ../spec/banco/ataques.py --solo-http1 /tmp/conforme
```

`cmd/conforme` es el servidor del banco: `conforme [puerto] [plazo en ms]`, que sin argumentos llama
a `Escuchar()` y toma el puerto de `PUERTO`, con `/`, `/eco`,
`/grande` y `/descarga` como pide [`spec/banco/LEEME.md`](../spec/banco/LEEME.md). Con un plazo de
0 o negativo sale con 1 sin escuchar.

Resultado en macOS 27.2.1 sobre arm64, con Go 1.27.4: 27 de 27 vectores, 14 de 14 ataques de HTTP/1.1
(los nueve de HTTP/2 salen «n/a») y 116 pruebas que pasan también con `-race`. En el de 2 MiB en trozos
de un octeto la memoria crece 4 MiB.

### Cien cuerpos de un octeto

```python
import socket, subprocess, sys, time

binario, puerto, n = sys.argv[1], int(sys.argv[2]), int(sys.argv[3])
servidor = subprocess.Popen([binario], stderr=subprocess.DEVNULL, env={"PUERTO": str(puerto)})
time.sleep(1)
rss = lambda: subprocess.check_output(["ps", "-o", "rss=", "-p", str(servidor.pid)]).decode().strip()
print("antes", rss())
conexiones = []
for _ in range(n):
    s = socket.create_connection(("127.0.0.1", puerto))
    s.sendall(b"POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 10485760\r\n\r\n{")
    conexiones.append(s)
time.sleep(2)
print("con", n, "conexiones", rss())
servidor.kill()
```

```bash
(cd ../ejemplos/go && go build -o /tmp/ejemplo .)
python3 goteo.py /tmp/ejemplo 23793 100
```

## Sesiones y CSRF

```go
cero.Servidor().
	Csrf("/api/publica").
	Get("/token", func(p *cero.Peticion) any { return p.TokenCsrf() }).
	Post("/entrar", func(p *cero.Peticion) any {
		s := p.Sesion()
		s.Rotar()
		s.Poner("usuario", "ana")
		return "dentro"
	}).
	Get("/quien", func(p *cero.Peticion) any { return p.Sesion().Leer("usuario") }).
	Post("/salir", func(p *cero.Peticion) any {
		p.Sesion().Invalidar()
		return "fuera"
	})
```

- `Sesion()` da la que trae la cookie o una nueva. Una nueva en la que no se escribe nada no se guarda
  ni manda cookie: leer no cuesta nada.
- Se guarda una vez, al final, donde sale toda respuesta. Si la acción acaba en 5xx no se guarda nada,
  tampoco la rotación. `Invalidar()` es la excepción: borra en el acto.
- **Llama a `Rotar()` al iniciar sesión.** Sin eso, quien plante su cookie antes del login comparte la
  sesión después. Rotar también descarta el token CSRF.
- Dos peticiones a la vez escriben claves distintas sin pisarse. Leer, sumar y escribir la misma clave
  sigue siendo una carrera de la aplicación.
- En memoria caben 100 000 sesiones de 30 minutos de inactividad; al llenarse sale la que lleva más sin
  usarse. `SesionesEnMemoria(inactividad, maximo)` lo cambia, y `SesionesEn(almacen)` acepta uno
  compartido entre instancias con la interfaz `AlmacenDeSesiones`, de cinco métodos. Crear y cambiar
  tienen que ser atómicos, y cambiar una sesión borrada no debe revivirla.
- Con `Csrf(...)`, todo `POST`, `PUT`, `PATCH` y `DELETE` sin el token de su sesión es un 403. El token va
  en `X-CSRF-Token` o en el campo `_csrf` de un formulario. Las exenciones casan por segmentos enteros.
- La cookie no lleva `Secure`, porque este servidor no habla TLS: detrás de un proxy con TLS, un medio
  puede poner `p.Segura = true`.
- `Usar(medio)` envuelve toda petición, también los 404: recibe la petición y `siguiente()`.
- `SES-011` y `SES-013` no aplican: el primero no se ve desde fuera y no hay tabla que nombrar.

## Límite de peticiones

- `Limite(cupo, ventana)` activa una ventana fija por cliente (`SEG-020`–`SEG-022`). Un cupo o una
  ventana de 0 o negativo impiden arrancar.
- Se evalúa antes que `OPTIONS *`, el camino mal formado, la sesión, los medios, el ruteo y CSRF:
  al agotar el cupo responde 429 (`demasiadas peticiones`) sin abrir sesión ni ejecutar la acción.
- Toda respuesta lleva `X-RateLimit-Limit` y `X-RateLimit-Remaining`, sin pisar las que ya traiga; el
  429 añade `Retry-After` en segundos (al menos 1).
- La clave sale solo de la IP del cliente: una IPv4 mapeada en IPv6 (`::ffff:10.0.0.1`) se agrupa
  con su IPv4, y cualquier otra IPv6 con su `/64` en forma canónica. Cambiar de ruta no da cupo.
- La tabla guarda hasta 100 000 clientes en orden de llegada; cada petición saca primero los
  vencidos y, si hace falta sitio, echa al más viejo.
- El servidor de conformidad activa `.Limite(n, time.Minute)` cuando existe `CERO_CUPO=n`, y pasa
  `spec/banco/limite.py` (3 de 3).

## Cabeceras de seguridad

- Por defecto, toda respuesta (incluidos 404, 405, 429, 500, 503 y los rechazos del parser) lleva
  `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`,
  `Referrer-Policy: strict-origin-when-cross-origin` y
  `Permissions-Policy: camera=(), microphone=(), geolocation=()` (`SEG-001`–`SEG-004`).
- Sin TLS (`p.Segura == false`) no se envía `Strict-Transport-Security` (`SEG-005`), y sin declarar
  una política no se inventa `Content-Security-Policy` (`SEG-006`).
- `Cabeceras(CabecerasDeSeguridad{...})` permite cambiar `Enmarcado`, `CSP` o `HSTS` sin tocar el
  resto (`SEG-007`), partiendo de `CabecerasPorDefecto()`. Si la acción pone una cabecera, gana la suya sin duplicarse. Pasa
`spec/banco/cabeceras.py` (6 de 6).

## CORS

- `Cors(OpcionesCors{Origenes: ...})` responde `Access-Control-Allow-Origin` y `Vary: Origin`
  (combinado si la acción ya puso `Vary`), deja pasar la petición simple ajena sin permiso, rechaza
  el preflight ajeno o no admitido con 403 y atiende el admitido con 204 (`SEG-008`–`SEG-014`).
- El comodín `*` con `Credenciales: true` impide arrancar.
- El servidor de conformidad activa CORS cuando existe `CERO_CORS=https://app.pe` y pasa
  `spec/banco/cors.py` (6 de 6).

## Saneado

- `SanearHTML(entrada)` aplica lista blanca de etiquetas y atributos, bloquea `javascript:` y
  otros esquemas peligrosos (tras decodificar entidades), descarta el contenido de `script`, `style`,
  `iframe` y similares, limita la profundidad a 100 y equilibra las etiquetas (`SEG-023`–`SEG-024`).
- `SanearTexto(entrada)` quita toda etiqueta sin dejar contenido de `script` (`SEG-025`).
- `SanearNombre(entrada)` quita rutas y separadores de Unix y Windows, evita nombres vacíos y
  protege los reservados de Windows (`SEG-026`).

## Cómo se cuentan los requisitos

Cada prueba lleva en el nombre el requisito que comprueba, como `TestHTTP_016_ContentLengthYTransferEncoding`
o `TestRUT_008_LiteralGanaAVariable`. `./cero verificar` cuenta los distintos que aparecen en los
`_test.go`:

```bash
grep -rhoiE '(HTTP|OBS|RUT|SEG|SES|H2|PAG)[-_][0-9]{3}' --include='*_test.go' . | tr a-z_ A-Z- | sort -u | wc -l
```

Hoy son 149: `HTTP-001`–`HTTP-033`, `RUT-001`–`RUT-016`, `RUT-018`, `RUT-022`, `RUT-024`–`RUT-031`, `RUT-038`,
`SES-001`–`SES-010`, `SES-012`, `SEG-001`–`SEG-028`, `OBS-001`–`OBS-023` y `PAG-001`–`PAG-033`.

## Lo que falta

- HTTP/2.
- El resto del despacho: conversión de variables, manejador por defecto
  (`RUT-014`–`RUT-023`, `RUT-027`–`RUT-031`).
- HTTP/2, con h2spec y los ocho ataques de HTTP/2 Bomb.
- El valor de `Host` no se valida más allá de que esté y sea único: el contrato no dice más.
