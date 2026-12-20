# Pagos con Cero

**Estado: los ocho lenguajes lo implementan.** Java, Rust, C++, Python, PHP y Go pasan los 34 vectores
del juez ([`spec/banco/pagos.py`](../spec/banco/pagos.py)). C# y TypeScript pasan 32; los otros
dos no les aplican, porque piden CSRF y sesiones. El contrato es [`spec/pagos.md`](../spec/pagos.md),
`PAG-001` a `PAG-033`.

Cero no cobra: eso lo hace el proveedor (Stripe, Mercado Pago, Culqi, Niubiz, PayPal…). Cero hace
las dos cosas que todo sistema de pagos repite y casi todos hacen mal: **verificar los avisos** que
manda el proveedor y **no repetir un cobro** cuando el cliente reintenta.

## Lo que escribe la aplicación

```python
from cero import servidor
import os

servidor() \
    .aviso("/pagos/aviso", os.environ["SECRETO_PAGOS"], lambda p: marcar_pagado(p.json()["id"])) \
    .idempotente() \
    .post("/cobros", lambda p: crear_cobro(p.json())) \
    .escuchar()
```

Nada más. `aviso` registra un `POST` que solo ejecuta la acción si la firma es correcta y
reciente; `idempotente()` hace que un `POST` o `PATCH` con `Idempotency-Key` repetido reciba la
primera respuesta en vez de cobrar dos veces.

| Lenguaje | Aviso | Idempotencia |
|---|---|---|
| Java | `.aviso("/pagos/aviso", System.getenv("SECRETO_PAGOS"), c -> ...)` | `.idempotente()` |
| Rust | `.aviso("/pagos/aviso", &secreto, \|c\| ...)` | `.idempotente()` |
| C++ | `.aviso("/pagos/aviso", secreto, [](const Contexto& c) { ... })` | `.idempotente()` |
| Python | `.aviso("/pagos/aviso", secreto, lambda p: ...)` | `.idempotente()` |
| PHP | `->aviso('/pagos/aviso', $secreto, fn(Peticion $p) => ...)` | `->idempotente()` |
| Go | `.Aviso("/pagos/aviso", secreto, func(p *cero.Peticion) any { ... })` | `.Idempotente()` |
| C# | `.Aviso("/pagos/aviso", secreto, c => ...)` | `.Idempotente()` |
| TypeScript | `.aviso("/pagos/aviso", secreto, (p) => ...)` | `.idempotente()` |

La acción de un aviso es una acción como cualquier otra: recibe la petición, lee `json()` y
devuelve lo que quiera. Si lanza una excepción, Cero responde 500 y el proveedor lo reintenta.

## Los avisos

- **La firma.** HMAC-SHA256 del secreto sobre `<t>.<cuerpo>`, en la cabecera
  `Firma: t=<segundos>,v1=<hex>`. Se calcula sobre el cuerpo tal como llegó, antes de leer el JSON.
  Si el proveedor usa otro nombre de cabecera con el mismo formato (Stripe usa
  `Stripe-Signature`), el nombre se configura; la tolerancia de 5 minutos, también.
- **El reloj.** Un aviso con más de 5 minutos de diferencia con el reloj del servidor, hacia atrás
  o hacia delante, se rechaza. Si el servidor no tiene la hora sincronizada (NTP), los avisos
  empiezan a fallar con 401.
- **Las respuestas.** 400 si no es un aviso firmado, 401 si la firma no coincide o es vieja, 413 si
  el cuerpo pasa de 1 MiB, 500 si la acción falla y 2xx si todo fue bien. El proveedor reintenta
  todo lo que no es 2xx: un secreto mal puesto no pierde avisos mientras se corrija dentro del plazo de reintentos del proveedor.
