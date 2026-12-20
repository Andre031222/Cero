# Conformidad — pagos

Séptimo bloque del contrato. Cubre las dos piezas que necesita cualquier sistema que cobra, sea
cual sea la pasarela: **los avisos que manda el proveedor** (*webhooks*) y **las escrituras que no se
pueden repetir** (claves de idempotencia). No cubre ningún proveedor en particular ni habla con
ninguno: Cero recibe, verifica y no repite; cobrar lo hace la aplicación contra la API del
proveedor, con la biblioteca estándar.

**Estado: aprobado; los ocho lenguajes lo implementan. Go, C# y TypeScript, todo menos lo que depende
de CSRF y sesiones.** Es el primer bloque que se escribió **antes** que el
código, al revés de lo que dice la regla 3 de [`README.md`](README.md). La excepción tiene una
condición: cada requisito observable desde fuera tiene ya su vector en
[`banco/pagos.py`](banco/pagos.py), escrito con este documento, y ninguno entra en las cuentas de
requisitos de una implementación hasta que esa implementación pase su vector. Los que el banco no
puede ver dicen «revisión» en la columna de vector: los comprueba una prueba de la implementación,
no el juez.

**Cómo leerlo.** `DEBE` y `NO DEBE` en el sentido del RFC 2119.

## Por qué este bloque existe

Un aviso de pago es una petición que llega de internet diciendo «este pedido está pagado». Si el
framework no comprueba quién la manda, cualquiera marca pedidos como pagados con un `curl`. Si la
comprueba después de convertir el JSON en objetos y volver a serializarlo, la firma deja de
coincidir y el programador acaba desactivando la comprobación. Si responde 200 cuando la acción
falló, el proveedor da el aviso por entregado y el pago se pierde: **los proveedores solo
reintentan cuando la respuesta no es 2xx**. Las tres cosas se hacen mal a menudo, y ninguna se ve
hasta que cuesta dinero.

La otra mitad es el doble cobro. Un cliente que manda `POST /cobros`, pierde la conexión y
reintenta no sabe si el primero llegó. Sin una clave que identifique la operación, el servidor no
lo sabe tampoco.

## Avisos: la forma de la firma

El aviso se autentica con HMAC-SHA256. El contenido firmado es la marca de tiempo, un punto y el
cuerpo **tal como llegó**:

```text
firmado  = <t> "." <cuerpo crudo>
firma    = hex(HMAC-SHA256(secreto, firmado))          en minúsculas, 64 caracteres
cabecera = Firma: t=<segundos Unix>,v1=<firma>[,v1=<otra firma>]...
```

Es la misma forma que usa Stripe en `Stripe-Signature`, y la que se puede adaptar sin perder
nada a los proveedores que firman con HMAC-SHA256 sobre una marca de tiempo y el cuerpo, o sobre
un manifiesto que incluye la marca de tiempo. El **nombre** de la cabecera se configura por
proveedor (`Stripe-Signature`, por ejemplo); el formato y el contenido firmado no cambian. En este
documento, «la cabecera de firma» es `Firma` o el nombre configurado.

En la aplicación es una sola llamada, `aviso(camino, secreto, accion)`, que registra el `POST`.

## Avisos: firma

