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
  como visto solo si la acción respondió 2xx; si lanza, es 500 y el reintento la vuelve a
  ejecutar. La ruta queda fuera de `Csrf` y de `idempotente()`, y no abre sesión. Un secreto de
  menos de 16 octetos lanza `IllegalArgumentException` al registrar (`PAG-015`).
- **Otro proveedor:** `aviso(camino, Firma.de(secreto).cabecera("Stripe-Signature")
  .tolerancia(Duration.ofMinutes(10)), accion)`. Cambia el nombre de la cabecera y la tolerancia;
  el formato y el contenido firmado son los mismos.
- **`idempotente()`** mira `Idempotency-Key` en `POST` y `PATCH`, después del middleware y justo
  alrededor de la acción. La clave vale dentro de `Authorization` y la cookie de sesión. Guarda
  24 h toda respuesta de la acción con estado menor que 500, también un 4xx que la acción lanza
  como `HttpException` (el 400 de un JSON roto incluido). Un 5xx o cualquier otra excepción de la
  acción libera la clave. Lo rechazado por el middleware (`Csrf`, `RateLimit`, guardias) y una
  clave mal formada no la tocan. Si la acción terminó y Cero no puede formar la respuesta (un
  ciclo en el JSON), es 500 y la clave queda usada (`PAG-031`). Una respuesta de más de 1 MiB se
  entrega sin guardarse, se anota en el log sin la clave, y repetirla da 409 (`PAG-030`). Se
  guardan el estado, `Content-Type` y el cuerpo; nunca `Set-Cookie` (`PAG-033`). Las redirecciones
  no se guardan.
- **El almacén** es `Idempotencia`: `reservar` (insertar si no existe, atómico), `guardar` y
  `liberar`. `idempotente(almacen)` pone uno compartido. El de memoria, `Idempotencia.enMemoria()`,
  admite 100 000 claves y 64 MiB; lleno, una clave nueva es 503 con `Retry-After: 60`, y nunca
  olvida una clave que todavía vale.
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
