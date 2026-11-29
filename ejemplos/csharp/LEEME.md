# Ejemplo en C#

Tres rutas, con .NET 10 y sin ningún paquete de NuGet:

| Ruta | Respuesta |
|---|---|
| `GET /` | `{"hola":"mundo"}` |
| `GET /saludo/{nombre}` | `{"saludo":"hola, <nombre>"}` |
| `POST /eco` | el JSON recibido, o 400 si no es JSON |

```csharp
using Cero;

new Servidor()
    .Get("/", _ => new { hola = "mundo" })
    .Get("/saludo/{nombre}", c => new { saludo = $"hola, {c.Variable("nombre")}" })
    .Post("/eco", c => c.Json())
    .Escuchar();
```

Escucha en `127.0.0.1`, en el puerto 8080 o en el de la variable `PUERTO`. Para atender en todas las
interfaces —otra máquina, un contenedor—, se añade `.Direccion("0.0.0.0")` antes de `Escuchar()`.

## Empezar en C#

Cero todavía no está publicado en NuGet, así que se usa desde un clon del repositorio. Este ejemplo
lo referencia con una ruta relativa en [`Ejemplo.csproj`](Ejemplo.csproj):

```xml
<ProjectReference Include="../../csharp/Cero/Cero.csproj" />
```

En un proyecto propio, la misma línea con la ruta a donde esté el clon, o:

```bash
dotnet add reference ../Cero/csharp/Cero/Cero.csproj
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
dotnet run --file ../punta_a_punta_csharp.cs
```

Es un programa de un solo archivo, [`ejemplos/punta_a_punta_csharp.cs`](../punta_a_punta_csharp.cs):
compila el ejemplo, lo arranca en un puerto libre de `127.0.0.1`, comprueba las tres rutas, el 400,
el eco de `null`, que no reescapa `ñ` ni `<&>'` y que un sustituto suelto da 400, y lo para. Vive
fuera de esta carpeta para que el `.csproj` del ejemplo sea el de una aplicación mínima: un `.cs`
dentro de la carpeta entraría en la compilación del ejemplo.

## Memoria en reposo

Con el servidor recién arrancado y sin peticiones, en un Mac con M1 Pro, macOS 27.2.1 y el runtime
.NET 11.0.0 (el proyecto apunta a `net10.0` y sube de runtime con `RollForward`), tres arranques de
cada caso:

| Configuración | RSS |
|---|---|
| como está el ejemplo | 45 856 a 45 904 KiB (44,8 MiB) |
| sin los datos de cultura (`DOTNET_SYSTEM_GLOBALIZATION_INVARIANT=1`) | 43 504 a 43 728 KiB (42,5 a 42,7 MiB) |
| GC de servidor (`DOTNET_gcServer=1`) | 46 944 a 47 056 KiB (45,8 a 46,0 MiB) |

```bash
dotnet build -c Release
PUERTO=25431 dotnet bin/Release/net10.0/Ejemplo.dll & sleep 2; ps -o rss= -p $!; kill $!
```

Cero no depende de la cultura: compara y formatea siempre de forma invariante, así que una aplicación
que no formatee fechas ni números según el idioma del usuario puede ahorrarse unos 2 MiB con
`<InvariantGlobalization>true</InvariantGlobalization>` en su `.csproj`. El ejemplo no lo lleva para
quedarse en lo que necesita una aplicación mínima. El GC de estación de trabajo es el que .NET pone
por defecto en una aplicación de consola; el de servidor gasta más en reposo y no se activa aquí.

Las de los otros lenguajes se midieron otros días: solo comparan de verdad las que se hacen en la
misma corrida.
