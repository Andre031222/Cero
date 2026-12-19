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