- **Las repeticiones.** El mismo aviso, idéntico, se responde 200 sin volver a ejecutar la acción.
  Pero un proveedor que reintenta suele firmar de nuevo, con otra marca de tiempo: para eso la
  acción tiene que ser segura de repetir. Lo normal es guardar el identificador del evento y no
  procesarlo dos veces.
- **Sin CSRF ni sesión.** La ruta de avisos no pide token ni abre sesión. No hay que eximirla a mano.

## La idempotencia

El cliente manda una clave única por operación, normalmente un UUID:

```bash
curl -X POST 127.0.0.1:8080/cobros \
  -H 'Idempotency-Key: 6f1c2a1e-7d2b-4c8e-9a51-3b0f7e2d9c44' \
  -H 'Content-Type: application/json' \
  -d '{"monto": 1500, "moneda": "PEN"}'
```

| Si llega… | Cero responde |
|---|---|
| sin clave | como siempre: la acción corre cada vez |
| la misma clave y el mismo cuerpo, ya terminada | la primera respuesta, con `Idempotent-Replayed: true` |
| la misma clave y otro cuerpo | 422 |
| la misma clave mientras la primera sigue en curso | 409 |
| la misma clave desde otra identidad (`Authorization` o sesión) | es otra operación |
| la misma clave después de un 400 o 403 de la acción | la misma respuesta: la clave ya se gastó |
| la misma clave después de un 403 de CSRF, un 413 o un 429 | la acción corre: no llegó a ejecutarse |
| la misma clave después de un 500 de la acción | el mismo 500: para intentarlo de nuevo, una clave nueva |
| la misma clave cuando la primera respuesta pasó de 64 KiB y no se guardó | 409: la acción no se repite |
| una clave vacía, de más de 255 caracteres o con algo que no sea `A-Z a-z 0-9 - _ . :` | 400 |

Sin `Authorization` y sin sesión, todos los clientes son la misma identidad: con clientes anónimos, la clave tiene que ser un UUID aleatorio. `Set-Cookie` no se guarda ni se repite. Las rutas de `aviso()` no pasan por `idempotente()`.

Caben unos 4000 cobros en curso a la vez: cada uno aparta 64 KiB de los 256 MiB del almacén, que es
una cuenta y no memoria reservada. Antes manda el tope de conexiones del servidor, que en Go, C#,
TypeScript, Python y PHP es de 256 por omisión: para más, se sube ahí. En Java y PHP el almacén usa
como mucho la cuarta parte de `-Xmx` o de `memory_limit`: con 64 MB son 16 MiB, unos 250 cobros.

Lo guardado dura 24 h. Por omisión vive en memoria, así que con más de una instancia hay que
darle el mismo almacén compartido que a las sesiones.

**Manda la misma clave al proveedor.** Si el almacén compartido falla justo después de cobrar, el
cliente recibe su respuesta pero la clave no queda guardada, y un reintento posterior volvería a
ejecutar la acción. Con la misma clave en la llamada al proveedor (Stripe y otros la aceptan en
`Idempotency-Key`), el segundo intento no cobra. Con el almacén en memoria no pasa.

## Lo que Cero no hace

- **No toca datos de tarjeta.** Los números de tarjeta van del navegador al proveedor, con su
  formulario o sus campos embebidos, y la aplicación solo ve un token. Así el servidor queda en el
  alcance más pequeño de PCI DSS. Si la aplicación recibe números de tarjeta en su propio `POST`,
  sale de ese alcance, y Cero no lo arregla.
- **No escribe secretos en el log.** Ni el secreto de avisos, ni la firma, ni `Authorization`, ni
  las cookies, ni los cuerpos de los avisos y los cobros.
- **No llama al proveedor.** No hay SDK. Crear el cobro es una petición HTTPS que hace la
  aplicación con la biblioteca estándar de su lenguaje.
- **Guarda lo que la aplicación responde.** Si la respuesta de un cobro lleva datos personales,
  quedan 24 h en el almacén de idempotencia. Mejor responder solo el identificador y el estado.
