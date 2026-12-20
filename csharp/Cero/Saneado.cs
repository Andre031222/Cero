using System.Net;
using System.Text;
using System.Text.RegularExpressions;

namespace Cero;

public static partial class Saneado
{
    internal const int ProfundidadMaxima = 100;

    internal static readonly HashSet<string> Permitidas =
        ["p", "b", "i", "em", "strong", "a", "ul", "ol", "li", "br", "code", "pre", "blockquote", "div", "span"];

    internal static readonly Dictionary<string, HashSet<string>> Atributos = new()
    {
        ["a"] = ["href", "title"],
    };

    static readonly HashSet<string> Esquemas = ["http", "https", "mailto"];

    static readonly HashSet<string> ConContenido =
        ["script", "style", "template", "iframe", "frame", "frameset", "object", "embed", "applet", "svg", "math",
         "noscript", "noembed", "noframes", "xmp", "plaintext", "textarea", "select", "title"];

    static readonly HashSet<string> Vacias =
        ["area", "base", "br", "col", "embed", "hr", "img", "input", "link", "meta", "source", "track", "wbr", "frame"];

    static readonly HashSet<string> Reservados =
        ["con", "prn", "aux", "nul",
         "com1", "com2", "com3", "com4", "com5", "com6", "com7", "com8", "com9",
         "lpt1", "lpt2", "lpt3", "lpt4", "lpt5", "lpt6", "lpt7", "lpt8", "lpt9"];

    [GeneratedRegex(@"[\x00-\x20\x7f]+")]
    private static partial Regex Invisible();

    [GeneratedRegex(@"^([a-z][a-z0-9+.-]*):")]
    private static partial Regex Esquema();

    [GeneratedRegex(@"[^A-Za-z0-9._-]")]
    private static partial Regex NoSeguro();

    public static string Html(string entrada) => Sanear(entrada, true);

    public static string Texto(string entrada) => Sanear(entrada, false);

    public static string Nombre(string entrada)
    {
        var corte = entrada.LastIndexOfAny(['/', '\\']);
        var nombreBase = corte < 0 ? entrada : entrada[(corte + 1)..];
        var limpio = NoSeguro().Replace(nombreBase, "_").Trim('.', '_');
        if (limpio.Length > 255)
            limpio = limpio[..255];
        if (limpio.Length == 0)
            return "archivo";
        var punto = limpio.IndexOf('.');
        var primero = (punto < 0 ? limpio : limpio[..punto]).ToLowerInvariant();
        if (Reservados.Contains(primero))
        {
            limpio = "_" + limpio;
            if (limpio.Length > 255)
                limpio = limpio[..255];
        }
        return limpio;
    }

    static string Sanear(string entrada, bool conMarcado)
    {
        var salida = new StringBuilder();
        var abiertas = new Stack<string>();
        var cuantas = new Dictionary<string, int>();
        var dentro = 0;

        void EscribirTexto(string datos)
        {
            if (dentro > 0)
                return;
            foreach (var c in Decodificar(datos))
            {
                switch (c)
                {
                    case '&': salida.Append("&amp;"); break;
                    case '<': salida.Append("&lt;"); break;
                    case '>': salida.Append("&gt;"); break;
                    default: salida.Append(c); break;
                }
            }
        }

        void Cerrar(string etiqueta)
        {
            if (dentro > 0)
            {
                if (ConContenido.Contains(etiqueta))
                    dentro--;
                return;
            }
            if (!cuantas.TryGetValue(etiqueta, out var n) || n == 0)
                return;
            while (true)
            {
                var cima = abiertas.Pop();
                cuantas[cima]--;
                salida.Append("</").Append(cima).Append('>');
                if (cima == etiqueta)
                    return;
            }
        }

        void Abrir(string etiqueta, List<(string Nombre, string Valor)> attrs, bool autoCierre)
        {
            if (ConContenido.Contains(etiqueta) || dentro > 0)
            {
                if (ConContenido.Contains(etiqueta) && !Vacias.Contains(etiqueta) && !autoCierre)
                    dentro++;
                return;
            }
            if (!conMarcado || !Permitidas.Contains(etiqueta))
                return;
            var vacia = Vacias.Contains(etiqueta);
            if (!vacia && abiertas.Count >= ProfundidadMaxima)
                return;
            salida.Append('<').Append(etiqueta);
            if (Atributos.TryGetValue(etiqueta, out var permitidos))
            {
                foreach (var (nombre, crudo) in attrs)
                {
                    if (!permitidos.Contains(nombre))
                        continue;
                    var valor = Decodificar(crudo);
                    if (nombre == "href" && !EnlaceSeguro(valor))
                        continue;
                    salida.Append(' ').Append(nombre).Append("=\"").Append(EscaparAtributo(valor)).Append('"');
                }
            }
            salida.Append('>');
            if (!vacia)
            {
                abiertas.Push(etiqueta);
                cuantas[etiqueta] = cuantas.GetValueOrDefault(etiqueta) + 1;
                if (autoCierre)
                    Cerrar(etiqueta);
            }
        }

        var i = 0;
        while (i < entrada.Length)
        {
            var lt = entrada.IndexOf('<', i);
            if (lt < 0)
            {
                EscribirTexto(entrada[i..]);
                break;
            }
            if (lt > i)
                EscribirTexto(entrada[i..lt]);
            if (entrada.AsSpan(lt).StartsWith("<!--"))
            {
                var fin = entrada.IndexOf("-->", lt + 4, StringComparison.Ordinal);
                if (fin < 0)
                    break;
                i = fin + 3;
                continue;
            }
            if (lt + 1 >= entrada.Length)
            {
                EscribirTexto("<");
                break;
            }
            var siguiente = entrada[lt + 1];
            if (siguiente == '/')
            {
                if (!LeerCierre(entrada, lt + 2, out var etiqueta, out var fin))
                {
                    i = lt + 1;
                    continue;
                }
                Cerrar(etiqueta);
                i = fin;
                continue;
            }
            if (!EsLetra(siguiente))
            {
                EscribirTexto("<");
                i = lt + 1;
                continue;
            }
            if (!LeerApertura(entrada, lt + 1, out var tag, out var attrs, out var autoCierre, out var finTag))
                break;
            Abrir(tag, attrs, autoCierre);
            i = finTag;
        }
        while (abiertas.Count > 0)
            salida.Append("</").Append(abiertas.Pop()).Append('>');
        return salida.ToString();
    }

