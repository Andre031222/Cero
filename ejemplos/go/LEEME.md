# Empezar en Go

Una API de tres rutas con Cero, sin más dependencias que el módulo de Cero, que a su vez solo usa la
biblioteca estándar.

## En un proyecto nuevo

```bash
mkdir mi-api && cd mi-api
go mod init mi-api
go get github.com/Andre031222/Cero/go
```

Después, `main.go`:

```go
package main

import (
	"log"
	"os"
	"strconv"

	cero "github.com/Andre031222/Cero/go"
)

func main() {
	puerto, err := strconv.Atoi(os.Getenv("PUERTO"))
	if err != nil {
		puerto = 8080
	}
	log.Fatal(cero.Nuevo().
		Get("/", func(*cero.Peticion) (cero.Respuesta, error) {
			return cero.JSON(map[string]string{"hola": "mundo"}), nil
		}).
		Get("/saludo/{nombre}", func(p *cero.Peticion) (cero.Respuesta, error) {
			return cero.JSON(map[string]string{"saludo": "hola, " + p.Variable("nombre")}), nil
		}).
		Post("/eco", func(p *cero.Peticion) (cero.Respuesta, error) {
			v, err := p.JSON()
			return cero.JSON(v), err
		}).
		Direccion("127.0.0.1").
		Escuchar(puerto))
}
```

Y arrancarlo:

```bash
go run .
curl 127.0.0.1:8080/
curl 127.0.0.1:8080/saludo/ana
curl -d '{"a":1}' 127.0.0.1:8080/eco
```

Las respuestas son `{"hola":"mundo"}`, `{"saludo":"hola, ana"}` y el mismo JSON que se mandó. Un
cuerpo que no es JSON da 400: `p.JSON()` devuelve un error de Cero con ese estado, y la acción lo
pasa tal cual.

`PUERTO` cambia el puerto: `PUERTO=9000 go run .` en un shell POSIX, `$env:PUERTO=9000; go run .`
en PowerShell. El ejemplo solo escucha en `127.0.0.1`, la propia máquina, que es también lo que
hace `Servidor` si no se le dice nada. Para atender en todas las interfaces —otra máquina, un
contenedor—, cambiar la línea por `.Direccion("0.0.0.0")`.

## Esta carpeta

Aquí `go.mod` lleva `replace github.com/Andre031222/Cero/go => ../../go`, para que la prueba corra
contra el código del repositorio y no contra la última versión subida. `punta_a_punta_test.go`
compila el ejemplo, lo arranca en un puerto libre de `127.0.0.1` y comprueba las tres rutas, `HEAD`
y el 400:

```bash
go test -v ./...
```

## Memoria

En reposo, recién arrancado y sin haber atendido ninguna petición, el ejemplo ocupa **5,4 MiB de
memoria residente** (5632, 5440 y 5632 KB en tres arranques). Tras una petición sube a 6,0 MiB
(6176, 5968 y 6176 KB). El binario pesa 4 927 650 bytes. Medido en macOS 27.2.1
sobre arm64, con Go 1.27.4:

```bash
go build -o /tmp/ejemplo .
PUERTO=23080 /tmp/ejemplo & P=$!; sleep 1; ps -o rss= -p $P; kill $P
```

Es más que Rust y C++, que no llevan recolector ni planificador de goroutines, y menos que Python,
PHP y Java.
