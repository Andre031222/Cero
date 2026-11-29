# Empezar en Java

La misma API pequeña que en los otros lenguajes. Hace falta Java 25 o posterior y Maven; Cero no
trae nada más consigo.

| Petición | Respuesta |
|---|---|
| `GET /` | `{"hola":"mundo"}` |
| `GET /saludo/{nombre}` | `{"saludo":"hola, <nombre>"}` |
| `POST /eco` | el JSON recibido; si no es JSON, 400 |

Escucha en el puerto de `PUERTO`, o en el 8080, y solo en `127.0.0.1`, la propia máquina. Para
atender en todas las interfaces —otra máquina, un contenedor—, `.host("0.0.0.0")` antes de
`listen()`.

## Instalar

El ejemplo usa la forma corta de la `0.9.0`, que todavía no se ha publicado: el repositorio está en
`0.9.0-SNAPSHOT`, y el `pom.xml` de esta carpeta depende de ella. Con el repositorio clonado:

```bash
cd java && mvn -q install -DskipTests
cd ../ejemplos/java && mvn -q package
```

El primer paso deja la `0.9.0-SNAPSHOT` en `~/.m2`, con otro número que la publicada, así que no la
tapa. `./cero verificar` y la integración continua compilan el ejemplo así.

**La `0.8.0` de Maven Central** no tiene `listen()`, ni las rutas en `Cero`, ni `json()`, ni
`variable()`. Con ella, la misma aplicación es la forma larga:

```xml
<dependency>
    <groupId>dev.ginit.cero</groupId>
    <artifactId>cero-core</artifactId>
    <version>0.8.0</version>
</dependency>
```

```java
Cero.app()
        .host("127.0.0.1")
        .port(Integer.parseInt(System.getenv().getOrDefault("PUERTO", "8080")))
        .routes(r -> r.get("/saludo/{nombre}", c -> Map.of("saludo", "hola, " + c.pathVariable("nombre"))))
        .start()
        .await();
```

En la `0.9.0`, `routes(...)` y `pathVariable(...)` siguen compilando, marcados `@Deprecated`, y
salen en la 1.0 ([`docs/versiones.md`](../../docs/versiones.md)). `start()` se queda, igual que en la
`0.8.0`: arranca sin esperar, en `0.0.0.0` y en el 8080 si no se le dice otra cosa, y no lee
`PUERTO`.

## El ejemplo

[`src/main/java/App.java`](src/main/java/App.java) entero. Es un archivo fuente compacto de Java
25: sin clase, sin paquete, y con `java.util` ya importado.

```java
import cero.core.Cero;
import cero.core.Result;

void main() {
    Cero.app()
            .get("/", c -> Map.of("hola", "mundo"))
            .get("/saludo/{nombre}", c -> Map.of("saludo", "hola, " + c.variable("nombre")))
            .post("/eco", c -> Result.json(c.json()))
            .listen();
}
```

- Las rutas van encadenadas en `Cero.app()`, sin armar un enrutador aparte.
- `listen()` arranca y espera: toma el puerto de `PUERTO`, o 8080, y atiende en `127.0.0.1`. Lo
  que la aplicación diga con `.port(...)`, `.host(...)`, `.options(...)`, `server.port` o
  `server.host` manda sobre eso.
- Una acción que devuelve un `Map` sale como JSON.
- `c.json()` lee el cuerpo como JSON. Si no lo es, la petición recibe 400 sin que la aplicación
  escriba un `try`. `Result.json` hace falta en `/eco` porque el cuerpo puede ser un escalar: una
  cadena devuelta a secas sale como texto y `null`, como 204, y el eco tiene que devolver `"hola"`
  y `null` tal cual.
- `c.variable("nombre")` es la variable `{nombre}` de la ruta.

Los controladores con anotaciones (`@Route`, `@Get`) siguen ahí para cuando la aplicación crezca.

## Arrancarlo

```bash
mvn -q package
java -jar target/ejemplo.jar
curl 127.0.0.1:8080/saludo/ana
curl -d '{"a":1}' 127.0.0.1:8080/eco
```

En PowerShell:

```powershell
mvn -q package
$env:PUERTO = 9000; java -jar target/ejemplo.jar
Invoke-RestMethod 127.0.0.1:9000/eco -Method Post -Body '{"a":1}'
```

`package` deja `cero-core` y `cero-http` en `target/lib`, al lado del jar, y el manifiesto los
nombra; por eso basta `java -jar`.

## Prueba de punta a punta

```bash
java pruebas/PuntaAPunta.java
```

Arranca `target/ejemplo.jar` en un puerto libre de 127.0.0.1 y comprueba las tres rutas, el 400 de
`/eco` y el eco exacto de un JSON que no es un objeto: `"hola"`, `null`, `3`, `true`, `[]`, un entero que no cabe en un `long`
(`12345678901234567890`) y un número que no cabe en un `double` (`1e400`). Solo
usa el JDK.

## Memoria

En reposo, recién arrancado y sin ninguna petición, medido tres veces seguidas el 2026-11-11 en
macOS 26.6 sobre arm64 (32 GB), con OpenJDK 25.0.5:

| Opciones de la JVM | Memoria residente |
|---|---|
| ninguna | 58 464, 59 520 y 58 608 KiB, unos **57 MiB** |
| `-Xmx64m -XX:+UseSerialGC`, lo que propone [`docs/produccion.md`](../../docs/produccion.md) cuando manda la memoria | 57 360, 56 624 y 57 312 KiB, unos **56 MiB** |

```bash
PUERTO=18600 java -jar target/ejemplo.jar >/dev/null & P=$!; sleep 1; ps -o rss= -p $P; kill $P
PUERTO=18600 java -Xmx64m -XX:+UseSerialGC -jar target/ejemplo.jar >/dev/null & P=$!; sleep 1; ps -o rss= -p $P; kill $P
```

En reposo casi no hay diferencia: lo que ocupa es la propia JVM, y el montón apenas se ha tocado.
Las opciones pesan con carga, que es donde `docs/produccion.md` las mide. Son mediciones en una sola
máquina.