| # | Requisito | Vector |
|---|---|---|
| `PAG-001` | La acción de una ruta de avisos NO DEBE ejecutarse si la firma no verifica: la acción solo ve avisos auténticos y vigentes. | todos los de rechazo |
| `PAG-002` | La firma DEBE calcularse sobre los octetos del cuerpo tal como llegaron, antes de interpretar el JSON. Un cuerpo válido pero no canónico —espacios de más, claves en otro orden, escapes `\u`— DEBE verificar. | `cuerpo_crudo` |
| `PAG-003` | Un cuerpo enviado en trozos (`Transfer-Encoding: chunked`) DEBE verificar igual que con `Content-Length`: se firma el cuerpo, no el encuadre. | `por_trozos` |
| `PAG-004` | Sin cabecera de firma, con dos, o con una que no se puede leer —sin `t`, sin ningún `v1`, con `t` que no son solo cifras ASCII— DEBE responderse **400**. No es un aviso firmado. Las dos cabeceras DEBEN contarse aunque el analizador de la implementación junte los campos repetidos en uno. | `firma_ausente`, `firma_ilegible` |
| `PAG-005` | Con la cabecera bien formada y ningún `v1` que coincida DEBE responderse **401** con `WWW-Authenticate: Firma`. Cambiar un solo octeto del cuerpo DEBE dar 401. | `firma_mala`, `cuerpo_alterado` |
| `PAG-006` | Con varios `v1`, basta que coincida uno, para que el proveedor pueda rotar el secreto. Los esquemas que no son `v1` (`v0`, `v2`…) DEBEN ignorarse, nunca aceptarse. | `varias_firmas` |
| `PAG-007` | La comparación DEBE ser de tiempo constante sobre la firma entera, y DEBE hacerse sobre los octetos decodificados del hexadecimal, no sobre el texto. | revisión |
| `PAG-008` | Una marca de tiempo a más de la tolerancia del reloj del servidor —por defecto 300 s y configurable, hacia atrás **o hacia delante**— DEBE responderse **401** aunque la firma sea correcta. Dentro de la tolerancia DEBE pasar. | `vieja`, `futura`, `dentro_de_tolerancia` |
| `PAG-009` | El mismo aviso firmado (misma `t`, mismo cuerpo) repetido dentro de la tolerancia DEBE responderse 2xx **sin volver a ejecutar la acción**. Si llega mientras la acción del primero sigue en curso, la acción NO DEBE ejecutarse dos veces: el duplicado DEBE recibir **409**, o esperar y recibir 2xx solo después de que el primero terminó con 2xx. Un aviso cuenta como visto solo cuando su acción respondió 2xx; el duplicado de uno que falló NO DEBE recibir 2xx. | `repeticion`, `aviso_en_curso` |
| `PAG-010` | La memoria de avisos vistos DEBE olvidar los que superan la tolerancia: esos ya se rechazan por viejos, así que guardarlos no protege de nada y crece sin tope. | revisión |
| `PAG-011` | El tope vale para el patrón de la ruta de avisos, no solo para su camino literal. Un cuerpo por encima del tope de avisos —por defecto 1 MiB— DEBE responderse **413** sin calcular ninguna firma; si lo anuncia `Content-Length`, sin esperar al cuerpo. Sobre HTTP/2 el tope vale igual para el `content-length` anunciado y para los DATA que van llegando, antes de leer el cuerpo entero. | `cuerpo_grande`, `anunciado_grande` |
| `PAG-012` | Un aviso con firma correcta y un cuerpo que no es JSON DEBE responderse 400, sin ejecutar la acción. | `firmado_no_json` |
| `PAG-013` | Si la acción termina bien, la respuesta DEBE ser 2xx. Si falla, DEBE ser **500, nunca 2xx**, y el aviso NO DEBE contar como visto: el reintento del proveedor DEBE volver a ejecutar la acción. | `fallo_y_reintento` |
| `PAG-014` | Una ruta de avisos DEBE quedar fuera de CSRF y NO DEBE abrir sesión ni emitir `Set-Cookie`, sin que la aplicación lo pida. El proveedor no tiene token ni cookie. | `sin_csrf` |
| `PAG-015` | Registrar un aviso con un secreto vacío o de menos de 16 octetos DEBE fallar al arrancar, no en la primera petición. | revisión |
| `PAG-016` | Una respuesta de rechazo NO DEBE contener la firma esperada ni el secreto, y el cuerpo de todos los 401 DEBE ser el mismo: quien prueba firmas no aprende qué parte falló. | `sin_pistas` |

### 400, 401, 413, 500 y 2xx: por qué cada uno

El estado le dice al proveedor qué hacer, y un proveedor **reintenta todo lo que no es 2xx**, con
espera creciente, durante horas o días.

- **400** es «esto no es un aviso firmado»: le falta la cabecera, no se puede leer o el cuerpo no
  es JSON. El reintento no lo arregla, pero tampoco hace daño, y el panel del proveedor lo muestra.
