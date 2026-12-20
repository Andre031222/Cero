using System.Security.Cryptography;
using System.Text;

namespace Cero;

sealed class Csrf
{
    const string Campo = "_csrf=";

    readonly string[][] exentas;

    public Csrf(string[] exentas)
    {
        this.exentas = [.. exentas.Select(Trozos)];
        if (this.exentas.Any(e => e.Length == 0))
            throw new ArgumentException("eximir la raíz del CSRF eximiría todos los caminos");
    }

    public bool Admite(Peticion peticion)
    {
        if (peticion.Verbo is "GET" or "HEAD" or "OPTIONS" or "TRACE")
            return true;
        var trozos = Trozos(peticion.Camino);
        if (exentas.Any(e => trozos.AsSpan().StartsWith(e)))
            return true;
        var esperado = peticion.SesionAbierta()?.Leer(Sesion.Csrf);
        var dado = peticion.Cabecera("x-csrf-token") ?? DelFormulario(peticion);
        return esperado is not null && dado is not null
            && CryptographicOperations.FixedTimeEquals(Encoding.UTF8.GetBytes(esperado), Encoding.UTF8.GetBytes(dado));
    }

    static string? DelFormulario(Peticion peticion)
    {
        var tipo = peticion.Cabecera("content-type")?.Split(';')[0].Trim();
        if (!"application/x-www-form-urlencoded".Equals(tipo, StringComparison.OrdinalIgnoreCase))
            return null;
        var campos = peticion.Texto().Split('&').Where(c => c.StartsWith(Campo, StringComparison.Ordinal)).Take(2).ToList();
        return campos.Count == 1 ? Uri.UnescapeDataString(campos[0][Campo.Length..]) : null;
    }

    static string[] Trozos(string camino) => camino.Split('/', StringSplitOptions.RemoveEmptyEntries);
}
