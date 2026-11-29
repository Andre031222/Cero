using System.Diagnostics;
using System.Net;
using System.Net.Sockets;
using System.Text;
using System.Text.Json.Nodes;

var ejemplo = Path.Combine((string)AppContext.GetData("EntryPointFileDirectoryPath")!, "csharp");
var construir = Process.Start(new ProcessStartInfo("dotnet", ["build", "-c", "Release", "-nologo", "-v", "q"]) { WorkingDirectory = ejemplo })!;
await construir.WaitForExitAsync();
if (construir.ExitCode != 0)
    return Fallar("el ejemplo no compila");

var oyente = new TcpListener(IPAddress.Loopback, 0);
oyente.Start();
var puerto = ((IPEndPoint)oyente.LocalEndpoint).Port;
oyente.Stop();

var arranque = new ProcessStartInfo("dotnet", [Path.Combine(ejemplo, "bin", "Release", "net10.0", "Ejemplo.dll")]);
arranque.Environment["PUERTO"] = puerto.ToString();
using var proceso = Process.Start(arranque)!;
using var http = new HttpClient { BaseAddress = new Uri($"http://127.0.0.1:{puerto}"), Timeout = TimeSpan.FromSeconds(5) };
try
{
    var limite = Stopwatch.StartNew();
    while (true)
    {
        try
        {
            using var socket = new Socket(AddressFamily.InterNetwork, SocketType.Stream, ProtocolType.Tcp);
            await socket.ConnectAsync(IPAddress.Loopback, puerto);
            break;
        }
        catch (SocketException) when (limite.Elapsed < TimeSpan.FromSeconds(15))
        {
            await Task.Delay(50);
        }
    }

    var fallos = 0;
    async Task Comprobar(string que, Func<Task<bool>> prueba)
    {
        var ok = await prueba();
        Console.WriteLine($"  {(ok ? "OK" : "XX")} {que}");
        fallos += ok ? 0 : 1;
    }

    await Comprobar("GET / da {\"hola\":\"mundo\"}", async () => await http.GetStringAsync("/") == """{"hola":"mundo"}""");
    await Comprobar("GET /saludo/ana saluda a ana", async () => await http.GetStringAsync("/saludo/ana") == """{"saludo":"hola, ana"}""");
    var enviado = """{"a":[1,2],"b":{"c":"ñ"}}""";
    await Comprobar("POST /eco devuelve el mismo JSON", async () =>
    {
        var respuesta = await http.PostAsync("/eco", new StringContent(enviado, Encoding.UTF8, "application/json"));
        return respuesta.IsSuccessStatusCode && JsonNode.DeepEquals(JsonNode.Parse(enviado), JsonNode.Parse(await respuesta.Content.ReadAsStringAsync()));
    });
    await Comprobar("POST /eco con algo que no es JSON da 400", async () =>
        (await http.PostAsync("/eco", new StringContent("no es json"))).StatusCode == HttpStatusCode.BadRequest);
    await Comprobar("POST /eco con null devuelve null en JSON", async () =>
    {
        var respuesta = await http.PostAsync("/eco", new StringContent("null"));
        return respuesta.StatusCode == HttpStatusCode.OK && respuesta.Content.Headers.ContentType?.MediaType == "application/json"
            && await respuesta.Content.ReadAsStringAsync() == "null";
    });
    var marcas = """{"t":"ñé<&>'"}""";
    await Comprobar("POST /eco no reescapa ñ, é ni <&>'", async () =>
        await (await http.PostAsync("/eco", new StringContent(marcas))).Content.ReadAsStringAsync() == marcas);
    await Comprobar("POST /eco con un sustituto suelto da 400", async () =>
        (await http.PostAsync("/eco", new StringContent("\"\\ud800\""))).StatusCode == HttpStatusCode.BadRequest);
    Console.WriteLine($"\n7 pruebas · {7 - fallos} pasan · {fallos} fallan");
    return fallos == 0 ? 0 : 1;
}
finally
{
    proceso.Kill();
    await proceso.WaitForExitAsync();
}

static int Fallar(string motivo)
{
    Console.WriteLine($"  XX {motivo}");
    return 1;
}
