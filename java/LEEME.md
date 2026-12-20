# Cero en Java

Siete módulos Maven: `cero-http`, `cero-core`, `cero-data`, `cero-test`, `cero-adapter-servlet`,
`cero-launcher` y la aplicación `ejemplo`. Cada uno tiene su `LEEME.md`. Se construye y se prueba
con `mvn -q clean install` desde esta carpeta.

La aplicación mínima, con las rutas encadenadas en `Cero.app()` y `listen()`, está en
[`ejemplos/java`](../ejemplos/java) y se explica en [`cero-core`](cero-core/LEEME.md#la-aplicación-mínima),
con la forma larga que sale en la 1.0.

`listen()` sin puerto lee `PUERTO` (`HTTP-031`) y, con `SIGTERM`, deja de aceptar, termina lo
empezado dentro de `shutdownGraceMillis` y sale con 0 (`HTTP-032`), con `sun.misc.Signal` del
propio JDK: con `-Xrs` no arranca. Una respuesta HTTP/1.1 avanza al menos 1 MiB por
`writeTimeoutMillis` o pierde la conexión (`HTTP-030`).

Un camino que no empieza por `/` o que tiene `//` es 400 antes del manejador (`RUT-038`): `Server`
lo comprueba con `Url.caminoValido` para HTTP/1.1 y HTTP/2, y `CeroServlet` hace lo mismo antes de
despachar. Así un middleware que guarda `/admin` no se esquiva con `//admin` ni con `admin`, y el
middleware y la ruta ven el mismo camino, sin normalizar. `OPTIONS *` sigue valiendo y la consulta
no cuenta.

## Pagos

Dos llamadas en `Cero.app()`, con el contrato de [`spec/pagos.md`](../spec/pagos.md) y la guía de
[`docs/pagos.md`](../docs/pagos.md):

```java
Cero.app()
        .idempotente()
        .aviso("/pagos/aviso", System.getenv("SECRETO_PAGOS"), c -> pedidos.pagado(c.json()))
        .post("/cobros", c -> cobros.crear(c.json()))
        .listen();
```

- **`aviso(camino, secreto, accion)`** registra el `POST`. Antes de la acción comprueba, en este
  orden, el tope de 1 MiB (413, sin esperar el cuerpo si lo anuncia `Content-Length`), la
  cabecera `Firma: t=…,v1=…` (400), la tolerancia de 300 s y el HMAC-SHA256 de `<t>.<cuerpo crudo>`
  comparado con `MessageDigest.isEqual` sobre los octetos (401 con `WWW-Authenticate: Firma`), la
  repetición (204 sin acción, o 409 si la primera sigue en curso) y el JSON (400). Un aviso cuenta
  como visto solo si lo que llegó al proveedor fue 2xx, también cuando la acción escribe la
  respuesta ella misma; si lanza, o si su respuesta no se puede mandar, es 500 y el reintento la vuelve a
  ejecutar. La ruta queda fuera de `Csrf` y de `idempotente()`, y no abre sesión. Un secreto de
  menos de 16 octetos lanza `IllegalArgumentException` al registrar (`PAG-015`).
- **Otro proveedor:** `aviso(camino, Firma.de(secreto).cabecera("Stripe-Signature")
  .tolerancia(Duration.ofMinutes(10)), accion)`. Cambia el nombre de la cabecera y la tolerancia;
  el formato y el contenido firmado son los mismos.
- **`idempotente()`** mira `Idempotency-Key` en `POST` y `PATCH`, después del middleware, de
  `@RequireAuth` y del enlace de argumentos, justo alrededor de la acción: un 401, 403 o 400 de
  esos pasos no gasta la clave. La identidad es `Authorization`, la cookie de sesión y el `id()`
  del principal que resolvió el autenticador. La huella es el método y el SHA-256 del camino, de
  la consulta y del cuerpo crudo, cada uno por separado; la acción puede volver a leer el cuerpo
  con `request().body()`. Si la acción empezó, la clave se
  gastó: su respuesta se guarda 24 h y se repite con cualquier estado, 4xx y 5xx incluidos, la
  devuelva, la lance o la dé un `@OnError`. Se repite con las cabeceras que puso la acción, `Location`
  entre ellas, y nunca `Set-Cookie` (`PAG-033`). Si Cero no puede formar la respuesta (un ciclo, más
  de 256 niveles en el JSON, un estado fuera de 100 a 599, una cabecera con caracteres de control),
  el 500 se guarda igual (`PAG-031`). Queda usada sin respuesta, y repetirla da 409, si cabeceras y
  cuerpo pasan de 64 KiB (`PAG-030`) o si la acción escribió ella misma en `c.response()`.
- **El almacén** es `Idempotencia`, y `idempotente(almacen)` pone uno compartido.
  `reservar(clave, huella, ficha)` inserta la marca en curso si no existe, en una sola operación
  atómica: devuelve `null` si la reserva es tuya o lo que ya había. `renovar` y `guardar`
  reciben la misma `ficha` y solo deben actuar si la entrada sigue siendo de ella. En uno compartido
  la marca debe durar `concesionMillis()` (30 s, se puede redefinir): Cero llama a `renovar` cada
  mitad de ese tiempo mientras la acción corre.
- **El de memoria**, `Idempotencia.enMemoria()`, admite 100 000 claves y la cuarta parte del montón, hasta 256 MiB. La marca en curso
  no vence: vive hasta que la acción termina, aunque pase `handlerTimeoutMillis`. Cada clave en
  curso aparta 64 KiB, así que caben unos 4000 cobros a la vez. Lleno, una clave nueva es 503 con
  `Retry-After: 60` antes de la acción, y nunca olvida una clave que todavía vale.
- **Si el almacén falla** antes de la acción, es 503 con `Retry-After: 60` y la acción no corre; si
  falla después, la respuesta se entrega igual y el fallo queda en el log.
- **El servidor de conformidad con pagos** es `cero.core.Conforme`, en las pruebas de `cero-core`:
  las rutas de `cero.http.Conforme` más `/pagos/aviso`, `/pagos/cobro`, `/pagos/protegido` y
  `/pagos/cuenta`, con CSRF activo en `/pagos/` salvo el cobro.

```bash
java -cp cero-http/target/classes:cero-core/target/classes:cero-core/target/test-classes cero.core.Conforme 8777
python3 ../spec/banco/pagos.py 127.0.0.1 8777
```

Un 413 dado sin leer el cuerpo cierra la conexión: `cero-http` responde con `Connection: close`,
cierra su mitad de escritura y descarta lo que llegue durante 2 s como mucho, para que el cliente
lea la respuesta en vez de un reinicio de la conexión.

## Estilo

- **`void main()` de instancia** (JEP 512, Java 25) en los programas que lanza `java` y que no
  son API publicada: las suites de pruebas, `ejemplo.App` y el `App` que genera `cero new`.
  `Nuevo`, `Migraciones` y `Packager` conservan `public static void main`: son clases públicas de
  `cero-launcher`, que está en Maven Central, y quitarles el método cambiaría su API binaria.
- **`var`** cuando el tipo se lee en la misma línea: un `new` o un *cast*. Si a la derecha hay una
  llamada cuyo tipo no se ve, el tipo se escribe.
- **`import`** en lugar de nombres calificados. Queda uno, donde el nombre choca: `java.sql.Date`
  junto a `java.util.Date` en `Json`. `RequestOverServlet` recorre las partes del servlet con
  `var` para no chocar con `cero.http.Part`.
- **Tablas en lugar de cadenas de `if` por tipo:** las conversiones de `Json`, los tipos de
  OpenAPI y lo que `Binder` inyecta sin anotación.
- **Sin comentarios.** La explicación vive en estos `LEEME.md`; `herramientas/comentarios.py`
  vigila que no vuelvan.
- **Sin dependencias** fuera del JDK en los cuatro módulos del núcleo.
