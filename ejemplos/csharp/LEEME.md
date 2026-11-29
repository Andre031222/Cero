# Ejemplo en C#

Tres rutas, con .NET 10 y sin ningún paquete de NuGet:

| Ruta | Respuesta |
|---|---|
| `GET /` | `{"hola":"mundo"}` |
| `GET /saludo/{nombre}` | `{"saludo":"hola, <nombre>"}` |
| `POST /eco` | el JSON recibido, o 400 si no es JSON |

```csharp
using Cero.Http;

var puerto = int.TryParse(Environment.GetEnvironmentVariable("PUERTO"), out var elegido) ? elegido : 8080;
Servidor.Vacio()
    .Get("/", _ => new { hola = "mundo" })
    .Get("/saludo/{nombre}", c => new { saludo = $"hola, {c.Variable("nombre")}" })
    .Post("/eco", c => Respuesta.Json(c.Json()))
    .Direccion("127.0.0.1")
    .Escuchar(puerto);
```

Escucha en `127.0.0.1`, en el puerto 8080 o en el de la variable `PUERTO`. Para atender en todas las
interfaces —otra máquina, un contenedor—, cambiar la línea por `.Direccion("0.0.0.0")`.

## Empezar en C#

Cero todavía no está publicado en NuGet, así que se usa desde un clon del repositorio. Este ejemplo
lo referencia con una ruta relativa en [`Ejemplo.csproj`](Ejemplo.csproj):

```xml
<ProjectReference Include="../../csharp/Cero.Http/Cero.Http.csproj" />
```

En un proyecto propio, la misma línea con la ruta a donde esté el clon, o:

```bash
dotnet add reference ../Cero/csharp/Cero.Http/Cero.Http.csproj
```

Arrancar y probar, desde esta carpeta:

```bash
dotnet run -c Release
curl 127.0.0.1:8080/
curl 127.0.0.1:8080/saludo/ana
curl -d '{"a":1}' 127.0.0.1:8080/eco
```

## Prueba de punta a punta

```bash
dotnet run --file pruebas/punta_a_punta.cs
```

Es un programa de un solo archivo: compila el ejemplo, lo arranca en un puerto libre de
`127.0.0.1`, comprueba las tres rutas y el 400, y lo para. `--file` hace falta porque en esta
carpeta hay un `.csproj`, y sin él `dotnet run` le pasaría el archivo al ejemplo como argumento.

## Memoria en reposo

Con el servidor recién arrancado y sin peticiones, en un Mac con M1 Pro, macOS 27.2.1 y el runtime
.NET 11.0.0 (el proyecto apunta a `net10.0` y sube de runtime con `RollForward`), tres arranques de
cada caso:

| Configuración | RSS |
|---|---|
| como está el ejemplo, con `InvariantGlobalization` | 43 104 a 43 248 KiB (42,2 MiB) |
| GC de servidor (`DOTNET_gcServer=1`) | 44 192 a 44 336 KiB (43,2 MiB) |

```bash
dotnet build -c Release
PUERTO=25431 dotnet bin/Release/net10.0/Ejemplo.dll & sleep 2; ps -o rss= -p $!; kill $!
```

El ejemplo lleva `InvariantGlobalization` porque Cero no depende de la cultura: compara y formatea
siempre de forma invariante. Una aplicación que formatee fechas o números según el idioma del
usuario tiene que quitarlo. El GC de estación de trabajo es el que .NET pone por defecto en una
aplicación de consola; el de servidor gasta más en reposo y no se activa aquí.

Las de los otros lenguajes se midieron otros días: solo comparan de verdad las que se hacen en la
misma corrida.
