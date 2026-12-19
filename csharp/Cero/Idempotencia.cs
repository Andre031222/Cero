using System.Security.Cryptography;
using System.Text;

namespace Cero;

public sealed record Guardada(string Huella, int Estado, IReadOnlyList<(string Nombre, string Valor)> Cabeceras, byte[] Cuerpo, bool EnCurso, bool Usada);

public interface IAlmacenIdempotente
{
    bool Reservar(string clave, string huella, DateTimeOffset vence, out Guardada? previa);
    void Guardar(string clave, Guardada guardada, DateTimeOffset vence);
    void Liberar(string clave);
}

public sealed class AlmacenIdempotenteEnMemoria(int maximoEntradas = 10_000, long maximoOctetos = 256L << 20) : IAlmacenIdempotente
{
    readonly Dictionary<string, (Guardada Guardada, DateTimeOffset Vence)> entradas = [];
    readonly object cerrojo = new();
    long octetos;
    DateTimeOffset proximaPurga;

    public bool Reservar(string clave, string huella, DateTimeOffset vence, out Guardada? previa)
    {
        lock (cerrojo)
        {
            var ahora = DateTimeOffset.UtcNow;
            Purgar(ahora);
            if (entradas.TryGetValue(clave, out var entrada) && entrada.Vence > ahora)
            {
                previa = entrada.Guardada;
                return false;
            }
            Quitar(clave);
            previa = null;
            if (entradas.Count >= maximoEntradas || octetos + Idempotencia.TopeGuardado > maximoOctetos)
                return false;
            Poner(clave, new Guardada(huella, 0, [], [], true, false), vence);
            return true;
        }
    }

    public void Guardar(string clave, Guardada guardada, DateTimeOffset vence)
    {
        lock (cerrojo)
        {
            Quitar(clave);
            Poner(clave, guardada, vence);
        }
    }

    public void Liberar(string clave)
    {
        lock (cerrojo)
            Quitar(clave);
    }

    void Poner(string clave, Guardada guardada, DateTimeOffset vence)
    {
        entradas[clave] = (guardada, vence);
        octetos += Peso(guardada);
    }

    void Quitar(string clave)
    {
        if (entradas.Remove(clave, out var vieja))
            octetos -= Peso(vieja.Guardada);
    }

    static long Peso(Guardada guardada) => guardada.EnCurso ? Idempotencia.TopeGuardado : guardada.Cuerpo.Length + 512;

    void Purgar(DateTimeOffset ahora)
    {
        if (ahora < proximaPurga)
            return;
        proximaPurga = ahora.AddSeconds(5);
        foreach (var clave in entradas.Where(e => e.Value.Vence <= ahora).Select(e => e.Key).ToList())
            Quitar(clave);
    }
}

sealed class Idempotencia(IAlmacenIdempotente almacen, TimeSpan enCurso)
{
    public const long TopeGuardado = 1 << 20;
    static readonly TimeSpan Retencion = TimeSpan.FromHours(24);

    public static bool Aplica(Peticion peticion) =>
        peticion.Verbo is "POST" or "PATCH" && peticion.Todas("idempotency-key").Any();

    public async Task<Respuesta> Atender(Peticion peticion, Func<Task<(Respuesta Respuesta, bool DeLaAccion)>> ejecutar)
    {
        var valores = peticion.Todas("idempotency-key").ToList();
        var clave = valores.Count == 1 ? valores[0].Trim(' ', '\t') : "";
        if (clave.Length >= 2 && clave[0] == '"' && clave[^1] == '"')
            clave = clave[1..^1];
        if (clave.Length is 0 or > 255 || !clave.All(c => char.IsAsciiLetterOrDigit(c) || c is '-' or '_' or '.' or ':'))
            return Respuesta.Texto("Idempotency-Key inválida", 400);
        var cookies = string.Join("; ", peticion.Todas("cookie"));
        var identidad = Resumen(peticion.Cabecera("authorization") ?? "", cookies);
        var huella = Resumen(peticion.Verbo, peticion.Camino, peticion.Consulta, Convert.ToHexString(SHA256.HashData(peticion.Cuerpo)));
        var llave = identidad + ":" + clave;
        if (!almacen.Reservar(llave, huella, DateTimeOffset.UtcNow + enCurso, out var previa))
        {
            if (previa is null)
                return Respuesta.Texto("el almacén de claves está lleno", 503).Con("Retry-After", "60");
            if (previa.Huella != huella)
                return Respuesta.Texto("la Idempotency-Key ya se usó con otra petición", 422);
            if (previa.EnCurso)
                return Respuesta.Texto("la petición con esta Idempotency-Key sigue en curso", 409);
            if (previa.Usada)
                return Respuesta.Texto("la primera respuesta con esta Idempotency-Key no se pudo guardar", 409);
            return new Respuesta(previa.Estado, previa.Cabeceras, previa.Cuerpo).Con("Idempotent-Replayed", "true");
        }
        var (respuesta, deLaAccion) = (Respuesta.Texto("error interno", 500), false);
        try
        {
            (respuesta, deLaAccion) = await ejecutar();
        }
        finally
        {
            var vence = DateTimeOffset.UtcNow + Retencion;
            if (deLaAccion && respuesta.Estado >= 500)
                almacen.Liberar(llave);
            else if (!deLaAccion || respuesta.Cuerpo.Length > TopeGuardado)
            {
                if (deLaAccion)
                    Console.Error.WriteLine($"cero: {peticion.Verbo} {peticion.Ruta}: respuesta de más de 1 MiB, no se guarda bajo su Idempotency-Key");
                almacen.Guardar(llave, new Guardada(huella, 0, [], [], false, true), vence);
            }
            else
                almacen.Guardar(llave, new Guardada(huella, respuesta.Estado,
                    [.. respuesta.Cabeceras.Where(c => !c.Nombre.Equals("Set-Cookie", StringComparison.OrdinalIgnoreCase))],
                    respuesta.Cuerpo, false, false), vence);
        }
        return respuesta;
    }

    static string Resumen(params string[] partes) =>
        Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(string.Join("\n", partes.Select(p => Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(p))))))));
}
