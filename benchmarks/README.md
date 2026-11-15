# Benchmarks de Cero

Protocolo y herramientas para medir **Cero** frente a **Spring Boot, Quarkus, Micronaut, Javalin,
Helidon, Vert.x y Jooby** de forma reproducible: tamaño, arranque, memoria, throughput y latencia,
con una metodología descrita y sin herramientas externas de carga, porque el generador está en JDK
puro. Cada framework se construye como una imagen Docker con los mismos límites de CPU y RAM, se
mide y se descarta.

> No publiques números de un portátil de desarrollo con IDE o navegador abiertos. Para las cifras
> de publicación, [`RUN-ON-LINUX.md`](RUN-ON-LINUX.md).

---

## 1. Qué se mide

| Métrica | Definición | Cómo |
|---|---|---|
| **Tamaño de imagen** | MB de la imagen que se despliega, **con el servidor y el JRE base** | `docker/bench.sh` |
| **Dependencias runtime** | Nº de JARs de terceros en el classpath de ejecución | conteo del árbol de dependencias |
| **Arranque en frío** | ms desde `docker run` hasta el primer `200` en `/plaintext` | `docker/bench.sh` |
| **Memoria (RSS)** | RSS del contenedor en estado estacionario (`docker stats`) | `docker/bench.sh` |
| **Throughput** | req/s sostenidos, ventana de medición tras warmup | `load/LoadClient` |
| **Latencia** | media y p50/p90/p95/p99 (ms) bajo la misma carga | `load/LoadClient` |

Endpoints canónicos, idénticos en todos los frameworks:

- `GET /plaintext` → `text/plain` con el cuerpo `OK`.
- `GET /json` → `application/json` con `{"message":"hello","n":42}`.
- `GET /db`, con `BENCH_DB=1` → `SELECT id,title,body FROM note WHERE id=?` sobre H2 en memoria
  sembrada con 1000 filas, y el resultado en JSON.

## 2. Por qué el tamaño se compara de una sola forma

Cero trae su propio servidor HTTP: el artefacto que se despliega ya incluye todo lo necesario
para atender peticiones, y los uber-JAR de los demás también. La comparación es directa
—**desplegable contra desplegable**— y no necesita la doble contabilidad que hace falta cuando un
framework deja el servidor fuera del artefacto como dependencia `provided`. El tamaño de imagen
incluye el JRE base, el mismo para todos salvo Cero (ver §5).

## 3. Entorno (rellenar al ejecutar)

```
CPU:            <modelo, núcleos/hilos>
RAM:            <GB>
SO:             <distro/versión, kernel>
JDK:            <vendor + versión>   (mismo para todos)
Aislamiento:    sin GUI, sin otros servicios; governor=performance
Cliente/carga:  misma máquina (loopback) o máquina dedicada en LAN (preferido)
Repeticiones:   N=5 corridas por métrica; se reporta mediana + [min,max]
Warmup:         5 s (carga) / descartar 1ª corrida (arranque)
```

## 4. Herramienta de carga (JDK puro, sin dependencias)

```bash
cd load && javac LoadClient.java
java LoadClient <url> <conexiones> <segundos> [warmupSegs]
java LoadClient http://localhost:8080/plaintext 64 30 5
```

Imprime una línea CSV: `url,conns,durSecs,requests,errors,non2xx,rps,meanMs,p50,p90,p95,p99`. Antes
de medir calienta `warmupSegs` segundos para que el JIT llegue a estado estacionario.

En la misma carpeta, `CargaReal` manda las 11 cabeceras de un navegador en vez de 3, que es lo que
ejercita el parseo de cabeceras (`java CargaReal.java <conexiones> <segundos>`, contra el puerto
8777); `Ociosas` lo usa `memoria-ociosas.sh` y `Subida` mide la subida de cuerpos grandes.

## 5. Apps de referencia

Están en [`docker/apps/`](docker/apps/), con sus versiones fijadas y su Dockerfile:

| Framework | Versión | Runtime |
|---|---|---|
| **Cero** | la de `java/pom.xml` | servidor propio, un hilo virtual por conexión |
| Spring Boot | 3.3.4 | Tomcat embebido |
| Quarkus | 3.11.3 (JVM) | fast-jar |
| Micronaut | 4.10.16 | Netty |
| Javalin | 6.3.0 | Jetty |
| Helidon SE | 4.5.5 | Helidon Níma (hilos virtuales) |
| Vert.x | 5.2.0 (+ `vertx-web`) | Netty, event loop |
| Jooby | 4.5.4 | Netty |

- Entre Spark Java y Jooby se eligió **Jooby**: Spark Java sigue en 2.9.4 (julio de 2022) y no
  tiene versiones nuevas, mientras que Jooby publica releases de forma habitual.
- **Vert.x** sirve `/db` con `blockingHandler` (pool de workers). JDBC es bloqueante y ponerlo en
  el event loop no sería el uso idiomático del framework; `/plaintext` y `/json` sí van en el
  event loop.
- **Jooby** devuelve `text/plain;charset=utf-8` en `/plaintext`; el cuerpo es el mismo `OK`.
- **`Db.java` es idéntica en los ocho** salvo la línea `package`: mismo motor (H2), mismo pool
  (`org.h2.jdbcx.JdbcConnectionPool`), misma consulta, mismas 1000 filas y JDBC plano. Lo medido
  sigue siendo el coste de atender la petición en cada framework, con un viaje de SQL real en la
  ruta, y no una diferencia entre ORMs o serializadores. Añade una sola dependencia, el driver H2.
  Spring Boot desactiva su autoconfiguración de datasource para que H2 sea solo una biblioteca.
