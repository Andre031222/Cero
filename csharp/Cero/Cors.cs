namespace Cero;

public sealed class Cors
{
    readonly HashSet<string> origenes;
    readonly bool todos;
    readonly bool credenciales;
    readonly string[] metodos;
    readonly string[] cabeceras;
    readonly int maxAge;

    public Cors(
        IEnumerable<string> origenes,
        bool credenciales = false,
        string[]? metodos = null,
        string[]? cabeceras = null,
        int maxAge = 600)
    {
        this.origenes = [.. origenes];
        todos = this.origenes.Contains("*");
        if (credenciales && todos)
            throw new ArgumentException("CORS con credenciales necesita una lista de orígenes, no el comodín");
        this.credenciales = credenciales;
        this.metodos = metodos ?? ["GET", "HEAD", "POST", "PUT", "PATCH", "DELETE"];
        this.cabeceras = cabeceras ?? ["Content-Type", "X-CSRF-Token"];
        this.maxAge = maxAge;
    }

    bool Admite(string metodo, string? pedidas)
    {
        if (!metodos.Contains(metodo))
            return false;
        var permitidas = cabeceras.Select(c => c.ToLowerInvariant()).ToHashSet();
        foreach (var parte in (pedidas ?? "").Split(','))
        {
            var nombre = parte.Trim().ToLowerInvariant();
            if (nombre.Length > 0 && !permitidas.Contains(nombre))
                return false;
        }
        return true;
    }

    internal (int? Estado, (string Nombre, string Valor)[] Cabeceras) Decidir(
        string verbo, string? origen, string? metodoPedido, string? cabecerasPedidas)
    {
        List<(string, string)> extra = [("Vary", "Origin")];
        var preflight = verbo == "OPTIONS" && origen is not null && metodoPedido is not null;
        if (origen is null)
            return (null, [.. extra]);
        if (!todos && !origenes.Contains(origen))
            return (preflight ? 403 : null, [.. extra]);
        if (preflight && !Admite(metodoPedido!, cabecerasPedidas))
            return (403, [.. extra]);
        extra.Add(("Access-Control-Allow-Origin", todos ? "*" : origen));
        if (credenciales)
            extra.Add(("Access-Control-Allow-Credentials", "true"));
        if (!preflight)
            return (null, [.. extra]);
        extra.Add(("Access-Control-Allow-Methods", string.Join(", ", metodos)));
        extra.Add(("Access-Control-Allow-Headers", string.Join(", ", cabeceras)));
        extra.Add(("Access-Control-Max-Age", maxAge.ToString()));
        return (204, [.. extra]);
    }
}
