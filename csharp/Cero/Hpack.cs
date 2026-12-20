using System.Text;

namespace Cero;

sealed class FalloH2(uint codigo, string motivo) : Exception(motivo)
{
    public uint Codigo { get; } = codigo;
}

static class Hpack
{
    public const uint Ninguno = 0x0;
    public const uint Protocolo = 0x1;
    public const uint Interno = 0x2;
    public const uint ControlDeFlujo = 0x3;
    public const uint FlujoCerrado = 0x5;
    public const uint Tamano = 0x6;
    public const uint Rechazado = 0x7;
    public const uint Cancelado = 0x8;
    public const uint Compresion = 0x9;
    public const uint Calma = 0xB;
    public const int MaxCampos = 256;
    const int Eos = 256;

    static readonly (string Nombre, string Valor)[] Estatica =
    [
        (":authority", ""), (":method", "GET"), (":method", "POST"), (":path", "/"),
        (":path", "/index.html"), (":scheme", "http"), (":scheme", "https"), (":status", "200"),
        (":status", "204"), (":status", "206"), (":status", "304"), (":status", "400"),
        (":status", "404"), (":status", "500"), ("accept-charset", ""),
        ("accept-encoding", "gzip, deflate"), ("accept-language", ""), ("accept-ranges", ""),
        ("accept", ""), ("access-control-allow-origin", ""), ("age", ""), ("allow", ""),
        ("authorization", ""), ("cache-control", ""), ("content-disposition", ""),
        ("content-encoding", ""), ("content-language", ""), ("content-length", ""),
        ("content-location", ""), ("content-range", ""), ("content-type", ""), ("cookie", ""),
        ("date", ""), ("etag", ""), ("expect", ""), ("expires", ""), ("from", ""), ("host", ""),
        ("if-match", ""), ("if-modified-since", ""), ("if-none-match", ""), ("if-range", ""),
        ("if-unmodified-since", ""), ("last-modified", ""), ("link", ""), ("location", ""),
        ("max-forwards", ""), ("proxy-authenticate", ""), ("proxy-authorization", ""), ("range", ""),
        ("referer", ""), ("refresh", ""), ("retry-after", ""), ("server", ""), ("set-cookie", ""),
        ("strict-transport-security", ""), ("transfer-encoding", ""), ("user-agent", ""),
        ("vary", ""), ("via", ""), ("www-authenticate", ""),
    ];

    static readonly int[] Largos =
    [
        13, 23, 28, 28, 28, 28, 28, 28, 28, 24, 30, 28, 28, 30, 28, 28, 28, 28, 28, 28, 28, 28, 30, 28,
        28, 28, 28, 28, 28, 28, 28, 28, 6, 10, 10, 12, 13, 6, 8, 11, 10, 10, 8, 11, 8, 6, 6, 6, 5, 5, 5,
        6, 6, 6, 6, 6, 6, 6, 7, 8, 15, 6, 12, 10, 13, 6, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7, 7,
        7, 7, 7, 7, 7, 7, 8, 7, 8, 13, 19, 13, 14, 6, 15, 5, 6, 5, 6, 5, 6, 6, 6, 5, 7, 7, 6, 6, 6, 5,
        6, 7, 6, 5, 5, 6, 7, 7, 7, 7, 7, 15, 11, 14, 13, 28, 20, 22, 20, 20, 22, 22, 22, 23, 22, 23, 23,
        23, 23, 23, 24, 23, 24, 24, 22, 23, 24, 23, 23, 23, 23, 21, 22, 23, 22, 23, 23, 24, 22, 21, 20,
        22, 22, 23, 23, 21, 23, 22, 22, 24, 21, 22, 23, 23, 21, 21, 22, 21, 23, 22, 23, 23, 20, 22, 22,
        22, 23, 22, 22, 23, 26, 26, 20, 19, 22, 23, 22, 25, 26, 26, 26, 27, 27, 26, 24, 25, 19, 21, 26,
        27, 27, 26, 27, 24, 21, 21, 26, 26, 28, 27, 27, 27, 20, 24, 20, 21, 22, 21, 21, 23, 22, 22, 25,
        25, 24, 24, 26, 23, 26, 27, 26, 26, 27, 27, 27, 27, 27, 28, 27, 27, 27, 27, 27, 26, 30,
    ];

    static readonly uint[] Codigos;
    static readonly int[] Destinos;
    static readonly byte[][] Salidas;
    static readonly HashSet<int> Finales;
    static readonly Dictionary<(string, string), int> Exactos;
    static readonly Dictionary<string, int> Nombres;

