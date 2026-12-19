namespace Cero;

sealed class Patron
{
    readonly string[] segmentos;

    public Patron(string texto)
    {
        if (!texto.StartsWith('/'))
            throw new ArgumentException($"el patrón {texto} debe empezar por /");
        Texto = texto;
        segmentos = Trozos(texto);
        for (var i = 0; i < segmentos.Length; i++)
        {
            var segmento = segmentos[i];
            if (segmento == "*")
            {
                if (i != segmentos.Length - 1)
                    throw new ArgumentException($"el comodín de {texto} solo puede ir al final");
            }
            else if (segmento.Contains('{') || segmento.Contains('}'))
            {
                var nombre = segmento.Length > 2 ? segmento[1..^1] : "";
                if (segmento[0] != '{' || segmento[^1] != '}' || nombre.Length == 0 || nombre.IndexOfAny(['{', '}', '*']) >= 0)
                    throw new ArgumentException($"variable mal formada en {texto}: {segmento}");
            }
            else if (segmento.Length == 0 || segmento.Contains('*'))
                throw new ArgumentException($"segmento mal formado en {texto}: {segmento}");
        }
        Peso = [.. segmentos.Select(s => s == "*" ? 2 : s.StartsWith('{') ? 1 : 0)];
    }

    public string Texto { get; }

    public int[] Peso { get; }

    public bool Igual(Patron otro) =>
        segmentos.Select(Forma).SequenceEqual(otro.segmentos.Select(Forma));

    static string Forma(string segmento) => segmento.StartsWith('{') ? "{}" : segmento;

    static string[] Trozos(string camino)
    {
        var limpio = camino.StartsWith('/') ? camino[1..] : camino;
        if (limpio.EndsWith('/'))
            limpio = limpio[..^1];
        return limpio.Length == 0 ? [] : limpio.Split('/');
    }

    public IReadOnlyDictionary<string, string>? Casar(string camino)
    {
        var partes = Trozos(camino);
        var comodin = segmentos.Length > 0 && segmentos[^1] == "*";
        var fijos = comodin ? segmentos.Length - 1 : segmentos.Length;
        if (comodin ? partes.Length <= fijos : partes.Length != fijos)
            return null;
        var variables = new Dictionary<string, string>();
        for (var i = 0; i < fijos; i++)
        {
            if (segmentos[i].StartsWith('{'))
            {
                if (partes[i].Length == 0)
                    return null;
                variables[segmentos[i][1..^1]] = partes[i];
            }
            else if (segmentos[i] != partes[i])
                return null;
        }
        if (comodin)
            variables["*"] = string.Join('/', partes[fijos..]);
        return variables;
    }
}

abstract record Resultado;

sealed record Resuelto(Func<Peticion, Task<object?>?> Accion, IReadOnlyDictionary<string, string> Variables, string Patron, bool Aviso) : Resultado;

sealed record NoEncontrado : Resultado;

sealed record NoPermitido(IReadOnlyList<string> Verbos) : Resultado;

sealed class Router
{
    readonly List<(string Verbo, Patron Patron, Func<Peticion, Task<object?>?> Accion, bool Aviso)> rutas = [];

    static readonly Comparer<int[]> PorPeso = Comparer<int[]>.Create((a, b) =>
    {
        for (var i = 0; i < Math.Min(a.Length, b.Length); i++)
            if (a[i] != b[i])
                return a[i].CompareTo(b[i]);
        return a.Length.CompareTo(b.Length);
    });

    public Router Agregar(string verbo, string patron, Func<Peticion, Task<object?>?> accion, bool aviso = false)
    {
        var nuevo = new Patron(patron);
        if (rutas.Any(r => r.Verbo == verbo && r.Patron.Igual(nuevo)))
            throw new ArgumentException($"ruta duplicada: {verbo} {patron}");
        rutas.Add((verbo, nuevo, accion, aviso));
        return this;
    }

    public Resultado Resolver(string verbo, string camino)
    {
        var casan = rutas.Select(r => (r.Verbo, r.Patron, r.Accion, r.Aviso, Variables: r.Patron.Casar(camino)))
                         .Where(r => r.Variables is not null).ToList();
        if (casan.Count == 0)
            return new NoEncontrado();
        foreach (var buscado in verbo == "HEAD" ? new[] { "HEAD", "GET" } : [verbo])
        {
            var candidatos = casan.Where(c => c.Verbo == buscado).ToList();
            if (candidatos.Count > 0)
            {
                var elegido = candidatos.MinBy(c => c.Patron.Peso, PorPeso);
                return new Resuelto(elegido.Accion, elegido.Variables!, elegido.Patron.Texto, elegido.Aviso);
            }
        }
        var verbos = casan.Select(c => c.Verbo).ToHashSet();
        if (verbos.Contains("GET"))
            verbos.Add("HEAD");
        return new NoPermitido([.. verbos.Order(StringComparer.Ordinal)]);
    }
}
