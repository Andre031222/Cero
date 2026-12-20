using System.Buffers;
using System.Globalization;

namespace Cero;

static class Http1
{
    public const int LimiteLinea = 8192;
    public const int LimiteCabeceras = 100;
    public const int PresupuestoCabeceras = 32 * 1024;
    public const long Trozos = -1;
    const int Porcion = 64 * 1024;
    static readonly SearchValues<byte> Hexadecimales = SearchValues.Create("0123456789abcdefABCDEF"u8);

    public static readonly string[] Metodos = ["DELETE", "GET", "HEAD", "OPTIONS", "PATCH", "POST", "PUT", "TRACE"];

    public static bool EsToken(string texto) =>
        texto.Length > 0 && texto.All(c => char.IsAsciiLetterOrDigit(c) || "!#$%&'*+-.^_`|~".Contains(c));

    static bool EsControl(char c) => c is < ' ' and not '\t' or '\x7f';

    static bool EsVersion(string texto) =>
        texto.Length == 8 && texto.StartsWith("HTTP/") && char.IsAsciiDigit(texto[5]) && texto[6] == '.' && char.IsAsciiDigit(texto[7]);

    internal static (string Destino, string? Autoridad) Destino(string verbo, string destino)
    {
        if (destino == "*")
            return verbo == "OPTIONS" ? (destino, null) : throw new Rechazo(400, "el destino * solo vale para OPTIONS");
        if (destino.Any(c => c is < '!' or > '~' or '#'))
            throw new Rechazo(400, "destino con caracteres no admitidos");
        string? autoridad = null;
        if (destino.StartsWith("http://", StringComparison.OrdinalIgnoreCase) ||
            destino.StartsWith("https://", StringComparison.OrdinalIgnoreCase))
        {
            var resto = destino[(destino.IndexOf("://", StringComparison.Ordinal) + 3)..];
            var barra = resto.IndexOfAny(['/', '?']);
            autoridad = barra < 0 ? resto : resto[..barra];
            if (autoridad.Length == 0 || !EsAutoridad(autoridad))
                throw new Rechazo(400, "absolute-form con una autoridad mal formada");
            destino = barra < 0 ? "/" : resto[barra] == '?' ? "/" + resto[barra..] : resto[barra..];
        }
        return destino.StartsWith('/') ? (destino, autoridad) : throw new Rechazo(400, "destino mal formado");
    }

    static bool EsAutoridad(string texto)
    {
        var host = texto;
        var dosPuntos = texto.LastIndexOf(':');
        if (dosPuntos >= 0 && dosPuntos > texto.LastIndexOf(']'))
        {
            if (!texto[(dosPuntos + 1)..].All(char.IsAsciiDigit))
                return false;
            host = texto[..dosPuntos];
        }
        if (host.StartsWith('['))
            return host.Length > 2 && host.EndsWith(']') && host[1..^1].All(c => char.IsAsciiHexDigit(c) || c is ':' or '.');
        return host.All(c => char.IsAsciiLetterOrDigit(c) || "-._~!$&'()*+,;=%".Contains(c));
    }

    static async ValueTask<List<(string, string)>> Campos(Conexion conexion)
    {
        var campos = new List<(string, string)>();
        var presupuesto = PresupuestoCabeceras;
        string? linea;
        while ((linea = await conexion.Linea(LimiteLinea, 431)) != "")
        {
            if (linea is null)
                throw new Rechazo(400, "la conexión se cerró en las cabeceras");
            presupuesto -= linea.Length + 2;
            if (presupuesto <= 0)
                throw new Rechazo(431, "cabeceras demasiado grandes");
            if (campos.Count == LimiteCabeceras)
                throw new Rechazo(431, "demasiadas cabeceras");
            if (linea[0] is ' ' or '\t')
                throw new Rechazo(400, "cabecera plegada");
            var dosPuntos = linea.IndexOf(':');
            if (dosPuntos < 0 || !EsToken(linea[..dosPuntos]))
                throw new Rechazo(400, "nombre de cabecera mal formado");
            var valor = linea[(dosPuntos + 1)..].Trim(' ', '\t');
            if (valor.Any(EsControl))
                throw new Rechazo(400, "valor de cabecera con caracteres de control");
            campos.Add((linea[..dosPuntos].ToLowerInvariant(), valor));
        }
        return campos;
    }

