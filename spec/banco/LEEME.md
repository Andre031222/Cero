# Banco de conformidad

Los vectores son **bytes sobre un socket**. No saben en qué lenguaje está escrito quien responde,
y por eso el mismo juez vale para `java/`, para `rust/` y para las implementaciones que vengan.
Es lo que convierte `spec/` en un contrato comprobable en vez de un documento.

```bash
python3 spec/banco/correr.py 127.0.0.1 8777
```

Los dos guiones corren con Python 3.9 o posterior, sin nada fuera de la biblioteca estándar.

## Lo que el servidor bajo prueba tiene que ofrecer

No basta con que escuche. Seis vectores esperan 200 y varios ejercitan el encuadre del cuerpo, y
**el encuadre solo se comprueba si alguien lee el cuerpo**. Un servidor que responde sin leerlo
pasa por válido sin haber parseado nada.

| Ruta | Verbo | Qué tiene que hacer |
|---|---|---|
| `/` | GET | responder 200 |
| `/eco` | GET, POST | **leer el cuerpo entero** y devolverlo |
| `/grande` | GET | responder 1 MiB, que es lo que usa `H2-054` |
| `/descarga` | GET | responder 32 MiB, para el vector legítimo de `H2-038` y para `HTTP-030` |

Esto se aprendió fallando: el primer servidor de prueba contestaba `ok` a todo sin tocar el
cuerpo, y el vector del trozo no hexadecimal daba 200 en vez de 400. La implementación estaba
bien; el arnés no ejercitaba el camino. Es la misma lección que el banco de rendimiento dio esa
misma semana, en otra capa.

## Los vectores

27, sobre 16 apartados de RFC 9112, RFC 9110 y RFC 3986: 23 extraídos de la batería de Java y cuatro de `RUT-038`, en
`conformidad-http1.json`. Cada uno lleva el apartado que lo exige, los octetos que se mandan y el
estado que se espera.

## Los ataques: `ataques.py`

Veintiún vectores más, para los requisitos que solo se ven con el reloj en la mano, con un tope, con
la memoria del proceso o con el proceso mismo: los seis de HTTP/2 Bomb (`H2-050` a `H2-055`), los doce de HTTP/1.1
(`HTTP-024` a `HTTP-032`) y tres legítimos, para que el juez vigile también el exceso de defensa:
una descarga de 32 MiB tiene que terminar, anular una descarga a medias y pedir otra por la misma
conexión no es pasarse del presupuesto, y una subida de 4 MiB tiene que volver entera. Este
no se conecta a un servidor que ya corre: **lo arranca él**, porque necesita plazos cortos y porque
`HTTP-025` y `HTTP-031` comprueban justo que el servidor se niegue a arrancar, y `HTTP-032`, cómo se para.

```bash
python3 spec/banco/ataques.py ./c++/build/conforme
python3 spec/banco/ataques.py ./rust/target/release/conforme
python3 spec/banco/ataques.py java -cp java/cero-http/target/classes:java/cero-http/target/test-classes cero.http.Conforme
(cd python && python3 ../spec/banco/ataques.py --solo-http1 python3 -m cero.conforme)
(cd csharp && python3 ../spec/banco/ataques.py --solo-http1 dotnet Conforme/bin/Release/net10.0/Conforme.dll)
(cd typescript && python3 ../spec/banco/ataques.py --solo-http1 node conforme.ts)
```

`--solo-http1`, delante de la orden, es para una implementación que todavía no habla HTTP/2, como
la de Python: corre los trece de HTTP/1.1 y marca los ocho de h2 como «n/a», sin contarlos ni como
pasados ni como fallados. El resumen lo dice en una línea aparte.

A la orden le añade `<puerto> <plazo en ms>`, y se conecta a `127.0.0.1`: los tres servidores de
conformidad escuchan solo ahí. En macOS, un socket que escucha en `0.0.0.0` con `SO_REUSEADDR`
comparte el puerto con otro proceso que ya escucha en `127.0.0.1`, y entonces contesta el otro. El servidor de conformidad tiene que usar ese plazo
para esperar crédito y para escribir, y el doble para la inactividad; con 0 o con un número
negativo tiene que terminar con un código distinto de cero sin llegar a escuchar. **Sin argumentos**, tiene que llamar a `escuchar()` sin puerto, que es lo que comprueba `HTTP-031`. El banco usa un
segundo, y tarda unos veinte con C++ o Rust en un Mac con Apple Silicon; algo más con Java, por el arranque de la JVM.

Tres de los de `HTTP-027` miden la memoria residente del proceso que arrancan, y de sus hijos, con
`ps -A -o pid=,ppid=,rss=`, que vale igual en macOS y en Linux. La comparan con la de justo antes
del vector y fallan si crece más de 64 MiB: mucho menos que los 640 MiB que anuncian las 64
conexiones, y mucho más que lo que cuesta atenderlas. En Windows no hay `ps`, y esos tres salen
«n/a», contados aparte como los de h2.

