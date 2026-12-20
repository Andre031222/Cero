using System.Diagnostics;
using System.Globalization;
using System.Text;

namespace Cero;

public enum Nivel
{
    Traza,
    Depura,
    Info,
    Aviso,
    Error,
    Nada,
}

public sealed class Registrador(Nivel minimo = Nivel.Info, Action<string>? salida = null)
{
    readonly Lock cerrojo = new();

    public static string Interpolar(string plantilla, params object?[] valores)
    {
        var partes = plantilla.Split("{}");
        var texto = new StringBuilder(partes[0]);
        for (var i = 1; i < partes.Length; i++)
        {
            texto.Append(i - 1 < valores.Length ? valores[i - 1]?.ToString() ?? "null" : "{}");
            texto.Append(partes[i]);
        }
        return texto.ToString();
    }

    internal static string EscaparControl(string s)
    {
        var b = new StringBuilder(s.Length);
        foreach (var c in s)
        {
            if (c is < ' ' or '\x7f')
                b.Append($"\\x{(int)c:x2}");
            else
                b.Append(c);
        }
        return b.ToString();
    }

    public void Escribir(Nivel nivel, string origen, string plantilla, Exception? fallo = null, params object?[] valores)
    {
        if (nivel < minimo || nivel >= Nivel.Nada)
            return;
        var linea = $"{DateTime.UtcNow:O} {nivel.ToString().ToUpperInvariant()} {origen} {Interpolar(plantilla, valores)}";
        if (fallo is not null)
            linea += $" | {fallo.GetType().Name}: {fallo.Message}";
        var limpia = EscaparControl(linea);
        lock (cerrojo)
            salida?.Invoke(limpia);
    }
}

public sealed class Salud(bool publico = false)
{
    readonly List<(string Nombre, Func<bool> Comprobar)> comprobaciones = [];
    readonly long arranque = Stopwatch.GetTimestamp();

    public Salud Comprobacion(string nombre, Func<bool> comprobar)
    {
        comprobaciones.Add((nombre, comprobar));
        return this;
    }

    public Respuesta Vivo(Peticion _) =>
        Respuesta.Json(new { estado = "vivo", activo_ms = (long)Stopwatch.GetElapsedTime(arranque).TotalMilliseconds });

    public Respuesta Listo(Peticion _)
    {
        var detalle = new Dictionary<string, string>();
        var listo = true;
        foreach (var (nombre, comprobar) in comprobaciones)
        {
            string estado;
            try
            {
                estado = comprobar() ? "bien" : "mal";
            }
            catch (Exception fallo)
            {
                estado = $"mal: {fallo.GetType().Name}: {fallo.Message}";
            }
            detalle[nombre] = estado;
            if (estado != "bien")
                listo = false;
        }
        object cuerpo = publico
            ? new { estado = listo ? "listo" : "no listo" }
            : new { estado = listo ? "listo" : "no listo", comprobaciones = detalle };
        return Respuesta.Json(cuerpo, listo ? 200 : 503);
    }
}

internal static class Ignoradas
{
    public static string[][] Prefijos(IEnumerable<string> caminos)
    {
        var lista = caminos.Select(c => c.Split('/', StringSplitOptions.RemoveEmptyEntries)).ToArray();
        if (lista.Any(p => p.Length == 0))
            throw new ArgumentException("ignorar la raíz ignoraría todas las rutas");
        return lista;
    }

    public static bool Coincide(string[][] prefijos, string camino)
    {
        var partes = camino.Split('/', StringSplitOptions.RemoveEmptyEntries);
        return prefijos.Any(p => partes.AsSpan().StartsWith(p));
    }
}

public sealed class Metricas(params string[] ignoradas)
{
    const string SinRuta = "(sin ruta)";
    const int Muestras = 1024;

    sealed class Serie
    {
        public long Peticiones;
        public long Errores;
        public double SumaMs;
        public readonly Queue<double> Recientes = new();
    }

    readonly Lock cerrojo = new();
    readonly string[][] prefijos = Ignoradas.Prefijos(ignoradas);
    readonly Dictionary<string, Serie> series = [];
    readonly long arranque = Stopwatch.GetTimestamp();

    public void Anotar(string patron, string camino, int estado, double ms)
    {
        if (Ignoradas.Coincide(prefijos, camino))
            return;
        var clave = string.IsNullOrEmpty(patron) ? SinRuta : patron;
        lock (cerrojo)
        {
            if (!series.TryGetValue(clave, out var serie))
                series[clave] = serie = new Serie();
            serie.Peticiones++;
            if (estado >= 400)
                serie.Errores++;
            serie.SumaMs += ms;
            if (serie.Recientes.Count >= Muestras)
                serie.Recientes.Dequeue();
            serie.Recientes.Enqueue(ms);
        }
    }

