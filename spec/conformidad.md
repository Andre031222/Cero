# Conformidad — HTTP/1.1

Primer bloque del contrato. Cubre lo que entra por el socket y lo que un servidor debe rechazar,
que es la parte donde una implementación descuidada se convierte en un agujero.

**Origen:** cada requisito de aquí sale de un vector que ya corre en
`java/cero-http/src/test/java/cero/http/ConformidadTests.java`. Ninguno está inventado: el orden y
la redacción se han pasado a forma normativa, pero lo que exigen es exactamente lo que la
implementación en Java hace hoy y verifica en cada compilación. Los de plazos y topes, persistencia, arranque
y parada (`HTTP-024` a `HTTP-033`) son posteriores y nacieron de un vector del banco o de una revisión,
como los de HTTP/2 Bomb.

**Cómo leerlo.** `DEBE` y `NO DEBE` en el sentido del RFC 2119. La columna «RFC» cita el apartado
que lo obliga. Una implementación conforme cumple los 32: veintitrés se comprueban con
los vectores de `banco/conformidad-http1.json` y los diez de `HTTP-024` a `HTTP-033` con `banco/ataques.py`.

## Forma de la petición

| # | Requisito | RFC |
|---|---|---|
| `HTTP-001` | El destino en *origin-form* (`/ruta?consulta`) DEBE aceptarse. | 9112 §3 |
| `HTTP-002` | El destino en *absolute-form* (`http://host/ruta`) DEBE aceptarse en una petición normal, no solo hacia un proxy. | 9112 §3.2.2 |
| `HTTP-003` | El destino en *asterisk-form* (`*`) DEBE aceptarse para `OPTIONS`. | 9112 §3.2.4 |
| `HTTP-004` | Una línea de petición sin versión NO DEBE atenderse. | 9112 §3 |
| `HTTP-005` | Una versión de protocolo que no existe NO DEBE atenderse. | 9112 §2.3 |
| `HTTP-006` | Un método desconocido DEBE responderse como no implementado, no como error de sintaxis. | 9110 §9.1 |
| `HTTP-007` | Los métodos son sensibles a mayúsculas: `get` NO DEBE tratarse como `GET`. | 9112 §3 |
| `HTTP-023` | Una línea de petición que supera el límite configurado NO DEBE atenderse. | 9112 §3 |

## Cabeceras

| # | Requisito | RFC |
|---|---|---|
| `HTTP-008` | Un espacio entre el nombre de la cabecera y los dos puntos NO DEBE admitirse. | 9112 §5.1 |
| `HTTP-009` | Una cabecera plegada en varias líneas NO DEBE admitirse. | 9112 §5.2 |
| `HTTP-010` | Un nombre de cabecera con caracteres fuera del *token* NO DEBE admitirse. | 9112 §5 |
| `HTTP-011` | Un valor de cabecera con un byte nulo NO DEBE admitirse. | 9110 §5.5 |
| `HTTP-012` | El espacio en blanco alrededor del valor DEBE ignorarse, no formar parte del valor. | 9112 §5 |

Los tres primeros son la misma familia: cada uno es una forma de que dos intermediarios lean la
misma petición de dos maneras distintas. De ahí que se rechacen en vez de normalizarse.

## Host

| # | Requisito | RFC |
|---|---|---|
| `HTTP-013` | Una petición HTTP/1.1 sin `Host` NO DEBE atenderse. | 9112 §3.2 |
| `HTTP-014` | Una petición con `Host` duplicado NO DEBE atenderse. | 9112 §3.2 |
| `HTTP-015` | Una petición HTTP/1.0 sin `Host` DEBE atenderse. | 9112 §3.2 |

## Longitud del cuerpo

Aquí es donde vive el *request smuggling*, y por eso los cinco son rechazos y no correcciones.

| # | Requisito | RFC |
|---|---|---|
| `HTTP-016` | `Content-Length` y `Transfer-Encoding` en la misma petición NO DEBEN admitirse. | 9112 §6.3 |
| `HTTP-017` | Dos `Content-Length` con valores distintos NO DEBEN admitirse. | 9112 §6.3 |
| `HTTP-018` | Un `Content-Length` negativo NO DEBE admitirse. | 9112 §6.2 |
| `HTTP-019` | Un `Content-Length` que no es un número NO DEBE admitirse. | 9112 §6.2 |

## Codificación por trozos

| # | Requisito | RFC |
|---|---|---|
| `HTTP-020` | `chunked` DEBE ser la última codificación de la lista; en cualquier otra posición NO DEBE admitirse. | 9112 §7.1 |
| `HTTP-021` | Un tamaño de trozo que no es hexadecimal NO DEBE admitirse. | 9112 §7.1 |
| `HTTP-022` | Una petición `chunked` bien formada DEBE atenderse. | 9112 §7.1 |
| `HTTP-029` | Una petición HTTP/1.0 con `Transfer-Encoding` DEBE tratarse como de encuadre dudoso: tras responderla, la conexión DEBE cerrarse aunque pida `keep-alive`. | 9112 §6.1 |