- **401** es «firmado, pero no por quien tiene el secreto, o no ahora». Si el secreto de la
  aplicación está mal configurado, todos los avisos reciben 401 y el proveedor los reintenta: al
  corregir el secreto, llegan. Un 2xx aquí los habría perdido para siempre.
- **413** es el tope, antes de gastar CPU en el HMAC de un cuerpo que no se va a aceptar.
- **500** es «la acción falló»: el reintento es justo lo que se quiere.
- **2xx** es «recibido y procesado», y solo eso. También para una repetición (`PAG-009`): el
  proveedor ya puede dejar de mandarlo.

El orden de las comprobaciones es: tope (413), cabecera (400), tolerancia y firma (401), repetición
(2xx sin acción), JSON (400) y acción (2xx o 500).

## Idempotencia

`idempotente()` se activa una vez para todo el servidor. Mira la cabecera `Idempotency-Key`
(borrador IETF `draft-ietf-httpapi-idempotency-key-header`) en `POST` y `PATCH`.

| # | Requisito | Vector |
|---|---|---|
| `PAG-017` | La cabecera DEBE ignorarse en los métodos que no son `POST` ni `PATCH`, aunque su valor no sea válido. | `metodo_seguro` |
| `PAG-018` | Una petición sin `Idempotency-Key` DEBE pasar como siempre: la acción se ejecuta cada vez. | `sin_clave` |
| `PAG-019` | La clave DEBE tener de 1 a 255 caracteres de `A-Z a-z 0-9 - _ . :`. Entre comillas dobles DEBE ser la misma clave sin ellas. Vacía, más larga, con otro carácter o repetida en dos cabeceras DEBE responderse **400** sin ejecutar la acción. | `clave_mala`, `clave_entre_comillas` |
| `PAG-020` | La misma clave con la misma huella, terminada la primera, DEBE recibir **la primera respuesta guardada**: el mismo estado, el mismo cuerpo, el mismo `Content-Type`, y además `Idempotent-Replayed: true`. La acción NO DEBE ejecutarse otra vez. La primera respuesta NO DEBE llevar esa cabecera. | `repeticion_idempotente` |
| `PAG-021` | La huella es el método, el camino, la consulta y el SHA-256 del cuerpo crudo, unidos sin ambigüedad: un separador que no puede aparecer en ninguna parte (salto de línea) o un resumen de cada una, para que dos peticiones distintas no den la misma huella. La misma clave con otra huella DEBE responderse **422** sin ejecutar la acción y sin tocar lo guardado: la petición original sigue recibiendo su respuesta. | `otro_cuerpo` |
| `PAG-022` | Con la misma clave en paralelo, la acción DEBE ejecutarse **una sola vez**. Cada otra petición DEBE recibir **409** mientras la primera sigue en curso, o la respuesta guardada solo cuando la primera ya terminó. Una implementación que atiende las acciones de una en una (un bucle de eventos en un proceso) cumple dando la copia; no hace falta concurrencia en el núcleo. | `concurrente` |
| `PAG-023` | La clave DEBE valer dentro de la identidad de quien la manda —la cabecera `Authorization` y la cookie de sesión—. Solo la cookie de sesión: otras cookies, o el mismo `Cookie` en otro orden, NO DEBEN volver otra operación al reintento. Sin sesiones, la identidad es `Authorization`. La misma clave desde otra identidad es otra operación y NO DEBE recibir la respuesta guardada de nadie. Las cookies pueden llegar en varios campos `Cookie` (HTTP/2, RFC 9113 §8.2.3, y líneas repetidas en HTTP/1.1): DEBEN unirse con `"; "` antes de buscar la de sesión. Cuando el framework resuelve un principal autenticado, su identificador es parte de la identidad. | `otra_identidad`, `cookies_partidas` |
| `PAG-024` | **Si la acción empezó, la clave se gastó**: lo que respondió, con cualquier estado, 4xx y 5xx incluidos, DEBE guardarse con sus cabeceras y repetirse, y la acción NO DEBE volver a ejecutarse. Una acción que cobró y después falló no cobra otra vez. El 400 de un JSON roto que la acción leyó es de la acción. Solo lo que se rechaza **antes** de la acción —403 de CSRF, 413 de tope, 429 del limitador, 400 de una `Idempotency-Key` mal formada, 401 de un intermedio de autenticación— deja la clave libre; por eso la reserva se hace justo antes de la acción. La acción para los caminos sin ruta, donde la hay, es una acción más: pasa por la clave y por el CSRF. | `falla_se_guarda`, `rechazo_no_gasta`, `cuatrocientos_se_guarda` |
| `PAG-025` | Lo guardado DEBE durar 24 h desde que la acción terminó; después la clave es nueva. | revisión |
| `PAG-026` | El almacén DEBE poder cambiarse por uno compartido, como el de sesiones. Con uno compartido, la repetición y el 409 DEBEN valer entre instancias, y marcar una clave como «en curso» DEBE ser una sola operación atómica de insertar si no existe. La marca «en curso» NO DEBE caducar mientras la acción que la puso sigue corriendo: si caducara, el reintento que llega cuando el cliente pierde la conexión cobraría otra vez. En un almacén del proceso vive hasta que la acción termina; una caída se la lleva con la memoria. En uno compartido caduca sola en poco tiempo, para que la caída de una instancia no bloquee la clave 24 h, y la instancia que corre la acción DEBE renovarla mientras corre. En vez del plazo, el almacén PUEDE usar una señal de que el proceso sigue vivo, como un cerrojo de archivo que el sistema suelta cuando el proceso muere. Guardar DEBE afectar solo a la reserva propia: una acción que termina tarde NO DEBE pisar la marca de otra petición. | revisión |
| `PAG-027` | El almacén en memoria DEBE tener tope de entradas y de octetos. Si está lleno en cualquiera de los dos, una clave nueva DEBE responderse 503 con `Retry-After` **antes** de ejecutar la acción, nunca ejecutarla y después no poder guardarla. El tope por omisión DEBE caber en la memoria del proceso; cada clave en curso aparta los 64 KiB de `PAG-030`. NO DEBE olvidar una clave que todavía vale. | revisión |
| `PAG-030` | Una respuesta de más de 64 KiB, cabeceras incluidas, NO DEBE guardarse: se entrega igual, y DEBE anotarse un aviso en el log, sin la clave ni el cuerpo. La clave queda usada durante la retención, y la misma clave con la misma huella DEBE responderse **409** con un cuerpo breve que diga que la primera respuesta no se pudo guardar, sin ejecutar la acción. Lo mismo vale para una respuesta que la acción escribió ella misma en la conexión, porque Cero no tiene copia. | `no_cabe` |
| `PAG-031` | Si la acción terminó y lo que falla es Cero al formar o serializar la respuesta —un valor sin JSON, un estado o una cabecera imposibles—, la respuesta es 500 y se guarda como cualquier otra: repetir la clave da el mismo 500 y la acción NO DEBE volver a ejecutarse. | `sin_forma` |
| `PAG-032` | Las rutas declaradas con `aviso()` NO DEBEN pasar por `idempotente()`: tienen su propia memoria de repeticiones (`PAG-009`). Un 401 de firma NO DEBE guardarse nunca bajo una `Idempotency-Key`. | `aviso_sin_idempotencia` |
| `PAG-033` | `Set-Cookie` NO DEBE guardarse ni repetirse: una respuesta repetida sale sin él. | revisión |

