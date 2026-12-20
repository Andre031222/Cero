using System.Text.Json;
using Cero;

var avisos = 0;
var cobros = 0;
var servidor = new Servidor()
    .Get("/", _ => "cero, conforme\n")
    .Get("/eco", c => c.Cuerpo)
    .Post("/eco", c => c.Cuerpo)
    .Post("/cabecera", c => Respuesta.Texto("ok").Con("X-Valor", c.Texto()))
    .Get("/grande", _ => new byte[1 << 20])
    .Get("/descarga", _ => new byte[32 << 20])
    .Get("/rut/a/{x}", c => "x=" + c.Variable("x"))
    .Get("/falla/excepcion", _ => throw new InvalidOperationException("SECRETO-7f3"))
    .Usar((c, siguiente) =>
    {
        if (c.Camino == "/pagos/protegido")
            c.TokenCsrf();
        return siguiente();
    })
    .Csrf("/eco", "/cabecera", "/pagos/cobro")
    .Post("/pagos/protegido", _ => "protegido")
    .Aviso("/pagos/aviso", "cero-conformidad-pagos-no-es-un-secreto", async c =>
    {
        var evento = c.Json();
        if (evento.TryGetProperty("espera", out var espera) && espera.ValueKind == JsonValueKind.Number)
            await Task.Delay(espera.GetInt32());
        if (evento.TryGetProperty("tipo", out var tipo) && tipo.ValueKind == JsonValueKind.String && tipo.GetString() == "falla")
            throw new InvalidOperationException("el aviso de prueba falla a propósito");
        Interlocked.Increment(ref avisos);
        return new { id = evento.TryGetProperty("id", out var id) ? id.Clone() : default };
    })
    .Post("/pagos/cobro", async c =>
    {
        var pedido = c.Json();
        var numero = Interlocked.Increment(ref cobros);
        if (pedido.TryGetProperty("espera", out var espera) && espera.ValueKind == JsonValueKind.Number)
            await Task.Delay(espera.GetInt32());
        if (pedido.TryGetProperty("falla", out var falla) && falla.ValueKind == JsonValueKind.True)
            throw new InvalidOperationException("el cobro de prueba falla a propósito");
        if (pedido.TryGetProperty("irrepresentable", out var irrepresentable) && irrepresentable.ValueKind == JsonValueKind.True)
            return new { cobro = double.NaN };
        var monto = pedido.TryGetProperty("monto", out var pedida) ? pedida : default;
        if (pedido.TryGetProperty("relleno", out var relleno))
            return new { cobro = numero, monto, relleno = new string('a', relleno.GetInt32()) };
        return new { cobro = numero, monto };
    })
    .Idempotente()
    .Get("/pagos/cuenta", _ => new { avisos = Volatile.Read(ref avisos), cobros = Volatile.Read(ref cobros) });

if (Environment.GetEnvironmentVariable("CERO_CUPO") is { } textoCupo)
{
    if (!int.TryParse(textoCupo, out var cupo) || cupo <= 0)
    {
        Console.Error.WriteLine("cero no arranca: CERO_CUPO tiene que ser un entero positivo");
        return 2;
    }
    servidor.Limite(cupo, TimeSpan.FromMinutes(1));
}

if (Environment.GetEnvironmentVariable("CERO_CORS") is { Length: > 0 } origenesCors)
    servidor.Cors(new Cors(origenesCors.Split(',', StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries)));

if (args.Length == 0)
{
    servidor.Escuchar();
    return 0;
}

if (args.Length > 1)
{
    var plazo = TimeSpan.FromMilliseconds(int.Parse(args[1]));
    try
    {
        servidor.Espera(plazo).Inactividad(2 * plazo);
    }
    catch (ArgumentOutOfRangeException fallo)
    {
        Console.Error.WriteLine($"cero no arranca: plazo inválido: {fallo.Message}");
        return 2;
    }
}

var puerto = int.Parse(args[0]);
Console.Error.WriteLine($"cero escucha en 127.0.0.1:{puerto}");
servidor.Escuchar(puerto);
return 0;
