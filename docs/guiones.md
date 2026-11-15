# Guiones y integración continua

Ningún guion lleva comentarios: ni `cero`, ni el YAML de CI, ni los instaladores que se sirven en
`cero.ginit.dev`, ni los que rehacen las imágenes ([`imagenes/LEEME.md`](imagenes/LEEME.md)). Lo
que explicaban está aquí.

## La orden `cero`

`cero` (macOS y Linux) y `cero.ps1` (Windows, llamado desde `cero.cmd`) ofrecen la misma lista de
órdenes: `new`, `run`, `test`, `package`, `fatjar`, `install`, `dist`, `clean`, `cache`, `status`,
`migraciones`, `migrar`. Solo necesitan Maven y un JDK 25. Las órdenes van en inglés; las de antes
(`correr`, `probar`, `instalar`…) siguen valiendo como alias y no se anuncian. El idioma de los
mensajes sale de `CERO_LANG` y, si no está, del entorno; sin traducción cae al castellano.

- **Java 25 y no 21.** El pom compila con `release 25`; dejar pasar un 21 solo cambia el mensaje
  por el de `javac`, que no dice qué hacer.
- **`dist`.** Arma el código fuente sin `target/` y sin la web, en `dist/`. Compila primero desde
  cero, porque la compilación incremental publicó una vez un paquete que no compilaba en una
  instalación limpia. Después desempaqueta lo armado y corre sus pruebas: se prueba lo que se
  entrega, no el repositorio. `COPYFILE_DISABLE` evita los `._archivo` del `tar` de macOS, y se usa
  `jar` en vez de `zip` porque el JDK ya está.
- **`migraciones --verificar`.** Aplica el lote entero sobre una base vacía y desechable. Usa las
  clases recién compiladas, no los jar de `target/`, donde conviven versiones viejas. El driver lo
  pone quien llama con `CERO_JDBC_JAR`; si no, se usa el H2 de `~/.m2`.
- **`migrar`.** Exige un árbol de git limpio: el propio git es la copia de seguridad (`git diff`
  enseña todo y `git checkout .` lo deshace). En PowerShell, `git` va dentro de un `try` porque
  desde la 7.4 un código distinto de cero en una orden nativa aborta el guion; que la aplicación no
  esté en git no es un error, solo significa que no hay red de seguridad.
- Python solo lo pide `migrar`.

## Los instaladores

[`instalar.sh`](instalar.sh) (macOS y Linux) y [`instalar.ps1`](instalar.ps1) (Windows) son los
que sirve `cero.ginit.dev` como texto plano, para poder leerlos antes de correrlos:

```bash
curl -fsSL https://cero.ginit.dev/instalar | sh
curl -fsSL https://cero.ginit.dev/instalar | sh -s -- --con-pruebas
irm https://cero.ginit.dev/instalar.ps1 | iex
& ([scriptblock]::Create((irm https://cero.ginit.dev/instalar.ps1))) -ConPruebas
```

Hacen lo mismo, en ocho pasos:

1. **Lo que hace falta.** Detectan el sistema, la arquitectura y el gestor de paquetes, y exigen
   `curl`, `tar`, Java 25 o superior y Maven. Si falta algo, dan la orden concreta para instalarlo
   en ese sistema, no una lista de posibilidades. Avisan si el JDK no lleva la corrección de JSSE.
2. **Qué versión.** Piden `<base>/version` y rechazan lo que no sean dígitos y puntos.
3. **Bajarlo.** `cero-<versión>.tar.gz` (en Windows, el `.zip`) de `<base>/estaticos/`.
4. **Comprobar la huella.** Comparan el `sha256` del paquete con `<base>/estaticos/<paquete>.sha256`
   y paran si no coincide. Si la máquina no tiene con qué calcularlo, lo avisan.