| Vector | El ataque | Lo que se espera |
|---|---|---|
| `H2-050` | una `cookie` en la tabla dinámica y sus referencias de un octeto: 256 campos, y después 303 en 314 octetos; antes comprueba que la lista anunciada cabe | 256 se atienden; 303, GOAWAY ENHANCE_YOUR_CALM |
| `H2-051` | una cabecera de 4 000 octetos referenciada hasta justo el tope anunciado, y una vez más | la primera se atiende; la segunda, GOAWAY ENHANCE_YOUR_CALM |
| `H2-052` | ventana inicial 0 y un `WINDOW_UPDATE` de un octeto cada cuarto de plazo | RST_STREAM CANCEL antes de que salga la respuesta entera, y no antes de ¾ del plazo |
| `H2-053` | ningún flujo y `PING`, `WINDOW_UPDATE`, `SETTINGS` y `PRIORITY` cada cuarto de plazo | GOAWAY NO_ERROR al pasar la inactividad, y no antes de ¾ de ella |
| `H2-054` | una petición a `/grande` sola, y después 40 con la ventana inicial a 0 | la sola se atiende; las 40, GOAWAY ENHANCE_YOUR_CALM |
| `H2-055` | un `content-length` de 11 MiB sin cuerpo; después 11 MiB sin declarar a `/eco` y a `/`, respetando el control de flujo | 413 y RST NO_ERROR al declarado; a los otros, 413 o RST NO_ERROR |
| `H2-038` (legítimo) | `GET /descarga`, 32 MiB, con un `WINDOW_UPDATE` de flujo y de conexión por cada DATA | la descarga termina: el crédito no es una inundación |
| `H2-054` (legítimo) | `GET /descarga`, `RST_STREAM CANCEL` en cuanto llega el primer DATA, y otra `GET /descarga` por la misma conexión | la segunda termina: un flujo anulado suelta su parte del presupuesto (RFC 9113 §5.1) |
| `HTTP-024` | una petición keep-alive, otra a media inactividad por la misma conexión, y silencio | las dos se atienden; la conexión se cierra, no antes de ¾ de la inactividad |
| `HTTP-026` | `Content-Length` de 11 MiB y ningún octeto de cuerpo | 413 sin esperar al cuerpo |
| `HTTP-028` | `GET /` con `Connection: keep-alive, Close`, y otra con `close` en una segunda línea `Connection` | 200, y la conexión se cierra antes de media inactividad |
| `HTTP-027` | 64 conexiones con `Content-Length: 10485760`, dentro del tope, que gotean un octeto cada décima de segundo durante 1,5 s | la memoria no crece más de 64 MiB; un 413 también vale |
| `HTTP-027` | lo mismo con `Transfer-Encoding: chunked` y un trozo de `a00000` | la memoria no crece más de 64 MiB; un 413 también vale |
| `HTTP-027` | 2 MiB a `/eco` en trozos de un octeto, 12 MiB en el cable | el eco vuelve entero o 413, y la memoria no crece más de 64 MiB |
| `HTTP-027` | hasta 64 conexiones que anuncian 10 MiB, una por `Content-Length` y la siguiente por tamaño de trozo, y mandan un octeto; cuando una recibe respuesta, la siguiente anuncia la mitad, hasta 1 KiB. Con ellas colgadas, `GET /` y dos `POST /eco` de 5 octetos y de 64 KiB | las tres reciben 200: lo anunciado no ocupa el presupuesto de nadie |
| `HTTP-027` (legítimo) | 4 MiB a `/eco` con `Content-Length` y otros 4 en trozos de 64 KiB | los dos vuelven enteros |
| `HTTP-025` | arrancar con un plazo de 0 y de -1 | el proceso termina con error y nadie escucha |
| `HTTP-029` | `POST /eco` en HTTP/1.0 con `Connection: keep-alive` y `Transfer-Encoding: chunked`, y otra petición por la misma conexión | la conexión se cierra tras la primera respuesta |
| `HTTP-030` | `GET /descarga` leído a 512 KiB/s durante 5 s, y después deprisa | la conexión se cierra, pasado al menos un plazo, sin que lleguen los 32 MiB; una respuesta parada con la conexión abierta no vale |
| `HTTP-031` | arrancar sin argumentos con `PUERTO` a `abc`, `0`, `65536`, `-1`, vacío y un puerto libre con `+` delante, con un espacio delante, con uno detrás y en dígitos árabes; y con ese puerto bien escrito | los nueve terminan con error y un mensaje que nombra `PUERTO`; el bueno escucha en `127.0.0.1` |
| `HTTP-032` | con un plazo de 10 s, un `GET /` y, por la misma conexión, la mitad de un cuerpo a `/eco`; `SIGTERM` y, cuando deja de aceptar o a los 5 s, la otra mitad | la conexión nueva se rechaza, el eco vuelve entero y el proceso sale con 0 |