    public static async ValueTask<Peticion?> Cabecera(Conexion conexion)
    {
        var linea = await conexion.Linea(LimiteLinea, 431);
        if (linea == "")
            linea = await conexion.Linea(LimiteLinea, 431);
        if (linea is null)
            return null;
        var partes = linea.Split(' ');
        if (partes.Length != 3 || partes.Any(p => p.Length == 0))
            throw new Rechazo(400, "línea de petición mal formada");
        var (verbo, destino, version) = (partes[0], partes[1], partes[2]);
        if (!EsToken(verbo))
            throw new Rechazo(400, "método mal formado");
        if (!EsVersion(version))
            throw new Rechazo(400, "versión mal formada");
        if (version is not ("HTTP/1.1" or "HTTP/1.0"))
            throw new Rechazo(505, "versión no admitida");
        if (!Metodos.Contains(verbo))
            throw new Rechazo(501, "método no implementado");
        var (origen, autoridad) = Destino(verbo, destino);
        var cabeceras = await Campos(conexion);
        var hosts = cabeceras.Where(c => c.Item1 == "host").Select(c => c.Item2).ToList();
        if (hosts.Count > 1 || (version == "HTTP/1.1" && hosts.Count == 0))
            throw new Rechazo(400, "Host ausente o duplicado");
        if (hosts.Count == 1 && !EsAutoridad(hosts[0]))
            throw new Rechazo(400, "Host mal formado");
        if (autoridad is not null)
        {
            cabeceras.RemoveAll(c => c.Item1 == "host");
            cabeceras.Add(("host", autoridad));
        }
        return new Peticion(verbo, origen, cabeceras, null, version);
    }

    public static long Encuadre(Peticion peticion, long limite)
    {
        var codificacion = peticion.Cabecera("transfer-encoding");
        if (codificacion is null)
            return Longitud(peticion, limite);
        if (peticion.Cabecera("content-length") is not null)
            throw new Rechazo(400, "Content-Length y Transfer-Encoding juntos");
        var lista = codificacion.Split(',').Select(c => c.Trim(' ', '\t').ToLowerInvariant()).Where(c => c.Length > 0).ToList();
        if (lista.Count == 0 || lista[^1] != "chunked" || lista.Count(c => c == "chunked") != 1)
            throw new Rechazo(400, "chunked debe ser la última codificación");
        if (lista.Count != 1)
            throw new Rechazo(501, "codificación de transferencia no implementada");
        return Trozos;
    }

    static long Longitud(Peticion peticion, long limite)
    {
        var valor = peticion.Cabecera("content-length");
        if (valor is null)
            return 0;
        var elementos = valor.Split(',').Select(v => v.Trim(' ', '\t')).Distinct().ToList();
        if (elementos.Count != 1 || elementos[0].Length is 0 or > 15 || !elementos[0].All(char.IsAsciiDigit))
            throw new Rechazo(400, "Content-Length inválido");
        var longitud = long.Parse(elementos[0], CultureInfo.InvariantCulture);
        return longitud <= limite ? longitud : throw new Rechazo(413, "cuerpo demasiado grande");
    }

    public static async ValueTask<byte[]> Cuerpo(Conexion conexion, long forma, long limite)
    {
        var acumulado = new MemoryStream();
        if (forma != Trozos)
        {
            await Copiar(conexion, acumulado, forma, new byte[Math.Min(forma, Porcion)]);
            return acumulado.ToArray();
        }
        var cierre = new byte[2];
        var porcion = new byte[Porcion];
        while (true)
        {
            var linea = await conexion.Octetos(LimiteLinea, 400) ?? throw new Rechazo(400, "la conexión se cerró en un trozo");
            var tamano = Tamano(linea.Span);
            if (acumulado.Length + tamano > limite)
                throw new Rechazo(413, "cuerpo demasiado grande");
            if (tamano == 0)
                break;
            await Copiar(conexion, acumulado, tamano, porcion);
            await conexion.Leer(cierre);
            if (cierre is not [(byte)'\r', (byte)'\n'])
                throw new Rechazo(400, "trozo sin CRLF al final");
        }
        await Campos(conexion);
        return acumulado.ToArray();
    }

    static long Tamano(ReadOnlySpan<byte> linea)
    {
        var puntoYComa = linea.IndexOf((byte)';');
        var cifra = puntoYComa < 0 ? linea : linea[..puntoYComa].TrimEnd(" \t"u8);
        if (cifra.IsEmpty || cifra.ContainsAnyExcept(Hexadecimales))
            throw new Rechazo(400, "línea de trozo mal formada");
        foreach (var octeto in linea)
            if (EsControl((char)octeto))
                throw new Rechazo(400, "línea de trozo mal formada");
        var significativa = cifra.TrimStart((byte)'0');
        if (significativa.Length > 15)
            throw new Rechazo(413, "cuerpo demasiado grande");
        return significativa.IsEmpty ? 0 : long.Parse(significativa, NumberStyles.AllowHexSpecifier, CultureInfo.InvariantCulture);
    }

    static async ValueTask Copiar(Conexion conexion, MemoryStream destino, long octetos, byte[] porcion)
    {
        while (octetos > 0)
        {
            var parte = (int)Math.Min(octetos, porcion.Length);
            await conexion.Leer(porcion.AsMemory(0, parte));
            destino.Write(porcion, 0, parte);
            octetos -= parte;
        }
    }
}
