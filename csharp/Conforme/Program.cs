using Cero.Http;

var puerto = args.Length > 0 ? int.Parse(args[0]) : 8777;
var servidor = Servidor.Vacio()
    .Get("/", _ => "ok")
    .Get("/eco", p => p.Cuerpo)
    .Post("/eco", p => p.Cuerpo)
    .Get("/grande", _ => new byte[1 << 20])
    .Get("/descarga", _ => new byte[32 << 20])
    .Get("/rut/a/{x}", p => "x=" + p.Variable("x"))
    .Get("/falla/excepcion", _ => throw new InvalidOperationException("SECRETO-7f3"));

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

Console.Error.WriteLine($"cero escucha en 127.0.0.1:{puerto}");
servidor.Escuchar(puerto);
return 0;
