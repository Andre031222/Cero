using System.Globalization;

namespace Cero.Http;

static class Http1
{
    public const int LimiteLinea = 8192;
    public const int LimiteCabeceras = 100;
    public const long Trozos = -1;

    public static readonly string[] Metodos = ["DELETE", "GET", "HEAD", "OPTIONS", "PATCH", "POST", "PUT", "TRACE"];

    static bool EsToken(string texto) =>
        texto.Length > 0 && texto.All(c => char.IsAsciiLetterOrDigit(c) || "!#$%&'*+-.^_`|~".Contains(c));

    static bool EsControl(char c) => c is < ' ' and not '\t' or '\x7f';

    static bool EsVersion(string texto) =>
        texto.Length == 8 && texto.StartsWith("HTTP/") && char.IsAsciiDigit(texto[5]) && texto[6] == '.' && char.IsAsciiDigit(texto[7]);

    static string Destino(string verbo, string destino)
    {
        if (destino == "*")
            return verbo == "OPTIONS" ? destino : throw new Rechazo(400, "el destino * solo vale para OPTIONS");
        if (destino.Any(c => c is < '!' or > '~'))
            throw new Rechazo(400, "destino con caracteres no admitidos");
        if (destino.StartsWith("http://", StringComparison.OrdinalIgnoreCase) ||
            destino.StartsWith("https://", StringComparison.OrdinalIgnoreCase))
        {
            var resto = destino[(destino.IndexOf("://", StringComparison.Ordinal) + 3)..];
            var barra = resto.IndexOf('/');
            destino = barra < 0 ? "/" : resto[barra..];
        }
        return destino.StartsWith('/') ? destino : throw new Rechazo(400, "destino mal formado");
    }

    public static async ValueTask<Peticion?> Cabecera(Conexion conexion)
    {
        var linea = await conexion.Linea(LimiteLinea, 431);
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
        destino = Destino(verbo, destino);

        var cabeceras = new List<(string, string)>();
        while ((linea = await conexion.Linea(LimiteLinea, 431)) != "")
        {
            if (linea is null)
                throw new Rechazo(400, "la conexión se cerró en las cabeceras");
            if (cabeceras.Count == LimiteCabeceras)
                throw new Rechazo(431, "demasiadas cabeceras");
            if (linea[0] is ' ' or '\t')
                throw new Rechazo(400, "cabecera plegada");
            var dosPuntos = linea.IndexOf(':');
            if (dosPuntos < 0 || !EsToken(linea[..dosPuntos]))
                throw new Rechazo(400, "nombre de cabecera mal formado");
            var valor = linea[(dosPuntos + 1)..].Trim(' ', '\t');
            if (valor.Any(EsControl))
                throw new Rechazo(400, "valor de cabecera con caracteres de control");
            cabeceras.Add((linea[..dosPuntos].ToLowerInvariant(), valor));
        }

        var peticion = new Peticion(verbo, destino, cabeceras, null, version);
        var hosts = peticion.Todas("host").Count();
        if (hosts > 1 || (version == "HTTP/1.1" && hosts == 0))
            throw new Rechazo(400, "Host ausente o duplicado");
        return peticion;
    }

    public static long Encuadre(Peticion peticion, long limite)
    {
        var codificacion = peticion.Cabecera("transfer-encoding");
        if (codificacion is null)
            return Longitud(peticion, limite);
        if (peticion.Cabecera("content-length") is not null)
            throw new Rechazo(400, "Content-Length y Transfer-Encoding juntos");
        var lista = codificacion.Split(',').Select(c => c.Trim(' ', '\t').ToLowerInvariant()).ToList();
        if (lista[^1] != "chunked" || lista.Count(c => c == "chunked") != 1)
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
            await Copiar(conexion, acumulado, forma);
            return acumulado.ToArray();
        }
        while (true)
        {
            var linea = await conexion.Linea(LimiteLinea, 400) ?? throw new Rechazo(400, "la conexión se cerró en un trozo");
            var puntoYComa = linea.IndexOf(';');
            var cifra = (puntoYComa < 0 ? linea : linea[..puntoYComa]).TrimEnd(' ', '\t');
            if (cifra.Length is 0 or > 8 || !cifra.All(char.IsAsciiHexDigit) || linea.Any(EsControl))
                throw new Rechazo(400, "línea de trozo mal formada");
            var tamano = long.Parse(cifra, NumberStyles.AllowHexSpecifier, CultureInfo.InvariantCulture);
            if (acumulado.Length + tamano > limite)
                throw new Rechazo(413, "cuerpo demasiado grande");
            if (tamano == 0)
                break;
            await Copiar(conexion, acumulado, tamano);
            var cierre = new byte[2];
            await conexion.Leer(cierre);
            if (cierre is not [(byte)'\r', (byte)'\n'])
                throw new Rechazo(400, "trozo sin CRLF al final");
        }
        for (var i = 0; i <= LimiteCabeceras; i++)
        {
            var linea = await conexion.Linea(LimiteLinea, 400) ?? throw new Rechazo(400, "la conexión se cerró en los trailers");
            if (linea == "")
                return acumulado.ToArray();
        }
        throw new Rechazo(431, "demasiados trailers");
    }

    static async ValueTask Copiar(Conexion conexion, MemoryStream destino, long octetos)
    {
        var porcion = new byte[Math.Min(octetos, 64 * 1024)];
        while (octetos > 0)
        {
            var parte = (int)Math.Min(octetos, porcion.Length);
            await conexion.Leer(porcion.AsMemory(0, parte));
            destino.Write(porcion, 0, parte);
            octetos -= parte;
        }
    }
}