5. **Extraer** en `~/.cero/cero-<versión>` (`%LOCALAPPDATA%\Cero` en Windows).
6. **Compilar** con `mvn install`, que deja los artefactos en `~/.m2`; sin pruebas, salvo que se
   pida `--con-pruebas` / `-ConPruebas`.
7. **Dejar la orden a mano.** Un `cero` en `~/.local/bin` (`cero.cmd` en la carpeta `bin` de la
   instalación, en Windows) que llama siempre a la versión en uso, por el enlace `actual`. En
   Windows se añade esa carpeta al `PATH` del usuario; en macOS y Linux, si no está en el `PATH`, se
   dice qué línea poner en qué perfil.
8. **Comprobar que sirve** con `cero estado`.

No piden contraseña ni administrador y no escriben fuera de la carpeta personal. `--detectar` /
`-Detectar` enseña qué sistema, arquitectura y Java ven, y termina; `--sin-color` / `-SinColor`
da salida plana. Sin terminal, con `NO_COLOR`, con `TERM=dumb` o en CI no escriben ni un escape, y
los glifos solo salen si la consola sabe pintar UTF-8. El idioma sale de `CERO_LANG` o del entorno,
con el castellano de respaldo. `CERO_BASE`, `CERO_HOME` y, en macOS y Linux, `CERO_BIN` cambian
de dónde bajan, dónde extraen y dónde dejan la orden. La versión tiene que ser solo dígitos y
puntos, así que una `-SNAPSHOT` no se puede instalar así.

## Integración continua

[`.github/workflows/pruebas.yml`](../.github/workflows/pruebas.yml) tiene un trabajo por cosa que
se juzga:

- **`comentarios`:** `herramientas/comentarios.py --verificar` debe dar cero en el código Java,
  Rust, C++ y Python, también el de `benchmarks/`, `spec/banco/` y `docs/imagenes/`. Los guiones
  (`.sh`, `.ps1`, `.cmd`, `cero`), el YAML de CI, los `Dockerfile` y los `pom.xml`, `.toml` y
  `CMakeLists.txt` los mira `herramientas/verificar-orden.sh`, que es la línea «orden» de
  `./cero verificar`.
- **`nucleo` (Java).** Corre en Linux con PostgreSQL y MySQL reales. Sin las bases, `MotorTests` se
  omite en silencio y la corrida miente por omisión, así que un paso falla si algún motor quedó sin
  alcanzar. La matriz tiene solo JDK 25 porque el `javac` de 21 no acepta un objetivo mayor que el
  suyo; queda la matriz por si hay que sostener más de una versión. Se usa `pipefail` porque el
  shell de Actions es `bash -e` y sin él un `mvn` en rojo quedaría tapado por el `tee`. Se hace
  `install` y no `test` porque los pasos siguientes piden los artefactos por módulo.
- **h2spec.** Es la suite de HTTP/2 escrita por otros: las pruebas propias comprueban lo que se nos
  ocurrió, esta lo que dice el RFC. La primera pasada encontró 22 fallos que las propias no veían.
  El caso 3.5.2 no aplica: manda `INVALID CONNECTION PREFACE`, que en un puerto compartido con
  HTTP/1.1 es un método inexistente y la respuesta correcta es 501, no un GOAWAY; asume un puerto
  dedicado a h2c. Se lee la línea de totales de h2spec y no se cuentan las «×», porque cada fallo
  sale dos veces.
- **Rust y C++.** Pasan por los mismos jueces que Java y en el mismo sitio. Entran en CI desde el
  primer hito: tenerlas verdes en el portátil de quien las escribe no es tenerlas verdes. Los 23
  vectores del banco son bytes sobre un socket y no saben en qué lenguaje está escrito quien
  responde.
- **Dependencias de prueba.** Las que se distribuyen son cero, pero las de prueba se compilan y
  ejecutan en CI; una vulnerable lo es en la máquina de quien compile. `dependency:list` resuelve
  cada módulo por separado, por eso se instala primero.
