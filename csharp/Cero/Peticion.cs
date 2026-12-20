using System.Text;
using System.Text.Json;

namespace Cero;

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
    internal IReadOnlyDictionary<string, string> Variables { get; set; } = new Dictionary<string, string>();
    internal string Ruta { get; set; } = "";
    public bool Segura { get; set; }
    public string Cliente { get; set; } = "";
    public string Usuario { get; set; } = "";
    internal IAlmacenSesiones? Sesiones { get; set; }
    internal Sesion? Abierta { get; set; }

    public Sesion Sesion() => SesionAbierta() ?? (Abierta = new Sesion(Sesiones!, null, []));

    public string TokenCsrf()
    {
        var sesion = Sesion();
        if (sesion.Leer(Cero.Sesion.Csrf) is { } token)
            return token;
        token = Cero.Sesion.Identificador();
        sesion.Poner(Cero.Sesion.Csrf, token);
        return token;
    }

    internal Sesion? SesionAbierta()
    {
        if (Sesiones is null)
            throw new InvalidOperationException("esta petición no tiene sesiones: un aviso no las usa");
        if (Abierta is null && Cero.Sesion.IdDe(Todas("cookie")) is { } id && Sesiones.Abrir(id) is { } datos)
            Abierta = new Sesion(Sesiones, id, datos);
        return Abierta;
    }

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

    public int VariableEntero(string nombre) =>
        int.TryParse(Variable(nombre), System.Globalization.NumberStyles.Integer, System.Globalization.CultureInfo.InvariantCulture, out var v)
            ? v
            : throw new Rechazo(400, $"la variable {nombre} debe ser un entero");

    public double VariableNumero(string nombre) =>
        double.TryParse(Variable(nombre), System.Globalization.NumberStyles.Float, System.Globalization.CultureInfo.InvariantCulture, out var v) && double.IsFinite(v)
            ? v
            : throw new Rechazo(400, $"la variable {nombre} debe ser un número");

    public bool VariableBool(string nombre) => (Variable(nombre) ?? "").ToLowerInvariant() switch
    {
        "true" or "1" or "si" or "sí" => true,
        "false" or "0" or "no" => false,
        _ => throw new Rechazo(400, $"la variable {nombre} debe ser booleana"),
    };

    public string? Parametro(string nombre, string? defecto = null)
    {
        foreach (var par in Consulta.Split('&', StringSplitOptions.RemoveEmptyEntries))
        {
            var eq = par.IndexOf('=');
            var k = Uri.UnescapeDataString((eq < 0 ? par : par[..eq]).Replace('+', ' '));
            if (k == nombre)
                return eq < 0 ? "" : Uri.UnescapeDataString(par[(eq + 1)..].Replace('+', ' '));
        }
        return defecto;
    }

    public string Texto() => Encoding.UTF8.GetString(Cuerpo);

    public JsonElement Json()
    {
        Finito();
        try
        {
            using var documento = JsonDocument.Parse(Cuerpo, Formato.Documento);
            return documento.RootElement.Clone();
        }
        catch (JsonException)
        {
            throw new Rechazo(400, "el cuerpo no es JSON válido");
        }
    }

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
            {
                if (lector.TokenType == JsonTokenType.Number && (!lector.TryGetDouble(out var numero) || !double.IsFinite(numero)))
                    throw new Rechazo(400, "el cuerpo tiene un número fuera de rango");
                if (lector.TokenType is JsonTokenType.String or JsonTokenType.PropertyName)
                    lector.GetString();
            }
        }
        catch (Exception fallo) when (fallo is JsonException or InvalidOperationException)
        {
            throw new Rechazo(400, "el cuerpo no es JSON válido");
        }
    }
}