422 y no 400 en `PAG-021`, por la misma razón que en `SEG-028`: la petición se entiende, lo que
falla es que la clave ya significa otra cosa. Un cliente que reutiliza claves tiene un error, y el
422 se lo dice en vez de devolverle la respuesta de otra operación.

**Llamantes anónimos.** Sin `Authorization` y sin sesión, todos comparten una sola identidad: la
misma clave desde dos anónimos es la misma operación. Una ruta que cobra sin identificar al
cliente tiene que exigir claves imposibles de adivinar (un UUID aleatorio) o pedir sesión.

**Que el almacén no se llene.** Con `PAG-027`, quien manda claves nuevas sin parar consigue 503
para todos. Se recomienda el `limitador` en las rutas idempotentes, y purgar lo vencido como mucho
cada pocos segundos, no recorriendo el almacén entero en cada petición.

`PAG-023` es el que más fácil se olvida. Sin él, dos clientes que generan la clave mal —un
contador, una fecha— reciben el uno la respuesta del otro, con sus datos.

## Lo que Cero no hace, y por qué

| # | Requisito | Vector |
|---|---|---|
| `PAG-028` | La cabecera de firma, `Authorization`, las cookies y los cuerpos de las rutas de avisos y de las peticiones con `Idempotency-Key` NO DEBEN aparecer en el log, en el log de acceso ni en ningún mensaje de error. | revisión |
| `PAG-029` | El secreto de avisos NO DEBE aparecer en ninguna respuesta, cabecera, log ni mensaje de error, tampoco cuando la acción falla. | revisión |

