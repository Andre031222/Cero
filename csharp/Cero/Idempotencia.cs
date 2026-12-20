using System.Security.Cryptography;
using System.Text;

namespace Cero;

public enum EstadoClave { EnCurso, Guardada, Usada }

public sealed record Guardada(string Huella, EstadoClave Estado, int Codigo, IReadOnlyList<(string Nombre, string Valor)> Cabeceras, byte[] Cuerpo)
{
    internal long Octetos => Cuerpo.Length + Cabeceras.Sum(c => c.Nombre.Length + c.Valor.Length);
    internal long Peso => Huella.Length + (Estado == EstadoClave.EnCurso ? Idempotencia.TopeGuardado : Octetos);
}

public abstract record Reserva
{
    public sealed record Hecha(string Ficha) : Reserva;
    public sealed record Ocupada(Guardada Guardada) : Reserva;
    public sealed record Llena : Reserva;
}

public interface IAlmacenIdempotente
{
    TimeSpan? Concesion { get; }
    Reserva Reservar(string clave, string huella);
    void Renovar(string clave, string ficha);
    void Guardar(string clave, string ficha, Guardada guardada, TimeSpan retencion);
}

public sealed class AlmacenIdempotenteEnMemoria(int maximoEntradas = 100_000, long maximoOctetos = 256L << 20) : IAlmacenIdempotente
{
    sealed record Entrada(Guardada Guardada, string Ficha, DateTimeOffset Vence);

    readonly Dictionary<string, Entrada> entradas = [];
    readonly Lock cerrojo = new();
    long octetos;
    DateTimeOffset proximaPurga;

    public TimeSpan? Concesion => null;

    public Reserva Reservar(string clave, string huella)
    {
        lock (cerrojo)
        {
            var ahora = DateTimeOffset.UtcNow;
            Purgar(ahora);
            if (entradas.TryGetValue(clave, out var entrada) && entrada.Vence > ahora)
                return new Reserva.Ocupada(entrada.Guardada);
            Quitar(clave);
            var marca = new Guardada(huella, EstadoClave.EnCurso, 0, [], []);
            if (entradas.Count >= maximoEntradas || octetos + clave.Length + marca.Peso > maximoOctetos)
                return new Reserva.Llena();
            var ficha = Guid.NewGuid().ToString("N");
            Poner(clave, new Entrada(marca, ficha, DateTimeOffset.MaxValue));
            return new Reserva.Hecha(ficha);
        }
    }

    public void Renovar(string clave, string ficha)
    {
    }

    public void Guardar(string clave, string ficha, Guardada guardada, TimeSpan retencion)
    {
        lock (cerrojo)
        {
            if (!entradas.TryGetValue(clave, out var entrada) || entrada.Ficha != ficha)
                return;
            Quitar(clave);
            Poner(clave, new Entrada(guardada, ficha, DateTimeOffset.UtcNow + retencion));
        }
    }

    void Poner(string clave, Entrada entrada)
    {
        entradas[clave] = entrada;
        octetos += clave.Length + entrada.Guardada.Peso;
    }

    void Quitar(string clave)
    {
        if (entradas.Remove(clave, out var vieja))
            octetos -= clave.Length + vieja.Guardada.Peso;
    }

    void Purgar(DateTimeOffset ahora)
    {
        if (ahora < proximaPurga)
            return;
        proximaPurga = ahora.AddSeconds(5);
        foreach (var clave in entradas.Where(e => e.Value.Vence <= ahora).Select(e => e.Key).ToList())
            Quitar(clave);
    }
}

sealed class Idempotencia(IAlmacenIdempotente almacen)
{
    public const long TopeGuardado = 64 << 10;
    static readonly TimeSpan Retencion = TimeSpan.FromHours(24);

    public static bool Aplica(Peticion peticion) =>
        peticion.Verbo is "POST" or "PATCH" && peticion.Todas("idempotency-key").Any();

