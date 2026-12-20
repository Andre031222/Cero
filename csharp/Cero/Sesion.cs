using System.Security.Cryptography;

namespace Cero;

public sealed class SesionInvalidada() : InvalidOperationException("la sesión está invalidada");

public interface IAlmacenSesiones
{
    void Crear(string id, IReadOnlyDictionary<string, string> datos);
    Dictionary<string, string>? Abrir(string id);
    void Cambiar(string id, IReadOnlyDictionary<string, string?> cambios);
    bool Renombrar(string viejo, string nuevo);
    void Borrar(string id);
}

public sealed class Sesion
{
    internal const string Csrf = "csrf";
    const string Galleta = "cero_sid";
    const int Largo = 64;

    readonly IAlmacenSesiones almacen;
    readonly Dictionary<string, string> datos;
    readonly Dictionary<string, string?> cambios = [];
    readonly string? original;
    string id;
    bool invalidada;

    internal Sesion(IAlmacenSesiones almacen, string? id, Dictionary<string, string> datos)
    {
        this.almacen = almacen;
        this.datos = datos;
        original = id;
        this.id = id ?? Identificador();
    }

    public string? Leer(string clave)
    {
        Viva();
        return datos.GetValueOrDefault(clave);
    }

    public void Poner(string clave, string valor)
    {
        Viva();
        cambios[clave] = datos[clave] = valor;
    }

    public void Quitar(string clave)
    {
        Viva();
        datos.Remove(clave);
        cambios[clave] = null;
    }

    public void Rotar()
    {
        Quitar(Csrf);
        id = Identificador();
    }

    public void Invalidar()
    {
        if (!invalidada && original is not null)
            almacen.Borrar(original);
        invalidada = true;
    }

    void Viva()
    {
        if (invalidada)
            throw new SesionInvalidada();
    }

    internal string? Guardar(bool segura)
    {
        if (invalidada)
            return null;
        if (original is null)
        {
            if (datos.Count == 0)
                return null;
            almacen.Crear(id, datos);
        }
        else
        {
            if (id != original && !almacen.Renombrar(original, id))
                return null;
            if (cambios.Count > 0)
                almacen.Cambiar(id, cambios);
            if (id == original)
                return null;
        }
        return $"{Galleta}={id}; Path=/; HttpOnly; SameSite=Lax{(segura ? "; Secure" : "")}";
    }

    internal static string Identificador() => RandomNumberGenerator.GetHexString(Largo, true);

    internal static string? IdDe(IEnumerable<string> galletas)
    {
        var par = galletas.SelectMany(g => g.Split(';')).Select(p => p.Trim()).FirstOrDefault(p => p.StartsWith(Galleta + "=", StringComparison.Ordinal));
        var id = par?[(Galleta.Length + 1)..];
        return id?.Length == Largo && id.All(char.IsAsciiHexDigitLower) ? id : null;
    }
}

public sealed class SesionesEnMemoria(TimeSpan? inactividad = null, int maximo = 100_000) : IAlmacenSesiones
{
    sealed record Fila(Dictionary<string, string> Datos)
    {
        public required string Id { get; set; }
        public long Tocada { get; set; } = Environment.TickCount64;
    }

    readonly long plazo = (long)(inactividad ?? TimeSpan.FromMinutes(30)).TotalMilliseconds;
    readonly Dictionary<string, LinkedListNode<Fila>> filas = [];
    readonly LinkedList<Fila> porUso = [];
    readonly Lock cerrojo = new();

    internal int Cuantas => filas.Count;

    public void Crear(string id, IReadOnlyDictionary<string, string> datos)
    {
        lock (cerrojo)
        {
            Buscar(id);
            if (filas.Count >= maximo)
                Quitar(porUso.First!);
            filas.Add(id, porUso.AddLast(new Fila(new(datos)) { Id = id }));
        }
    }

    public Dictionary<string, string>? Abrir(string id)
    {
        lock (cerrojo)
        {
            if (Buscar(id) is not { } nodo)
                return null;
            nodo.Value.Tocada = Environment.TickCount64;
            porUso.Remove(nodo);
            porUso.AddLast(nodo);
            return new(nodo.Value.Datos);
        }
    }

    public void Cambiar(string id, IReadOnlyDictionary<string, string?> cambios)
    {
        lock (cerrojo)
        {
            if (Buscar(id) is not { } nodo)
                return;
            foreach (var (clave, valor) in cambios)
                if (valor is null)
                    nodo.Value.Datos.Remove(clave);
                else
                    nodo.Value.Datos[clave] = valor;
        }
    }

    public bool Renombrar(string viejo, string nuevo)
    {
        lock (cerrojo)
        {
            if (Buscar(viejo) is not { } nodo)
                return false;
            filas.Remove(viejo);
            filas.Add(nuevo, nodo);
            nodo.Value.Id = nuevo;
            return true;
        }
    }

    public void Borrar(string id)
    {
        lock (cerrojo)
            if (Buscar(id) is { } nodo)
                Quitar(nodo);
    }

    LinkedListNode<Fila>? Buscar(string id)
    {
        while (porUso.First is { } vieja && Environment.TickCount64 - vieja.Value.Tocada > plazo)
            Quitar(vieja);
        return filas.GetValueOrDefault(id);
    }

    void Quitar(LinkedListNode<Fila> nodo)
    {
        filas.Remove(nodo.Value.Id);
        porUso.Remove(nodo);
    }
}
