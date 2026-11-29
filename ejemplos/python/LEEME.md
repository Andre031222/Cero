# Ejemplo en Python

Tres rutas, sin dependencias y sin venv para Cero (Python 3.12 o posterior):

| Ruta | Respuesta |
|---|---|
| `GET /` | `{"hola":"mundo"}` |
| `GET /saludo/{nombre}` | `{"saludo":"hola, <nombre>"}` |
| `POST /eco` | el JSON recibido, también un escalar (`"hola"`, `null`, `3`), o 400 si no es JSON |

`app.py` entero:

```python
from cero import json, servidor

servidor() \
    .get("/", lambda p: {"hola": "mundo"}) \
    .get("/saludo/{nombre}", lambda p: {"saludo": "hola, " + p.variable("nombre")}) \
    .post("/eco", lambda p: json(p.json())) \
    .escuchar()
```

Un `dict` o una lista salen como JSON, una cadena como texto y `None` como 204. `/eco` pasa por
`json()` para que un escalar también salga como JSON. Un cuerpo que no es JSON lo responde Cero con
400, sin `try` en la aplicación.

`escuchar()` atiende en `127.0.0.1`, en el puerto de la variable `PUERTO` o en el 8080. Un `PUERTO`
que no sea un número de 1 a 65535, en cifras ASCII, detiene el arranque con un error que lo nombra.
Para atender en todas las interfaces —otra máquina, un contenedor—, pasar puerto y dirección:
`escuchar(8080, "0.0.0.0")`.

## Empezar en Python

**Con pip, desde el repositorio:**

```bash
pip install "git+https://github.com/Andre031222/Cero#subdirectory=python"
python3 app.py
```

**Con un solo archivo, sin pip.** Con el repositorio clonado, desde `python/`:

```bash
python3 -m cero.empaquetar ../ejemplos/python app.pyz app
python3 app.pyz
```

Cero no tiene dependencias, así que ninguno de los dos caminos pide un venv. Probar:

```bash
curl 127.0.0.1:8080/
curl 127.0.0.1:8080/saludo/ana
curl -d '{"a":1}' 127.0.0.1:8080/eco
```

## Prueba de punta a punta

```bash
python3 prueba_punta_a_punta.py
```

Arranca `app.py` en un puerto libre de 127.0.0.1, comprueba las tres rutas, el eco de `"hola"`,
`null` y `3` y el 400 de un JSON roto, y repite la prueba con el ejemplo empaquetado en un `.pyz` y
arrancado con `python3 -I`.

## Memoria en reposo

**24384 KiB (unos 23,8 MiB)** de RSS, con el servidor recién arrancado y sin peticiones, en
CPython 3.12.13 sobre macOS (arm64, Apple M1 Pro), con Cero instalado por pip en un venv de prueba:

```bash
PUERTO=45111 python3 app.py & sleep 1.5; ps -o rss= -p $!
```

Son tres mediciones (24384, 24368 y 24416 KiB) en una sola máquina. En la misma corrida, el ejemplo
anterior, que importaba de tres submódulos, daba 23936, 24112 y 23888 KiB: `import cero` carga
ahora toda la API, también la validación, el vínculo y el saneado, y cuesta unos 400 KiB más.
