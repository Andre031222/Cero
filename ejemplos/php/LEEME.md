# Ejemplo en PHP

Tres rutas, con PHP 8.5 en la línea de órdenes y nada más: ni Composer, ni php-fpm, ni Apache.

| Ruta | Respuesta |
|---|---|
| `GET /` | `{"hola":"mundo"}` |
| `GET /saludo/{nombre}` | `{"saludo":"hola, <nombre>"}` |
| `POST /eco` | el JSON recibido, o 400 si no es JSON |

```php
Servidor::vacio()
    ->get('/', fn() => ['hola' => 'mundo'])
    ->get('/saludo/{nombre}', fn(Peticion $p) => ['saludo' => 'hola, ' . $p->variable('nombre')])
    ->post('/eco', fn(Peticion $p) => Respuesta::json($p->json()))
    ->escuchar((int) (getenv('PUERTO') ?: 8080));
```

Escucha en `127.0.0.1`, en el puerto 8080 o en el de la variable `PUERTO`. Para atender en todas
las interfaces, `->direccion('0.0.0.0')` antes de `escuchar`.

```bash
php app.php
curl 127.0.0.1:8080/
curl 127.0.0.1:8080/saludo/ana
curl -d '{"a":1}' 127.0.0.1:8080/eco
```

`app.php` carga Cero con `require __DIR__ . '/../../php/cero.php'`, es decir, desde el repositorio.
En una aplicación propia se copia la carpeta `php/` y se apunta el `require` a su `cero.php`.

## Prueba de punta a punta

```bash
php prueba_punta_a_punta.php
```

Arranca `app.php` en un puerto libre de 127.0.0.1 y comprueba las tres rutas, un objeto vacío que
vuelve como objeto vacío en el eco y el 400 de un JSON mal formado.

## Memoria en reposo

**26 704 a 26 848 KiB (unos 26 MiB)** de RSS, en tres arranques, con el servidor recién arrancado y
sin peticiones. PHP 8.5.10 de Homebrew (NTS), macOS 26.6.2 sobre arm64:

```bash
PUERTO=18521 php app.php & sleep 1; ps -o rss= -p $!; kill $!
```

Casi todo es el propio intérprete: este PHP carga 67 extensiones (`php -m`), y con `php -n`, sin
`php.ini`, siguen siendo 67 y la memoria es la misma (26 592 a 26 736 KiB en otros tres arranques).
Es una sola máquina; un PHP compilado con menos extensiones debería ocupar menos, pero no se ha
medido.
