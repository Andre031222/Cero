using System.Text;
using System.Text.Json;

namespace Cero;

public sealed record Respuesta(int Estado, IReadOnlyList<(string Nombre, string Valor)> Cabeceras, byte[] Cuerpo)
{
    static readonly HashSet<string> Encuadre = ["content-length", "transfer-encoding", "connection"];

    public static Respuesta Vacia(int estado = 204) => new(estado, [], []);

    public static Respuesta Texto(string texto, int estado = 200) =>
        new(estado, [("Content-Type", "text/plain; charset=utf-8")], Encoding.UTF8.GetBytes(texto));

    public static Respuesta Json(object? valor, int estado = 200) =>
        new(estado, [("Content-Type", "application/json")],
            JsonSerializer.SerializeToUtf8Bytes(valor, valor?.GetType() ?? typeof(object), Formato.Json));

    public static Respuesta Bytes(byte[] cuerpo, string tipo = "application/octet-stream", int estado = 200) =>
        new(estado, [("Content-Type", tipo)], cuerpo);

    public static Respuesta Redirigir(string destino, int estado = 302) => new(estado, [("Location", destino)], []);

    public static Respuesta Descarga(byte[] cuerpo, string nombre, string tipo = "application/octet-stream") =>
        new(200, [("Content-Type", tipo), ("Content-Disposition", $"attachment; filename=\"{Saneado.Nombre(nombre)}\"")], cuerpo);

    public Respuesta Con(string nombre, string valor) =>
        this with { Cabeceras = [.. Cabeceras.Where(c => !c.Nombre.Equals(nombre, StringComparison.OrdinalIgnoreCase)), (nombre, valor)] };

    internal static Respuesta De(object? valor) => valor switch
    {
        Respuesta respuesta => respuesta,
        null => Vacia(),
        string texto => Texto(texto),
        byte[] bytes => Bytes(bytes),
        _ => Json(valor),
    };

    internal bool LlevaCuerpo => Estado is not (204 or 304) && Estado >= 200;

    internal byte[] Cabeza(string? conexion)
    {
        if (Estado is < 200 or > 599)
            throw new InvalidOperationException($"estado de respuesta fuera de 200 a 599: {Estado}");
        var texto = new StringBuilder($"HTTP/1.1 {Estado} {Formato.Frases.GetValueOrDefault(Estado, "")}\r\n");
        texto.Append($"Date: {DateTime.UtcNow:r}\r\n");
        foreach (var (nombre, valor) in Cabeceras)
        {
            if (!Http1.EsToken(nombre))
                throw new InvalidOperationException("nombre de cabecera de respuesta que no es un token");
            if (valor.Any(c => c is < ' ' and not '\t' or '\x7f' or > '\xff'))
                throw new InvalidOperationException($"cabecera de respuesta con un carácter de control o fuera de Latin-1: {nombre}");
            if (!Encuadre.Contains(nombre.ToLowerInvariant()))
                texto.Append($"{nombre}: {valor}\r\n");
        }
        if (LlevaCuerpo)
            texto.Append($"Content-Length: {Cuerpo.Length}\r\n");
        if (conexion is not null)
            texto.Append($"Connection: {conexion}\r\n");
        return Encoding.Latin1.GetBytes(texto.Append("\r\n").ToString());
    }
}