    static Hpack()
    {
        Codigos = new uint[Largos.Length];
        var orden = Enumerable.Range(0, Largos.Length).OrderBy(s => Largos[s]).ThenBy(s => s).ToArray();
        uint codigo = 0;
        var anterior = Largos[orden[0]];
        var primero = true;
        foreach (var s in orden)
        {
            if (primero)
            {
                codigo = 0;
                primero = false;
            }
            else
                codigo = (codigo + 1) << (Largos[s] - anterior);
            anterior = Largos[s];
            Codigos[s] = codigo;
        }

        List<int[]> arbol = [[0, 0]];
        for (var s = 0; s < 257; s++)
        {
            var c = Codigos[s];
            var l = Largos[s];
            var nodo = 0;
            for (var b = l - 1; b > 0; b--)
            {
                var bit = (int)((c >> b) & 1);
                if (arbol[nodo][bit] == 0)
                {
                    arbol[nodo][bit] = arbol.Count;
                    arbol.Add([0, 0]);
                }
                nodo = arbol[nodo][bit];
            }
            arbol[nodo][(int)(c & 1)] = -s - 1;
        }

        Finales = [0];
        var fin = 0;
        for (var k = 0; k < 7; k++)
        {
            fin = arbol[fin][1];
            Finales.Add(fin);
        }

        Destinos = new int[arbol.Count * 16];
        Salidas = new byte[arbol.Count * 16][];
        for (var desde = 0; desde < arbol.Count; desde++)
        {
            for (var medio = 0; medio < 16; medio++)
            {
                var cur = desde;
                List<byte> texto = [];
                for (var b = 3; b >= 0; b--)
                {
                    var sig = arbol[cur][(medio >> b) & 1];
                    if (sig == -Eos - 1)
                    {
                        cur = -1;
                        break;
                    }
                    if (sig > 0)
                        cur = sig;
                    else
                    {
                        texto.Add((byte)(-sig - 1));
                        cur = 0;
                    }
                }
                var idx = (desde << 4) | medio;
                Destinos[idx] = cur;
                Salidas[idx] = [.. texto];
            }
        }

        Exactos = [];
        Nombres = [];
        for (var i = Estatica.Length - 1; i >= 0; i--)
        {
            Exactos[Estatica[i]] = i + 1;
            Nombres[Estatica[i].Nombre] = i + 1;
        }
    }

    public static int Coste(string nombre, string valor) => nombre.Length + valor.Length + 32;

    public static string Descomprimir(ReadOnlySpan<byte> datos)
    {
        List<byte> salida = [];
        var nodo = 0;
        foreach (var octeto in datos)
        {
            var alto = octeto >> 4;
            var bajo = octeto & 0xF;
            var s1 = (nodo << 4) | alto;
            nodo = Destinos[s1];
            if (nodo < 0)
                throw new FalloH2(Compresion, "EOS dentro de una cadena Huffman");
            salida.AddRange(Salidas[s1]);
            var s2 = (nodo << 4) | bajo;
            nodo = Destinos[s2];
            if (nodo < 0)
                throw new FalloH2(Compresion, "EOS dentro de una cadena Huffman");
            salida.AddRange(Salidas[s2]);
        }
        if (!Finales.Contains(nodo))
            throw new FalloH2(Compresion, "relleno Huffman de ocho bits o más, o que no son unos");
        return Encoding.Latin1.GetString([.. salida]);
    }

    public static byte[] Comprimir(ReadOnlySpan<byte> datos)
    {
        List<byte> salida = [];
        ulong acumulado = 0;
        var bits = 0;
        foreach (var s in datos)
        {
            var l = Largos[s];
            acumulado = (acumulado << l) | Codigos[s];
            bits += l;
            while (bits >= 8)
            {
                bits -= 8;
                salida.Add((byte)(acumulado >> bits));
            }
            acumulado &= (1UL << bits) - 1;
        }
        if (bits > 0)
        {
            var resto = 8 - bits;
            salida.Add((byte)((acumulado << resto) | ((1UL << resto) - 1)));
        }
        return [.. salida];
    }

    public static int LeerEntero(ReadOnlySpan<byte> bloque, ref int i, int bits)
    {
        var mascara = (1 << bits) - 1;
        var valor = bloque[i++] & mascara;
        if (valor < mascara)
            return valor;
        var desplazamiento = 0;
        while (true)
        {
            if (i >= bloque.Length)
                throw new FalloH2(Compresion, "entero HPACK cortado");
            if (desplazamiento > 28)
                throw new FalloH2(Compresion, "entero HPACK demasiado grande");
            var octeto = bloque[i++];
            valor += (octeto & 0x7F) << desplazamiento;
            desplazamiento += 7;
            if ((octeto & 0x80) == 0)
                return valor;
        }
    }

    static void EscribirEntero(List<byte> dst, int valor, int bits, byte bandera = 0)
    {
        var mascara = (1 << bits) - 1;
        if (valor < mascara)
        {
            dst.Add((byte)(bandera | valor));
            return;
        }
        dst.Add((byte)(bandera | mascara));
        valor -= mascara;
        while (valor >= 0x80)
        {
            dst.Add((byte)((valor & 0x7F) | 0x80));
            valor >>= 7;
        }
        dst.Add((byte)valor);
    }