**Tarjetas, fuera.** Cero no tiene ningún tipo, campo ni ayudante para números de tarjeta, CVV o
fechas de vencimiento, y no los va a tener. La forma de cobrar con Cero es que los datos de la
tarjeta vayan del navegador al proveedor (formulario alojado, campos embebidos o tokenización) y
que la aplicación solo vea un token o un identificador de pago. Así el servidor queda en el alcance
más pequeño de PCI DSS. Una aplicación que recibe números de tarjeta en su propio `POST` sale de
ese alcance, y nada de este bloque lo arregla.

**Lo guardado por `idempotente()` es la respuesta de la aplicación.** Si esa respuesta lleva datos
personales, el almacén los guarda 24 h. Se dice en [`docs/pagos.md`](../docs/pagos.md).

**Cero no llama a ningún proveedor.** No hay SDK ni cliente de Stripe, Mercado Pago, Culqi, Niubiz
ni PayPal. El contrato cubre lo que entra; lo que sale es una petición HTTPS que hace la
aplicación.

## Lo que este bloque **no** dice

- **El manifiesto de cada proveedor.** Uno que no firma `<t>.<cuerpo>` necesita su propio
  esquema; este bloque solo fija el nombre configurable de la cabecera.
- **Firmas que no son HMAC.** Un proveedor que firma con clave pública y certificado no encaja en
  `PAG-002` a `PAG-008`; necesita otro esquema o la verificación por API del propio proveedor.
  PayPal es uno: firma con RSA y SHA-256, publica el certificado en `paypal-cert-url` y ofrece
  `POST /v1/notifications/verify-webhook-signature`
  (<https://developer.paypal.com/api/rest/webhooks/rest/>).
- **Qué hace la acción con el aviso.** Desduplicar por el identificador del evento del proveedor
  —que cambia de nombre en cada uno— es cosa de la aplicación: `PAG-009` solo cubre la repetición
  idéntica.
- **La API en cada lenguaje.** La forma propuesta está en [`docs/pagos.md`](../docs/pagos.md) y no
  es contrato.

## Valores elegidos

Los fijó el autor sobre el borrador:

| Qué | Valor |
|---|---|
| API | `aviso(camino, secreto, accion)` y `idempotente()` para todo el servidor |
| Cabecera de firma | `Firma`, nombre configurable por proveedor, mismo formato |
| Tolerancia | 300 s, configurable |
| Tope de un aviso | 1 MiB |
| Firma mala | 401 con `WWW-Authenticate: Firma` |
| `Idempotency-Key` | opcional: sin clave, la petición pasa |
| Identidad (`PAG-023`) | `Authorization` y la cookie de sesión |
| Qué se guarda | toda respuesta de la acción, también un 4xx o un 5xx, como Stripe |
| Retención | 24 h |
| Almacén | en memoria por omisión, con tope de 100 000 claves y 256 MiB, o la cuarta parte de la memoria del proceso si esta tiene límite, cambiable como el de sesiones; lleno, 503 con `Retry-After` |
| Respuesta que no cabe | más de 64 KiB: no se guarda, se anota un aviso en el log y la clave queda usada; repetirla da 409 (`PAG-030`) |
| Cabecera de repetición | `Idempotent-Replayed: true` |
