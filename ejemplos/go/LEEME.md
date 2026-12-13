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

import cero "github.com/Andre031222/Cero/go"

func main() {
	cero.Servidor().
		Get("/", func(*cero.Peticion) any { return map[string]string{"hola": "mundo"} }).
		Get("/saludo/{nombre}", func(p *cero.Peticion) any {
			return map[string]string{"saludo": "hola, " + p.Variable("nombre")}
		}).
		Post("/eco", func(p *cero.Peticion) any { return cero.JSON[any](p) }).
		Escuchar()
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
cuerpo que no es JSON da 400 sin que la acción lo compruebe: lo hace `cero.JSON`.

`Escuchar()` toma el puerto de `PUERTO`, o 8080: `PUERTO=9000 go run .` en un shell POSIX,
`$env:PUERTO=9000; go run .` en PowerShell. Solo escucha en `127.0.0.1`, la propia máquina. Para
atender en todas las interfaces —otra máquina, un contenedor—, se añade `.Direccion("0.0.0.0")`
antes de `Escuchar()`.

Al recibir `SIGTERM`, termina las peticiones que tiene a medias, hasta 10 s, y sale con 0. La
aplicación no escribe nada para eso.

## Esta carpeta

Aquí `go.mod` lleva `replace github.com/Andre031222/Cero/go => ../../go`, para que la prueba corra
contra el código del repositorio y no contra la última versión subida. `punta_a_punta_test.go`
compila el ejemplo, lo arranca en un puerto libre de `127.0.0.1` y comprueba las tres rutas, `HEAD`
y el 400:

```bash
go test -v ./...
```

## Memoria

En reposo, recién arrancado y sin haber atendido ninguna petición, el ejemplo ocupa **5,6 MiB de
memoria residente** (5648, 5744 y 5712 KB en tres arranques). Tras una petición sube a 6,0 MiB
(6144, 6208 y 6176 KB). El binario pesa 4 983 778 bytes. Medido en macOS 27.2.1
sobre arm64, con Go 1.27.4:

```bash
go build -o /tmp/ejemplo .
PUERTO=23080 /tmp/ejemplo & P=$!; sleep 1; ps -o rss= -p $P; kill $P
```

Es más que Rust y C++, que no llevan recolector ni planificador de goroutines, y menos que Python,
PHP y Java.
