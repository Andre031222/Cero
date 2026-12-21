# ¿Está listo para producción?

**No todavía.** Y conviene decirlo con precisión, porque «no» a secas no ayuda: falta poco en
funcionalidad y bastante en confianza.

## Lo que sí está resuelto

- **1 747 aserciones de Java en verde** con PostgreSQL 16 y MySQL 8 de verdad, como en CI
  (`cd java && mvn -q install`): 483 en `cero-http`, 785 en `cero-core`, 344 en `cero-data`, 29 en
  `cero-test`, 35 en `cero-adapter-servlet`, 59 en `ejemplo` y 12 en `cero-launcher`. Sin motores
  `MotorTests` se omite —y lo dice— y `cero-data` se queda en 250, así que en local salen 1 653.
  Además, pruebas verdes en Rust, C++, Python (519, con TLS + ALPN y `h2spec` 146/146 sobre TLS),
  PHP, Go (186), C# (201) y TypeScript (201), con HTTP/2 (`h2spec` 145/146 y `ataques.py` 23/23) en
  los ocho y cero dependencias en el núcleo verificadas en cada corrida de CI. Medido en un Mac con arm64.
- Arranca en ~100 ms dentro de un contenedor y los tres jars del núcleo pesan 389 911 bytes en `0.9.0` (≈ 381 KiB, `ls -l java/cero-{http,core,data}/target/*.jar` tras `mvn -q install`). El resto de contendientes, medidos
  a la vez y en las mismas condiciones, tardan entre 4 y 13 veces más.
- El endurecimiento HTTP es explícito y está probado: rechaza cabeceras plegadas,
  `Content-Length` duplicado, `Content-Length` junto a `Transfer-Encoding`, `Host` ausente o
  duplicado, caracteres de control en las cabeceras de respuesta y path traversal en estáticos.
- TLS, techo de conexiones, timeout de handler y apagado ordenado están puestos.
- CORS, CSRF, rate limiting, validación, sanitizado y cabeceras de seguridad están puestos.
- Observabilidad mínima: métricas por ruta con percentiles, log y log de acceso.
- Autenticación: OAuth 2.0 / OIDC con PKCE y verificación real de firma, y PBKDF2 para
  contraseñas.
- **Corre en Linux en cada push**, con PostgreSQL y MySQL levantados, sobre la última JDK 25.

## El JDK mínimo