    internal static bool EnlaceSeguro(string valor)
    {
        var limpio = Invisible().Replace(valor, "").ToLowerInvariant();
        var m = Esquema().Match(limpio);
        return !m.Success || Esquemas.Contains(m.Groups[1].Value);
    }

    internal static string Decodificar(string texto) => WebUtility.HtmlDecode(texto.Replace("&colon;", ":"));

    static string EscaparAtributo(string valor) =>
        valor.Replace("&", "&amp;").Replace("<", "&lt;").Replace(">", "&gt;").Replace("\"", "&quot;");

    static bool EsLetra(char c) => c is >= 'a' and <= 'z' or >= 'A' and <= 'Z';
    static bool EsNombre(char c) => EsLetra(c) || c is >= '0' and <= '9' or '-' or '_' or ':';
    static bool EsEspacio(char c) => c is ' ' or '\t' or '\n' or '\r' or '\f';

    internal static bool LeerCierre(string s, int i, out string etiqueta, out int fin)
    {
        var inicio = i;
        while (i < s.Length && EsNombre(s[i]))
            i++;
        etiqueta = s[inicio..i].ToLowerInvariant();
        fin = s.IndexOf('>', i);
        if (fin < 0)
        {
            fin = s.Length;
            return false;
        }
        fin++;
        return etiqueta.Length > 0;
    }

    internal static bool LeerApertura(string s, int i, out string etiqueta, out List<(string Nombre, string Valor)> attrs, out bool autoCierre, out int fin)
    {
        var inicio = i;
        while (i < s.Length && EsNombre(s[i]))
            i++;
        etiqueta = s[inicio..i].ToLowerInvariant();
        attrs = [];
        autoCierre = false;
        fin = s.Length;
        while (i < s.Length)
        {
            while (i < s.Length && EsEspacio(s[i]))
                i++;
            if (i >= s.Length)
                return false;
            if (s[i] == '>')
            {
                fin = i + 1;
                return true;
            }
            if (s[i] == '/')
            {
                autoCierre = true;
                i++;
                continue;
            }
            autoCierre = false;
            var n0 = i;
            while (i < s.Length && !EsEspacio(s[i]) && s[i] is not ('/' or '=' or '>'))
                i++;
            var nombre = s[n0..i].ToLowerInvariant();
            while (i < s.Length && EsEspacio(s[i]))
                i++;
            var valor = "";
            if (i < s.Length && s[i] == '=')
            {
                i++;
                while (i < s.Length && EsEspacio(s[i]))
                    i++;
                if (i >= s.Length)
                    return false;
                if (s[i] is '"' or '\'')
                {
                    var comilla = s[i++];
                    var v0 = i;
                    while (i < s.Length && s[i] != comilla)
                        i++;
                    if (i >= s.Length)
                        return false;
                    valor = s[v0..i];
                    i++;
                }
                else
                {
                    var v0 = i;
                    while (i < s.Length && !EsEspacio(s[i]) && s[i] != '>')
                        i++;
                    valor = s[v0..i];
                }
            }
            if (nombre.Length > 0)
                attrs.Add((nombre, valor));
            else if (i < s.Length)
                i++;
        }
        return false;
    }
}