    public async Task<Respuesta> Atender(Peticion peticion, Func<Task<Respuesta>> ejecutar)
    {
        var valores = peticion.Todas("idempotency-key").ToList();
        var clave = valores.Count == 1 ? valores[0].Trim(' ', '\t') : "";
        if (clave.Length >= 2 && clave[0] == '"' && clave[^1] == '"')
            clave = clave[1..^1];
        if (clave.Length is 0 or > 255 || !clave.All(c => char.IsAsciiLetterOrDigit(c) || c is '-' or '_' or '.' or ':'))
            return Respuesta.Texto("Idempotency-Key inválida", 400);
        var llave = Resumen(peticion.Cabecera("authorization") ?? "", Sesion.IdDe(peticion.Todas("cookie")) ?? "") + ":" + clave;
        var huella = Resumen(peticion.Verbo, peticion.Camino, peticion.Consulta, Convert.ToHexString(SHA256.HashData(peticion.Cuerpo)));
        Reserva reserva;
        try
        {
            reserva = almacen.Reservar(llave, huella);
        }
        catch (Exception fallo)
        {
            Console.Error.WriteLine($"cero: {peticion.Verbo} {peticion.Ruta}: el almacén de claves falló al reservar: {fallo.Message}");
            reserva = new Reserva.Llena();
        }
        switch (reserva)
        {
            case Reserva.Llena:
                return Respuesta.Texto("el almacén de claves no admite más ahora", 503).Con("Retry-After", "60");
            case Reserva.Ocupada { Guardada: var previa }:
                return previa.Huella != huella ? Respuesta.Texto("la Idempotency-Key ya se usó con otra petición", 422)
                    : previa.Estado == EstadoClave.EnCurso ? Respuesta.Texto("la petición con esta Idempotency-Key sigue en curso", 409)
                    : previa.Estado == EstadoClave.Usada ? Respuesta.Texto("la primera respuesta con esta Idempotency-Key no se pudo guardar", 409)
                    : new Respuesta(previa.Codigo, previa.Cabeceras, previa.Cuerpo).Con("Idempotent-Replayed", "true");
        }
        var ficha = ((Reserva.Hecha)reserva).Ficha;
        using var latido = Latir(llave, ficha);
        var respuesta = await ejecutar();
        var guardada = new Guardada(huella, EstadoClave.Guardada, respuesta.Estado,
            [.. respuesta.Cabeceras.Where(c => !c.Nombre.Equals("Set-Cookie", StringComparison.OrdinalIgnoreCase))], respuesta.Cuerpo);
        if (guardada.Octetos > TopeGuardado)
        {
            Console.Error.WriteLine($"cero: {peticion.Verbo} {peticion.Ruta}: respuesta de más de 64 KiB, no se guarda bajo su Idempotency-Key");
            guardada = new Guardada(huella, EstadoClave.Usada, 0, [], []);
        }
        else guardada = guardada with { Cuerpo = [.. respuesta.Cuerpo] };
        try
        {
            almacen.Guardar(llave, ficha, guardada, Retencion);
        }
        catch (Exception fallo)
        {
            Console.Error.WriteLine($"cero: {peticion.Verbo} {peticion.Ruta}: el almacén de claves falló al guardar: {fallo.Message}");
        }
        return respuesta;
    }

    Timer? Latir(string llave, string ficha)
    {
        if (almacen.Concesion is not { } concesion)
            return null;
        var mitad = concesion / 2;
        return new Timer(_ =>
        {
            try
            {
                almacen.Renovar(llave, ficha);
            }
            catch (Exception fallo)
            {
                Console.Error.WriteLine($"cero: el almacén de claves falló al renovar una reserva: {fallo.Message}");
            }
        }, null, mitad, mitad);
    }

    static string Resumen(params string[] partes) =>
        Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(string.Join("\n", partes.Select(p => Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(p))))))));
}