**Java 25, en la build más reciente que publique tu proveedor.** El 21 de octubre de 2026 OpenJDK
publicó el aviso de [CVE-2026-91403](https://openjdk.org/groups/vulnerability/advisories/2026-10-21)
(CVSS 9.1; el aviso lo sitúa en `security-libs/java.security`), y dice textualmente: *«The
affected versions are 27.0.1, 25.0.5, 21.0.13, 17.0.21, 11.0.32.1, 8u504, and earlier.»* Ni ese
aviso ni nada que se haya podido leer de Oracle nombra la versión que lo corrige.

Y hoy no hay una 25.0.x posterior entre la que elegir: a 1 de noviembre de 2026, lo último que
publica Temurin es la 25.0.5+8 (`api.adoptium.net`) y lo último de Homebrew, la 25.0.5.0.3. Así que
aquí no se fija un número que no existe. Usa la build más reciente de tu proveedor, vuelve a
mirar el aviso de OpenJDK, y actualiza en cuanto alguien publique una versión que diga traer la
corrección.

`./cero`, `cero.ps1` y los dos instaladores lo recuerdan con una nota, sin parar nada, cuando no se
puede confirmar que el JDK traiga la corrección: 25.0.5 o anterior, cualquier 26 —el aviso no habla
de esa línea— y 27.0.1 o anterior. Una reedición con un cuarto número —la `25.0.5.0.3` de
Homebrew, por ejemplo— también recibe la nota, que no dice que esté afectada sino que no se puede
saber; si tu proveedor dice que trae la corrección, puedes ignorarla. La integración continua
instala siempre la última 25 que publica Temurin.

## Lo que falta para poder decir que sí

Ordenado por lo que más pesa.

### 1. Nadie lo ha puesto en producción todavía

Ya hay una aplicación completa encima —`java/ejemplo`, una API JSON con validación, base de datos,
sesiones y CSRF, cubierta por 59 comprobaciones de punta a punta— y destapó cuatro huecos que la
lista de casillas no veía. Eso convierte «paridad» en algo verificado, no declarado.

Lo que sigue sin ocurrir es tráfico real: nadie ha desplegado esto y lo ha dejado correr semanas.
Y el sitio de referencia ya no depende de Tomcat.

**Criterio:** una aplicación pequeña en producción de verdad, con tráfico real, durante semanas.

### 2. HTTP/2 · **hecho**

Las tres puertas están abiertas: conocimiento previo, `Upgrade: h2c` y **ALPN sobre TLS**. Esa
última es la que importa — ningún navegador habla h2 en claro, así que sin ALPN el módulo entero
no llegaba a un navegador nunca. `curl` negocia h2 sobre https contra el servidor y responde.

Están la capa de tramas, HPACK completo, multiplexación de verdad —24 peticiones de 120 ms en
129 ms sobre una conexión—, control de flujo por conexión y por flujo, respuestas por `stream()`
saliendo en tramas según se escriben, CONTINUATION, trailers, SETTINGS negociados, PING,
RST_STREAM y GOAWAY con el código exacto que pide el RFC en cada caso.

Se verifica con **32 vectores del apéndice C del RFC 7541** para HPACK y **55 requisitos
numerados** en [spec/http2.md](../spec/http2.md), separando los que rompen la conexión de los que
solo cortan un flujo — confundirlos convierte una petición mal formada en una caída de todo lo que
ese cliente tuviera en vuelo.

Entre ellos, **las cuatro inundaciones conocidas del protocolo**: CONTINUATION sin fin
(CVE-2024-27316), Rapid Reset (CVE-2023-44487), amplificación por tramas de control y bombas de
expansión en HPACK. Ninguna es una entrada malformada —cada trama es válida por separado— así que
no las caza ningún control de sintaxis: hacen falta topes explícitos, y aquí están puestos y
probados.

Y desde octubre, lo aprendido de **HTTP/2 Bomb**, la familia de ataques publicada en junio de 2026
([HAProxy](https://www.haproxy.com/blog/haproxy-cve-2026-49975-http2-bomb)): tope de 256 campos
por bloque, el tope de lista que se anuncia es el que se aplica, plazo para el crédito de cada
trama que el goteo de `WINDOW_UPDATE` no reinicia, una inactividad que `PING` no reinicia, un
presupuesto de 32 MiB de respuestas en vuelo por conexión (`http2MaxEnVuelo`), que deja pasar
siempre una respuesta sola, y un tope de 10 MiB al cuerpo de la petición. Son `H2-050` a `H2-055`,
y [`spec/banco/ataques.py`](../spec/banco/ataques.py) los comprueba desde fuera.

**Lo que sigue faltando** está escrito allí: prioridad de escritura entre flujos. No impide usarlo.

Con esto, **«sin contenedor» deja de llevar nota al pie**: el proxy delante ya es una elección de
despliegue, no un requisito para que un navegador hable con Cero.

### 3. El parser HTTP es joven · **mitigado, no resuelto**

Tomcat lleva veinticinco años recibiendo tráfico hostil. Eso no se compensa con pruebas, pero sí
se puede acotar, y desde la última revisión hay tres cosas que antes no estaban:

- **`h2spec` en integración continua.** La suite de conformidad de HTTP/2 del ecosistema, escrita
  por otros. La primera corrida dio **124 de 146**: veintidós fallos que las pruebas propias no
  veían. Hoy pasa 145, y el que falta está explicado en [spec/http2.md](../spec/http2.md).
- **Ruido dirigido contra los dos parsers.** 1 200 entradas malformadas por corrida —peticiones
  HTTP/1.1 rotas por un sitio al azar, tramas de h2 con tipos y longitudes inventados, y bytes
  puros detrás de un preámbulo válido—. El criterio no es qué contesta: es que después de todas
  siga atendiendo.
- **Las cuatro inundaciones conocidas de HTTP/2**, con tope y prueba.

Lo escrito arriba sigue valiendo: **esto lo encontró alguien que buscó, no saltó solo.** La
diferencia entre un parser joven y uno maduro es el tráfico real, y eso no se acelera.

**Lo que falta:** una auditoría externa. Los once hallazgos de la 0.3.0 salieron de un lector que
no lo había escrito, y eso no se sustituye leyéndolo uno mismo.

### 4. `cero-data` contra motores reales · **hecho**

Los 47 casos de `MotorTests` corren contra **H2, PostgreSQL 16 y MySQL 8** en Docker: claves
generadas, decimales exactos, booleanos, fechas, paginación con `LIMIT`/`OFFSET`, alias en
mayúsculas, transacciones confirmadas y deshechas, repositorios e inserción por lotes. Los tres
motores pasan la misma batería.

Encontró un fallo real: `Row.as()` ignoraba `@Column`, así que un record anotado devolvía ese
campo en `null` — mientras que `Repository`, que sí lo respetaba, funcionaba. Dos caminos que
debían coincidir y no coincidían. Corregido haciendo que ambos usen el mismo resolutor de nombres.

**Pendiente aquí:** SQL Server y Oracle, y el comportamiento ante caída y reconexión del motor.

### 5. Los números de rendimiento · **medidos, y no dicen lo que se creía**

Los 94 610 rps de la medición casera no valían: cliente y servidor en la misma máquina, con `ab`,
sin aislamiento. Ya están sustituidos por una corrida del harness con Cero como sexto
contendiente, `/plaintext`, `/json` y `/db`, 5 repeticiones de 30 s y cero errores
([cómo se mide](../benchmarks/results/LEEME.md)).

Lo que sale de ahí, sin adornos:

- **Arranque: 106 ms.** El siguiente es Javalin con 451: una ventaja de categoría, no de matiz.
- **Memoria: 136,4 MB de RSS, la más baja de las seis.** Micronaut, el segundo, gasta 201.
- **Throughput: primero en los tres endpoints.** `/plaintext` 26 425, `/json` 25 431 y `/db`
  25 931. `/db` es el que mide el framework haciendo trabajo de verdad.
- **Imagen: 110,3 MB**, segunda por 0,2 MB. La base JRE domina el tamaño.

**Criterio que sigue abierto:** repetir la corrida con su propio `ENV.md` que describa el entorno.
El `ENV.md` que hay describe Docker Desktop sobre macOS; de la virtualización de las demás corridas
no se afirma nada. Los números relativos dentro de una corrida valen, los absolutos no son citables.

**Sobre el RSS:** era el punto flojo —298 MB— y resultó ser un fallo, no un peso. El vigilante
programaba una tarea por petición que al cancelarse no salía de la cola; con eso corregido bajó a
136,4 MB. Sigue por encima de la meta absoluta de 120 MB, pero ya es el más bajo de los seis.

### 6. Sin escaneo de dependencias · **hecho**

El núcleo no distribuye ninguna, pero las de prueba —los tres drivers JDBC— se compilan y se
ejecutan en la máquina de quien construya el proyecto. Ahora CI inventaría lo que se declara en
cada corrida y, en los cambios propuestos, la revisión de dependencias falla ante una
vulnerabilidad de severidad alta.

### 7. Las pruebas adversariales son ráfagas, no maratones · **parcialmente hecho**

`HostileTests` ya cubre lo que faltaba en ráfaga: conexiones lentas que caducan, 20 sockets mudos
a la vez, `Content-Length` que miente, un chunk de 4 GB declarado, 15 clientes cortando a media
respuesta, 1000 peticiones simultáneas comprobando que ninguna respuesta se mezcla con otra, y 24
entradas malformadas —bytes nulos, `Content-Length` negativo y de 20 dígitos, 500 cabeceras, ruta
de 20 KB, `Host` de 50 KB— sin una sola excepción ni 5xx inesperado.

Lo que sigue faltando es el eje del **tiempo**: nada corre más de unos segundos, así que una fuga
de memoria o de descriptores no tendría cómo aparecer.

**Hecho en parte.** `benchmarks/carga-sostenida.sh` mantiene tráfico continuo y muestrea RSS,
descriptores e hilos. Una corrida de 30 minutos con 64 conexiones: RSS de 382,6 a **374,4 MB**
—bajó—, descriptores clavados en 99 e hilos en 44. Sin fuga.

**Lo que falta:** días, no minutos, y con conexiones hostiles mezcladas.

### 8. Huecos operativos conocidos

| Hueco | Impacto |
|---|---|
| Sin auditoría de accesos | hay log de acceso, pero no un rastro inmutable de quién hizo qué |
| Sin HTTP/2 | lo absorbe el proxy inverso que igualmente conviene poner delante |

Se han ido de esta lista, y con prueba cada uno: log de acceso, métricas, WebSocket, caché, bus
de eventos, **rangos en estáticos**, **recarga de certificado TLS sin reiniciar** y **almacén de
sesiones compartido** para varias instancias.

En un contenedor, `listen()` atiende solo en `127.0.0.1` y nadie de fuera llega: hay que poner
`.host("0.0.0.0")` o `server.host = 0.0.0.0`.

## Cuánta memoria darle

**Ponle un tope de montón.** Sin él la JVM toma el 25 % de la memoria de la máquina y no la
devuelve mientras haya carga, y el proceso aparenta gastar mucho más de lo que necesita.

Medido el 25 de septiembre de 2026, con once cabeceras de navegador y 64 conexiones:

| `-Xmx` | RSS en el pico | Peticiones por segundo |
|---|---|---|
| 256 MB | 194 MB | 4 200 |
| 96 MB | 142 MB | 4 133 |
| 64 MB | **131 MB** | 4 133 |
| 48 MB | **118 MB** | 4 200 |

**Con 48 MB el rendimiento no se mueve y el RSS baja un 39 %.** La recomendación para una
aplicación pequeña es:

```bash
java -Xmx64m -jar mi-app.jar
```

### Por qué el RSS parece tan alto sin eso

Conviene entender el número antes de asustarse con él, porque la mayor parte no es tuya:

| | |
|---|---|
| Lo que la aplicación **retiene** de verdad | **2,5 MB** |
| Montón en uso bajo carga | 16 MB |
| Montón **comprometido** con `-Xmx256m` | 256 MB |
| La JVM vacía, antes de tu código | 57 MB |
| RSS tras 25 s en reposo | 86 MB |

G1 hace crecer el montón hasta el tope que le des porque crecer es barato, y lo devuelve cuando
el proceso queda ocioso. Así que el RSS bajo carga mide sobre todo **cuánto le has permitido
tomar**, no cuánto necesita.

Si necesitas que devuelva antes, `-XX:G1PeriodicGCInterval=5000` lo hace, aunque en nuestras
medidas la diferencia fue pequeña: 86 MB contra 80.

### Y el recolector, que cuesta más de lo que parece

Con `-Xmx64m`, el desglose de memoria nativa dice esto:

| | Comprometido |
|---|---|
| Montón | 64,0 MB |
| **Estructuras de G1** | **52,9 MB** |
| Código compilado | 8,5 MB |
| Pilas de hilos | 2,0 MB |
| Clases | 0,4 MB |

G1 reserva sus tablas de recordatorio y mapas de marcado en proporción al montón **reservado**, y
en montones pequeños esa proporción pesa: casi tanto como el montón que administra.

Un recolector más simple no las necesita. Medido a carga real, 64 conexiones y 28 000 peticiones
por segundo:

| | RSS | rps | Pausas | Máx | Total |
|---|---|---|---|---|---|
| G1, `-Xmx64m` | 127 MB | 29 282 | 25 | 1,6 ms | 20 ms |
| SerialGC, `-Xmx64m` | 115 MB | 28 513 | 47 | 2,9 ms | 28 ms |
| SerialGC, `-Xmx32m` | 110 MB | 28 428 | 102 | 3,0 ms | 44 ms |

**Cuándo usar cuál:**

- **G1 y `-Xmx64m`** es el valor por defecto y el que recomienda esta guía: mejor rendimiento y
  las pausas más cortas.
- **SerialGC** si la memoria manda más que los últimos milisegundos: 12 MB menos a cambio de un
  2,6 % de rendimiento y el doble de pausas, que siguen por debajo de 3 ms.

```bash
java -Xmx64m -XX:+UseSerialGC -jar mi-app.jar
```

Conviene medirlo en tu carga antes de fijarlo: estas cifras son de un servicio pequeño con poca
retención, y un servicio que guarde mucho en memoria se comporta distinto.

### Lo que no funciona, para que no lo intentes

Bajar el ritmo de asignación **no** baja el RSS por sí solo. Lo medimos: una reducción del 40 %
en octetos asignados dejó el pico igual, 203 MB contra 194. G1 decide crecer por sus propias
heurísticas, y un 40 % menos no le hizo cambiar de opinión. Reducir asignación es bueno por otros
motivos —menos pausas, menos presión— pero para el RSS el que manda es el tope.

## Cómo llegar

En orden, porque cada paso informa al siguiente. Tachado lo que ya está:

1. ~~Migrar métricas y logger~~ — hecho, con log de acceso incluido.
2. ~~Correr `cero-data` contra PostgreSQL y MySQL reales~~ — hecho, y encontró un fallo.
3. ~~Fuzzing dirigido del parser~~ — hecho; falta el banco de **conformidad** HTTP/1.1.
4. ~~Correr la suite en Linux~~ — hecho, en cada push, sobre JDK 25.
5. ~~Levantar el sitio de referencia en standalone~~ — hecho.
6. Repetir el benchmark con su propio `ENV.md`, sin afirmar nada que ese archivo no diga.
7. Prueba de carga sostenida con conexiones hostiles.
8. Elegir **una** app pequeña y de bajo riesgo, ponerla en producción detrás de un proxy inverso,
   y dejarla correr semanas antes de mover nada importante.

## Una recomendación

Aunque todo lo anterior se cumpla, el primer despliegue debería ir **detrás de nginx o Caddy**, no
expuesto directo. El proxy absorbe TLS, slowloris, HTTP/2 y el log de acceso — que son justo los
cinco puntos donde Cero es más joven. Cuando lleve meses de tráfico real, se discute quitarlo.
