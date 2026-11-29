using System.Text;
using System.Text.Json;
using System.Text.Json.Nodes;

namespace Cero.Http;

public sealed class Peticion
{
    public Peticion(string verbo, string destino, IEnumerable<(string, string)>? cabeceras = null,
                    byte[]? cuerpo = null, string version = "HTTP/1.1")
    {
        Verbo = verbo;
        Destino = destino;
        Version = version;
        Cabeceras = [.. (cabeceras ?? []).Select(c => (c.Item1.ToLowerInvariant(), c.Item2))];
        Cuerpo = cuerpo ?? [];
        var sinFragmento = destino.Split('#')[0];
        var signo = sinFragmento.IndexOf('?');
        Camino = signo < 0 ? sinFragmento : sinFragmento[..signo];
        Consulta = signo < 0 ? "" : sinFragmento[(signo + 1)..];
    }

    public string Verbo { get; }
    public string Destino { get; }
    public string Camino { get; }
    public string Consulta { get; }
    public string Version { get; }
    public IReadOnlyList<(string Nombre, string Valor)> Cabeceras { get; }
    public byte[] Cuerpo { get; internal set; }
    public IReadOnlyDictionary<string, string> Variables { get; internal set; } = new Dictionary<string, string>();
    internal string Ruta { get; set; } = "";

    public IEnumerable<string> Todas(string nombre)
    {
        var buscado = nombre.ToLowerInvariant();
        return Cabeceras.Where(c => c.Nombre == buscado).Select(c => c.Valor);
    }

    public string? Cabecera(string nombre)
    {
        var valores = Todas(nombre).ToList();
        return valores.Count == 0 ? null : string.Join(", ", valores);
    }

    public string? Variable(string nombre) => Variables.GetValueOrDefault(nombre);

    public string Texto() => Encoding.UTF8.GetString(Cuerpo);

    public JsonNode? Json()
    {
        Finito();
        try
        {
            return JsonNode.Parse(Cuerpo, null, Formato.Documento);
        }
        catch (JsonException)
        {
            throw new Rechazo(400, "el cuerpo no es JSON válido");
        }
    }

    public JsonObject JsonObjeto() =>
        Json() as JsonObject ?? throw new Rechazo(400, "el cuerpo no es un objeto JSON");

    public JsonArray JsonLista() =>
        Json() as JsonArray ?? throw new Rechazo(400, "el cuerpo no es una lista JSON");

    public T Json<T>()
    {
        Finito();
        try
        {
            return JsonSerializer.Deserialize<T>(Cuerpo, Formato.Json) ?? throw new Rechazo(400, "el cuerpo es null");
        }
        catch (JsonException)
        {
            throw new Rechazo(400, $"el cuerpo no es un {typeof(T).Name} válido");
        }
    }

    void Finito()
    {
        var lector = new Utf8JsonReader(Cuerpo, new JsonReaderOptions { MaxDepth = Formato.Documento.MaxDepth });
        try
        {
            while (lector.Read())
                if (lector.TokenType == JsonTokenType.Number && (!lector.TryGetDouble(out var numero) || !double.IsFinite(numero)))
                    throw new Rechazo(400, "el cuerpo tiene un número fuera de rango");
        }
        catch (JsonException)
        {
            throw new Rechazo(400, "el cuerpo no es JSON válido");
        }
    }
}