`HTTP-029` cierra la puerta que deja un intermediario que habla HTTP/1.0: no entiende
`Transfer-Encoding`, lee el cuerpo de otra manera y lo que sobra puede llegar como la petición
siguiente. Sin conexión no hay petición siguiente.

## Plazos y topes

Una conexión abierta ocupa un hilo y su memoria aunque no pida nada. Si esperar no tiene fin, basta
con abrir conexiones y no hablar.

| # | Requisito | RFC |
|---|---|---|
| `HTTP-024` | Una conexión que espera la siguiente petición más del plazo de inactividad configurado DEBE cerrarse. | 9112 §9.5 |
| `HTTP-025` | Un plazo, el presupuesto de respuestas en vuelo o el tope del cuerpo configurados a 0 o negativos DEBEN rechazarse al arrancar: el servidor no llega a escuchar. | — |
| `HTTP-026` | Una petición que declara un `Content-Length` mayor que el tope configurado, 10 MiB por defecto, DEBE recibir 413 antes de que corra la acción. Un cuerpo por trozos que pasa del tope DEBE dejar de leerse, y DEBE recibir 413 si la respuesta no ha empezado o cerrar la conexión si ya empezó. | 9110 §15.5.14 |
| `HTTP-027` | La memoria que ocupa el cuerpo de una petición DEBE crecer con los octetos de datos que de verdad llegan, nunca con la longitud anunciada: un `Content-Length` o un tamaño de trozo dentro del tope NO DEBE hacer que se reserve ese tamaño antes de que lleguen los octetos. Un cuerpo en trozos diminutos NO DEBE ocupar por cada trozo más que sus datos, o DEBE recibir 413 al pasar un tope de octetos en el cable. | — |
| `HTTP-030` | Una respuesta DEBE avanzar al menos 1 MiB, o lo que le falte, en cada plazo de escritura configurado, contado desde que empieza a escribirse: con un plazo de 60 s, unos 17 KiB/s. Si en un plazo no avanza eso, la conexión DEBE cortarse en seco, con un RST: un cierre normal deja al sistema con lo pendiente, varios MiB por conexión en Linux, entregándolo al mismo ritmo. Un cliente que lee unos pocos octetos cada poco NO DEBE sostener una respuesta por debajo de ese ritmo. | 9112 §9.5 |
| `HTTP-033` | Una cabecera de respuesta cuyo valor lleva CR, LF o NUL NO DEBE salir: la respuesta DEBE ser 500. Un valor que la implementación no pueda escribir tal cual, como una letra fuera de Latin-1, NO DEBE convertirse en uno de esos octetos. Vale igual en HTTP/2. | 9110 §5.5 |

`HTTP-033` es la inyección de cabeceras: una aplicación que redirige a algo que escribió el usuario
no puede acabar mandando un `Set-Cookie` que no puso. El banco manda seis inyecciones conocidas y
2000 valores al azar con semilla fija, y mira que no aparezca ninguna cabecera de más. El azar no
sobra: un valor con `U+010D U+010A` se vuelve CR LF si se escribe con un octeto por letra, y ninguna
de las seis lo prueba. `CERO_AZAR=100000` alarga la tanda.

`HTTP-025` existe porque los dos errores son silenciosos. En un socket, un plazo de 0 suele querer
decir «sin plazo», y en una cuenta atrás quiere decir «ya pasó». Cualquiera de las dos lecturas
convierte una errata de configuración en una conexión eterna o en un servidor que corta todo, y
ninguna avisa. Rechazarlo al arrancar es la única que se ve.

Los cuatro se comprueban desde fuera en [`banco/ataques.py`](banco/ataques.py), que arranca el
servidor él mismo: con un plazo de 0 y con uno negativo tiene que negarse a escuchar. `HTTP-026`
nació después que los otros dos, de la revisión: dos de las tres implementaciones reservaban
memoria para el `Content-Length` que dijera el cliente, sin tope.

`HTTP-027` es la otra mitad de `HTTP-026`, y también salió de una revisión. Con el tope puesto,
reservar lo anunciado seguía saliendo barato para el atacante: 100 conexiones que anuncian
`Content-Length: 10485760` y mandan un octeto cada menos de 30 s llevaron un servidor de 44 MiB a
954 MiB con unos 6 KB de tráfico. La variante por trozos es la misma con otro disfraz: un trozo de
`a00000` sin datos detrás. Y la tercera va al revés: trozos de un octeto (`1\r\na\r\n`, millones de
veces) llevaron una conexión de 80 MB a 1,6 GB sin pasar del tope de datos, porque cada trozo era un
búfer propio. Un presupuesto de memoria tampoco puede contar lo anunciado: en PHP, 12 conexiones
que anunciaban 10 MiB y mandaban un octeto dejaban sin sitio a cualquier otra subida, que recibía
503, mientras durara su plazo del cuerpo. El banco mide la memoria desde fuera, con la memoria
residente del proceso que arranca; una reserva que el sistema todavía no respalda con páginas no se
ve ahí, y no por eso deja de estar mal. El presupuesto lo mide pidiendo con esas conexiones colgadas.