- **Base de las imágenes.** Todas usan `eclipse-temurin:21-jre` menos Cero, que va sobre
  `eclipse-temurin:25-jre` porque necesita JDK 25. Es una diferencia real de la corrida y conviene
  tenerla presente al leer arranque y RSS.
- **La versión de Cero** sale de `java/pom.xml` al construir, no de un número escrito a mano:
  fijarla fue justo lo que dejó a Cero fuera de la tabla durante días. Por eso su imagen se
  construye con la raíz del repositorio como contexto, como hace `bench.sh`
  (`docker build -f benchmarks/docker/apps/cero/Dockerfile .`): compila e instala `cero-http` y
  `cero-core` desde `java/` y después la app, con `-Dcero.version` igual al del `pom.xml` raíz.
- **Quarkus nativo** (`Dockerfile.native`, con `BENCH_NATIVE=1`) se compila con Mandrel y
  `-Dquarkus.native.enabled=true`, porque su `pom.xml` no define el perfil `native` y el atajo
  `-Dnative` se ignoraría. Va con `-B` y sin `-q` para que se vean los errores de `native-image`;
  el build tarda de 5 a 10 minutos.

## 6. Protocolo de ejecución

Hace falta Docker en marcha y un JDK en el host para `LoadClient`. Un solo comando construye las
ocho imágenes, las mide una por una y escribe la tabla:

```bash
cd benchmarks/docker
./bench.sh                           # conns=64, dur=20s, reps=3 (por defecto)
BENCH_DB=1 ./bench.sh 64 30 5        # con /db; 64 conexiones, 30 s, 5 repeticiones
BENCH_CPUS=4 BENCH_MEM=2g ./bench.sh
BENCH_PORT=18080 ./bench.sh          # si el 8080 está ocupado
./bench.sh --tabla                   # rehacer la tabla sin volver a medir
```

Variables: `BENCH_CPUS`, `BENCH_MEM`, `BENCH_PORT`, `BENCH_CPUSET` (fija el contenedor a unos
núcleos), `BENCH_CLIENT_CPUS` (fija el cliente a otros con `taskset`, **solo Linux**), `BENCH_DB=1`
(añade `/db`) y `BENCH_NATIVE=1` (añade Quarkus nativo).

Escribe `results/raw-docker.csv`, una fila por corrida (framework, imagen, arranque, RSS,
endpoint, rps, percentiles), y `results/RESULTS-docker.md`, la tabla con la mediana por framework
y endpoint. Si una imagen no construye o no arranca, lo registra con sus logs y sigue con las demás.

- **Sin tope de montón, la columna de RSS no mide el framework.** Con `--memory=1g` la JVM se fija
  un máximo del 25 % y quien asigna más por petición lo llena. Medido: Cero subía 32 MB por
  repetición hasta estancarse en 401 MB, y con `-Xmx96m` servía el mismo tráfico un 4 % más rápido
  en 176 MB. No era una fuga sino un montón sin acotar. Con el mismo tope para todos la columna
  vuelve a comparar frameworks.
- **Se mide contra la IP del contenedor, no contra el puerto publicado.** Con `-p` el tráfico pasa
  por el reenvío de Docker y ese es el techo: 76 452 rps por el puerto publicado contra 94 212
  yendo a la IP, con la CPU del servidor al 74 % en el primer caso.
- **`--tabla`** toma los parámetros del propio CSV, no de los argumentos, para que la tabla
  describa lo que se midió.
- **Validez.** Cualquier error o respuesta no-2xx invalida la medición y el guion sale con código
  distinto de cero. `set -e` no se usa: mataba el banco entero si un solo `docker run` fallaba.
- Los guiones sueltos que había antes —arranque, memoria, tamaño y carga por separado, a mano y
  por framework— se retiraron: `bench.sh` hace las cuatro cosas en condiciones idénticas para
  todos, que era justo lo que a mano no se podía garantizar.

Barridos recomendados de concurrencia: `1, 8, 32, 64, 128, 256` conexiones (curva de
throughput/latencia), 30 s por punto, 5 s de warmup.

Para la carga larga, que es otra pregunta:

```bash
./carga-sostenida.sh 30 64           # 30 minutos vigilando RSS y descriptores
```

Las pruebas hostiles son ráfagas de segundos y ahí no aparece una fuga. `carga-sostenida.sh
[minutos] [conexiones]` manda tráfico continuo y muestrea RSS y descriptores abiertos; lo que se
busca es una recta plana. `memoria-local.sh` y `memoria-ociosas.sh` miden, sin contenedor, la
asignación por petición y la memoria de las conexiones ociosas; sus cifras están en
[`docs/versiones.md`](../docs/versiones.md).

## 7. Resultados

Se consolidan en [`results/`](results/LEEME.md), con el CSV crudo por corrida al lado. Una tabla
sin su CSV no es un resultado: es un recuerdo.

## 8. Amenazas a la validez

- **Docker Desktop** (Windows/macOS) corre el motor en una VM: los números **relativos** son
  justos, porque las condiciones son idénticas, y los **absolutos** difieren de un Linux nativo.
- **Steady-state del JIT**: sin warmup, HotSpot penaliza a la JVM; por eso se descarta el warmup.
- **Carga en loopback**: satura el mismo host; para números finales, cliente en máquina aparte.
- **AOT vs JIT**: Quarkus y Micronaut pueden compilarse a nativo (GraalVM), lo que cambia
  radicalmente arranque y memoria; indicar el modo (JVM o nativo) de cada corrida.
- **Paridad de endpoints**: los tres endpoints deben ser idénticos en semántica y salida.
