using System.Collections.Concurrent;
using System.Globalization;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;

namespace Cero;

sealed class Aviso
{
    public const long Tope = 1 << 20;
    const string Invalida = "firma no válida";

    readonly byte[] secreto;
    readonly Func<Peticion, Task<object?>?> accion;
    readonly string cabecera;
    readonly long tolerancia;
    readonly ConcurrentDictionary<string, long> vistos = new();
    readonly ConcurrentDictionary<string, byte> enCurso = new();
    long proximaPurga;

    public Aviso(string secreto, Func<Peticion, Task<object?>?> accion, string cabecera, TimeSpan tolerancia)
    {
        this.secreto = Encoding.UTF8.GetBytes(secreto ?? "");
        if (this.secreto.Length < 16)
            throw new ArgumentException("el secreto de un aviso debe tener al menos 16 octetos");
        if (!Http1.EsToken(cabecera))
            throw new ArgumentException($"el nombre de cabecera de firma no es un token: {cabecera}");
        ArgumentOutOfRangeException.ThrowIfLessThanOrEqual(tolerancia, TimeSpan.Zero, nameof(tolerancia));
        this.accion = accion;
        this.cabecera = cabecera;
        this.tolerancia = (long)tolerancia.TotalSeconds;
    }

    public async Task<object?> Atender(Peticion peticion)
    {
        var campos = peticion.Todas(cabecera).ToList();
        if (campos.Count != 1)
            return Respuesta.Texto("falta la cabecera de firma o viene repetida", 400);
        string? marca = null;
        var firmas = new List<string>();
        foreach (var parte in campos[0].Split(','))
        {
            var igual = parte.IndexOf('=');
            if (igual < 0)
                continue;
            var (nombre, valor) = (parte[..igual].Trim(), parte[(igual + 1)..].Trim());
            if (nombre == "t")
                marca = marca is null ? valor : "";
            else if (nombre == "v1")
                firmas.Add(valor);
        }
        if (marca is null || marca.Length == 0 || !marca.All(char.IsAsciiDigit) || firmas.Count == 0)
            return Respuesta.Texto("cabecera de firma ilegible", 400);
        var ahora = DateTimeOffset.UtcNow.ToUnixTimeSeconds();
        if (!long.TryParse(marca, NumberStyles.None, CultureInfo.InvariantCulture, out var t) || Math.Abs(ahora - t) > tolerancia)
            return Rechazada();
        var esperada = HMACSHA256.HashData(secreto, (byte[])[.. Encoding.ASCII.GetBytes(marca + "."), .. peticion.Cuerpo]);
        if (!firmas.Any(f => Coincide(f, esperada)))
            return Rechazada();
        try
        {
            using var documento = JsonDocument.Parse(peticion.Cuerpo);
        }
        catch (JsonException)
        {
            return Respuesta.Texto("el cuerpo del aviso no es JSON", 400);
        }
        Purgar(ahora);
        var clave = marca + "." + Convert.ToHexString(SHA256.HashData(peticion.Cuerpo));
        if (vistos.ContainsKey(clave))
            return Respuesta.Vacia(200);
        if (!enCurso.TryAdd(clave, 0))
            return Respuesta.Texto("el mismo aviso sigue en curso", 409);
        try
        {
            var respuesta = await Ejecutar(peticion);
            if (respuesta.Estado is >= 200 and < 300 && !vistos.ContainsKey(clave))
                vistos[clave] = t + tolerancia;
            return respuesta;
        }
        finally
        {
            enCurso.TryRemove(clave, out _);
        }
    }

    async Task<Respuesta> Ejecutar(Peticion peticion)
    {
        try
        {
            var tarea = accion(peticion);
            var valor = tarea is null ? null : await tarea;
            if (valor is Task)
                throw new InvalidOperationException("la acción devolvió una Task sin esperarla: escríbela con async y await");
            var respuesta = Respuesta.De(valor);
            respuesta.Cabeza(null);
            return respuesta;
        }
        catch (Rechazo rechazo)
        {
            return Respuesta.Texto(rechazo.Message, rechazo.Estado);
        }
        catch (Exception fallo)
        {
            Console.Error.WriteLine($"cero: aviso {peticion.Ruta} falló: {fallo}");
            return Respuesta.Texto($"error interno en {peticion.Verbo} {peticion.Camino}", 500);
        }
    }

    static Respuesta Rechazada() => Respuesta.Texto(Invalida, 401).Con("WWW-Authenticate", "Firma");

    static bool Coincide(string hex, byte[] esperada)
    {
        if (hex.Length != 64)
            return false;
        try
        {
            return CryptographicOperations.FixedTimeEquals(Convert.FromHexString(hex), esperada);
        }
        catch (FormatException)
        {
            return false;
        }
    }

    void Purgar(long ahora)
    {
        var turno = Interlocked.Read(ref proximaPurga);
        if (ahora < turno || Interlocked.CompareExchange(ref proximaPurga, ahora + 5, turno) != turno)
            return;
        foreach (var (clave, vence) in vistos)
            if (vence < ahora)
                vistos.TryRemove(clave, out _);
    }
}