`HTTP-030` es el lector lento, el reverso de `HTTP-024`. Un plazo por cada escritura no basta:
quien lee lo justo para que cada escritura termine a tiempo sostiene la respuesta, y la conexión,
durante horas. Se pide un ritmo y no un plazo total proporcional al tamaño porque una respuesta
que se genera mientras sale no sabe todavía cuánto ocupa. El banco lo comprueba con `/descarga`,
32 MiB leídos a 512 KiB/s durante 5 s: con el plazo de un segundo del banco, el ritmo mínimo
es de 1 MiB/s, y la respuesta tiene que cortarse. Se lee a la mitad del mínimo y no más despacio
para que un servidor que solo pide 16 o 64 KiB por plazo no pase por bueno.

## Persistencia

| # | Requisito | RFC |
|---|---|---|
| `HTTP-028` | Una petición cuyo `Connection` nombre `close` entre sus fichas, en cualquier posición, sin distinguir mayúsculas y juntando todas sus líneas, DEBE recibir su respuesta y después ver la conexión cerrada. | 9112 §9.6 |

`Connection` es una lista de fichas, no un valor: `keep-alive, close` y dos líneas, una con
`keep-alive` y otra con `close`, piden lo mismo que `close` solo. Una implementación que compara el
valor entero deja abierta una conexión que el cliente da por cerrada, y el cliente que espera el
cierre para saber dónde acaba la respuesta se queda esperando hasta el plazo de inactividad.

## Arranque y parada

| # | Requisito | RFC |
|---|---|---|
| `HTTP-031` | `escuchar()` sin puerto DEBE tomarlo de la variable de entorno `PUERTO`, que DEBE ser solo dígitos ASCII con un valor de 1 a 65535, sin signo ni espacios. Cualquier otro valor, también el vacío, DEBE rechazarse al arrancar con un mensaje que nombre `PUERTO`, y el servidor no llega a escuchar. Sin `PUERTO`, DEBE escuchar en `127.0.0.1:8080`. | 6335 §6 |
| `HTTP-032` | Al recibir `SIGTERM`, el servidor DEBE dejar de aceptar conexiones, DEBE terminar las peticiones que ya estaba leyendo o atendiendo dentro del margen de apagado configurado, 10 s por defecto, y DEBE salir con código 0 en cuanto acaben o se agote el margen. Una petición que ya empezó a llegar NO DEBE perderse por la parada. | 9112 §9.6 |

`HTTP-031` es la regla 2 de la ley de la simplicidad hecha comprobable, y falla por el mismo lado
que `HTTP-025`: `+8080`, ` 8080` o `٨٠٨٠` pasan por número en más de una biblioteca estándar, y
`0` pide un puerto cualquiera. El banco arranca el servidor de conformidad sin argumentos, con nueve
valores malos y con uno bueno. Lo que pasa sin `PUERTO` no lo comprueba, para no ocupar el 8080
de la máquina.

`HTTP-032` es lo que hace `docker stop`, systemd o Kubernetes al desplegar una versión nueva:
mandan `SIGTERM` y, pasado un tiempo, `SIGKILL`. Un servidor que muere con la primera señal corta
las peticiones a medias en cada despliegue. El banco manda la mitad de un cuerpo a `/eco`, la
señal, y la otra mitad cuando el servidor ya no acepta, o a los 5 s: la conexión nueva tiene que rechazarse, el eco
tiene que volver entero y el proceso tiene que salir con 0.

## Lo que falta en este bloque

Se escribe aquí para que no se confunda «no está en la lista» con «está cubierto»:

- **`Transfer-Encoding` desconocido.** Qué hacer con una codificación que no se implementa.
- **Peticiones canalizadas.** El orden de las respuestas está probado, pero no especificado.
- **`Expect: 100-continue`.** Implementado y probado; sin numerar todavía.
- **Plazo para la petición entera.** `HTTP-024` cuenta la inactividad entre lecturas, y un octeto
  cada poco menos que ella mantiene una conexión abierta para siempre.
- **Tope de las cabeceras.** Ni cuántas líneas, contando las que repiten nombre, ni cuántos octetos
  en total.
- **Conexiones simultáneas.** Ningún máximo, ni qué se hace al llegar a él.
- **Límites de tamaño.** `HTTP-023` fija que hay un límite, no cuál. Un contrato entre
  implementaciones necesita un mínimo obligatorio.
- **Códigos concretos.** Los vectores comprueban que se rechaza; el contrato no fija todavía si
  cada rechazo es 400, 501 o 505. Fijarlo es el siguiente paso, y hace falta antes de que una
  segunda implementación intente pasar la lista.