    static double Cuantil(double[] ordenadas, double p)
    {
        if (ordenadas.Length == 0)
            return 0;
        var idx = (int)Math.Ceiling(p * ordenadas.Length) - 1;
        return ordenadas[Math.Max(idx, 0)];
    }

    static string Etiqueta(string s) => s.Replace("\\", "\\\\").Replace("\"", "\\\"").Replace("\n", "\\n");

    public Respuesta Exponer(Peticion _)
    {
        List<(string Ruta, long Peticiones, long Errores, double SumaMs, double[] Ordenadas)> copias;
        lock (cerrojo)
        {
            copias = [.. series.OrderBy(kv => kv.Key, StringComparer.Ordinal).Select(kv =>
                (kv.Key, kv.Value.Peticiones, kv.Value.Errores, kv.Value.SumaMs, kv.Value.Recientes.Order().ToArray()))];
        }
        var b = new StringBuilder();
        b.Append("# HELP cero_requests_total Peticiones atendidas, por patrón de ruta\n# TYPE cero_requests_total counter\n");
        foreach (var c in copias)
            b.Append($"cero_requests_total{{ruta=\"{Etiqueta(c.Ruta)}\"}} {c.Peticiones}\n");
        b.Append("# HELP cero_request_errors_total Respuestas 4xx o 5xx, por patrón de ruta\n# TYPE cero_request_errors_total counter\n");
        foreach (var c in copias)
            b.Append($"cero_request_errors_total{{ruta=\"{Etiqueta(c.Ruta)}\"}} {c.Errores}\n");
        b.Append($"# HELP cero_all_requests_total Peticiones atendidas en total\n# TYPE cero_all_requests_total counter\ncero_all_requests_total {copias.Sum(c => c.Peticiones)}\n");
        b.Append($"# HELP cero_all_request_errors_total Respuestas 4xx o 5xx en total\n# TYPE cero_all_request_errors_total counter\ncero_all_request_errors_total {copias.Sum(c => c.Errores)}\n");
        b.Append("# HELP cero_request_duration_ms Latencia en milisegundos\n# TYPE cero_request_duration_ms summary\n");
        foreach (var c in copias)
        {
            var et = Etiqueta(c.Ruta);
            foreach (var (nombre, p) in new[] { ("0.5", 0.5), ("0.95", 0.95), ("0.99", 0.99) })
                b.Append($"cero_request_duration_ms{{ruta=\"{et}\",quantile=\"{nombre}\"}} {Cuantil(c.Ordenadas, p).ToString("0.000", CultureInfo.InvariantCulture)}\n");
            b.Append($"cero_request_duration_ms_sum{{ruta=\"{et}\"}} {c.SumaMs.ToString("0.000", CultureInfo.InvariantCulture)}\n");
            b.Append($"cero_request_duration_ms_count{{ruta=\"{et}\"}} {c.Peticiones}\n");
        }
        b.Append($"# HELP cero_uptime_ms Milisegundos desde el arranque\n# TYPE cero_uptime_ms gauge\ncero_uptime_ms {(long)Stopwatch.GetElapsedTime(arranque).TotalMilliseconds}\n");
        return Respuesta.Texto(b.ToString()).Con("Content-Type", "text/plain; version=0.0.4; charset=utf-8");
    }
}

public sealed class Acceso(Action<string>? salida = null, params string[] ignoradas)
{
    readonly Lock cerrojo = new();
    readonly string[][] prefijos = Ignoradas.Prefijos(ignoradas);

    public void Anotar(Peticion peticion, int estado, int enviados)
    {
        if (Ignoradas.Coincide(prefijos, peticion.Camino))
            return;
        var cliente = string.IsNullOrEmpty(peticion.Cliente) ? "-" : peticion.Cliente;
        var usuario = string.IsNullOrEmpty(peticion.Usuario) ? "-" : peticion.Usuario;
        var tam = enviados > 0 ? enviados.ToString(CultureInfo.InvariantCulture) : "-";
        var fecha = DateTime.UtcNow.ToString("dd/MMM/yyyy:HH:mm:ss +0000", CultureInfo.InvariantCulture);
        var linea = Registrador.EscaparControl($"{cliente} - {usuario} [{fecha}] \"{peticion.Verbo} {peticion.Destino} {peticion.Version}\" {estado} {tam}");
        lock (cerrojo)
            salida?.Invoke(linea);
    }
}