    static void EscribirTexto(List<byte> dst, string texto)
    {
        var crudo = Encoding.Latin1.GetBytes(texto);
        var comprimido = Comprimir(crudo);
        if (comprimido.Length < crudo.Length)
        {
            EscribirEntero(dst, comprimido.Length, 7, 0x80);
            dst.AddRange(comprimido);
        }
        else
        {
            EscribirEntero(dst, crudo.Length, 7);
            dst.AddRange(crudo);
        }
    }

    public static byte[] Codificar(IEnumerable<(string Nombre, string Valor)> campos)
    {
        List<byte> salida = [];
        foreach (var (nombre, valor) in campos)
        {
            if (Exactos.TryGetValue((nombre, valor), out var exacto))
            {
                EscribirEntero(salida, exacto, 7, 0x80);
                continue;
            }
            if (Nombres.TryGetValue(nombre, out var idx))
                EscribirEntero(salida, idx, 4);
            else
            {
                salida.Add(0);
                EscribirTexto(salida, nombre);
            }
            EscribirTexto(salida, valor);
        }
        return [.. salida];
    }

    public sealed class Decodificador(int maximo = 4096, int lista = 16384)
    {
        readonly LinkedList<(string Nombre, string Valor)> tabla = [];
        readonly int maximo = maximo;
        int tope = maximo;
        int ocupado;

        public List<(string Nombre, string Valor)> Decodificar(ReadOnlySpan<byte> bloque)
        {
            List<(string Nombre, string Valor)> campos = [];
            var tamano = 0;
            var i = 0;
            var alPrincipio = true;
            while (i < bloque.Length)
            {
                var octeto = bloque[i];
                (string Nombre, string Valor) campo;
                if ((octeto & 0x80) != 0)
                    campo = Buscar(LeerEntero(bloque, ref i, 7));
                else if ((octeto & 0x40) != 0)
                {
                    campo = Literal(bloque, ref i, 6);
                    Meter(campo);
                }
                else if ((octeto & 0x20) != 0)
                {
                    if (!alPrincipio)
                        throw new FalloH2(Compresion, "actualización de tabla fuera del principio del bloque");
                    var nuevo = LeerEntero(bloque, ref i, 5);
                    if (nuevo > maximo)
                        throw new FalloH2(Compresion, "actualización de tabla mayor que la negociada");
                    tope = nuevo;
                    Desalojar(0);
                    continue;
                }
                else
                    campo = Literal(bloque, ref i, 4);

                alPrincipio = false;
                tamano += Coste(campo.Nombre, campo.Valor);
                campos.Add(campo);
                if (tamano > lista)
                    throw new FalloH2(Calma, "la lista de cabeceras se pasa del máximo al expandirse");
                if (campos.Count > MaxCampos)
                    throw new FalloH2(Calma, "más campos de los que se admiten");
            }
            return campos;
        }

        void Meter((string Nombre, string Valor) campo)
        {
            var sitio = Coste(campo.Nombre, campo.Valor);
            Desalojar(sitio);
            if (sitio <= tope)
            {
                tabla.AddFirst(campo);
                ocupado += sitio;
            }
        }

        void Desalojar(int sitio)
        {
            while (tabla.Last is { } ultimo && ocupado + sitio > tope)
            {
                ocupado -= Coste(ultimo.Value.Nombre, ultimo.Value.Valor);
                tabla.RemoveLast();
            }
        }

        (string Nombre, string Valor) Buscar(int indice)
        {
            if (indice > 0 && indice <= Estatica.Length)
                return Estatica[indice - 1];
            var din = indice - Estatica.Length;
            if (din > 0 && din <= tabla.Count)
            {
                var n = tabla.First;
                for (var k = 1; k < din; k++)
                    n = n!.Next;
                return n!.Value;
            }
            throw new FalloH2(Compresion, $"índice de HPACK fuera de la tabla: {indice}");
        }

        (string Nombre, string Valor) Literal(ReadOnlySpan<byte> bloque, ref int i, int bits)
        {
            var indice = LeerEntero(bloque, ref i, bits);
            var nombre = indice != 0 ? Buscar(indice).Nombre : Cadena(bloque, ref i);
            var valor = Cadena(bloque, ref i);
            return (nombre, valor);
        }

        string Cadena(ReadOnlySpan<byte> bloque, ref int i)
        {
            if (i >= bloque.Length)
                throw new FalloH2(Compresion, "cadena HPACK cortada");
            var huffman = (bloque[i] & 0x80) != 0;
            var largo = LeerEntero(bloque, ref i, 7);
            if (largo > bloque.Length - i)
                throw new FalloH2(Compresion, "cadena HPACK cortada");
            var estimado = huffman ? largo * 8 / 30 : largo;
            if (estimado > lista)
                throw new FalloH2(Calma, "una cadena que no cabe en la lista de cabeceras");
            var crudo = bloque.Slice(i, largo);
            i += largo;
            return huffman ? Descomprimir(crudo) : Encoding.Latin1.GetString(crudo);
        }
    }
}
