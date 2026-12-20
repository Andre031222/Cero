using System.Diagnostics;
using Cero;

namespace Casos;

public static class SaneadoPruebas
{
    static readonly string[] Ataques =
    [
        "<script>alert(1)</script>",
        "<SCRIPT SRC=//x.pe/a.js></SCRIPT>",
        "<script>alert(1)",
        "<scr<script>ipt>alert(1)</script>",
        "<img src=x onerror=alert(1)>",
        "<img/onerror=alert(1) src=x>",
        "<IMG SRC=x OnErRoR=alert(1)>",
        "<svg onload=alert(1)>",
        "<body onload=alert(1)>",
        "<a href=\"javascript:alert(1)\">x</a>",
        "<a href=\" JaVa\tScRiPt:alert(1)\">x</a>",
        "<a href=\"&#106;avascript:alert(1)\">x</a>",
        "<a href=\"java&#x0A;script:alert(1)\">x</a>",
        "<iframe srcdoc=\"<script>alert(1)</script>\"></iframe>",
        "<iframe><iframe></iframe><script>alert(1)</script></iframe>",
        "<style>@import 'javascript:alert(1)';</style>",
        "<object data=\"javascript:alert(1)\"></object>",
        "<embed src=\"javascript:alert(1)\">",
        "<noscript><p title=\"</noscript><img src=x onerror=alert(1)>\"></noscript>",
        "<math><a xlink:href=\"javascript:alert(1)\">x</a></math>",
        "<div style=\"background:url(javascript:alert(1))\">x</div>",
        "<!--<script>alert(1)</script>-->",
        "<b onclick=alert(1)",
        "<a href=\"javascript&colon;alert(1)\">x</a>",
        "<<b></b>script>alert(1)<<b></b>/script>",
        "<<b>img src=x onerror=alert(1)>",
        "<<script>script>alert(1)<</script>/script>",
        "&lt;script&gt;alert(1)&lt;/script&gt;",
    ];

    public static void Seg_023_elimina_peligros()
    {
        Afirmar.Igual("hola  mundo", Saneado.Html("hola <script>alert(1)</script> mundo"), "script");
        Afirmar.Igual("ab", Saneado.Html("a<style>body{}</style>b"), "style");
        Afirmar.Igual("ab", Saneado.Html("a<iframe src=x></iframe>b"), "iframe");
        Afirmar.Igual("<div>x</div>", Saneado.Html("<div onclick=\"malo()\">x</div>"), "onclick");
        Afirmar.Igual("<a>x</a>", Saneado.Html("<a href=\"javascript:malo()\">x</a>"), "javascript:");
        foreach (var ataque in Ataques)
        {
            var limpio = Saneado.Html(ataque);
            var i = 0;
            while (i < limpio.Length)
            {
                var lt = limpio.IndexOf('<', i);
                if (lt < 0)
                    break;
                if (lt + 1 < limpio.Length && limpio[lt + 1] == '/')
                {
                    Afirmar.Verdad(Saneado.LeerCierre(limpio, lt + 2, out var cierre, out var finC) && Saneado.Permitidas.Contains(cierre), $"{ataque} dejó cierre {cierre}");
                    i = finC;
                    continue;
                }
                Afirmar.Verdad(Saneado.LeerApertura(limpio, lt + 1, out var tag, out var attrs, out _, out var finA) && Saneado.Permitidas.Contains(tag), $"{ataque} dejó etiqueta {tag}");
                foreach (var (nombre, valor) in attrs)
                {
                    Afirmar.Verdad(Saneado.Atributos.TryGetValue(tag, out var adm) && adm.Contains(nombre), $"{ataque} dejó {tag}.{nombre}");
                    if (nombre == "href")
                        Afirmar.Verdad(Saneado.EnlaceSeguro(Saneado.Decodificar(valor)), $"{ataque} dejó href {valor}");
                }
                i = finA;
            }
        }
    }

    public static void Seg_024_conserva_marcado_inocuo()
    {
        foreach (var inocuo in new[]
        {
            "<p><b>hola</b></p>",
            "<ul><li>uno</li><li><i>dos</i></li></ul>",
            "<a href=\"https://x.pe/?a=1&amp;b=2\" title=\"t\">enlace</a>",
            "uno<br>dos",
            "<blockquote><p><em>a</em> <strong>b</strong></p></blockquote>",
            "<pre><code>x = 1</code></pre>",
            "<ol><li>uno</li></ol><div><span>x</span></div>",
            "a &amp; b &lt; c",
            "texto sin marcado",
        })
        {
            Afirmar.Igual(inocuo, Saneado.Html(inocuo), inocuo);
        }
        Afirmar.Igual("<a title=\"t\">y</a>", Saneado.Html("<a href=\"javascript:x()\" title=\"t\">y</a>"), "solo quita href");
        Afirmar.Igual("<b><i>x</i></b>y", Saneado.Html("<b><i>x</b>y</i>"), "cruces");
        Afirmar.Igual("<b>sin cerrar</b>", Saneado.Html("<b>sin cerrar"), "cierra al final");
    }

    public static void Seg_024_profundidad_y_entrada_hostil()
    {
        var prof = Saneado.Html(string.Concat(Enumerable.Repeat("<div>", 1000)) + "x" + string.Concat(Enumerable.Repeat("</div>", 1000)));
        var aperturas = prof.Split("<div>").Length - 1;
        var cierres = prof.Split("</div>").Length - 1;
        Afirmar.Verdad(aperturas <= Saneado.ProfundidadMaxima, $"profundidad {aperturas}");
        Afirmar.Igual(aperturas, cierres, "equilibrada");
        var reloj = Stopwatch.StartNew();
        var salida = Saneado.Html(string.Concat(Enumerable.Repeat("<b>", 100_000)) + string.Concat(Enumerable.Repeat("</i>", 50_000)));
        Afirmar.Verdad(reloj.Elapsed < TimeSpan.FromSeconds(5), $"tardó {reloj.Elapsed}");
        Afirmar.Igual(salida.Count(c => c == '<'), (salida.Split("</").Length - 1) * 2, "equilibrada hostil");
    }

    public static void Seg_025_sanear_texto_sin_etiquetas_ni_script()
    {
        Afirmar.Igual("hola mundo", Saneado.Texto("<p>hola <b>mundo</b></p>"), "texto plano");
        Afirmar.Igual("texto", Saneado.Texto("<script>alert(1)</script>texto"), "script");
        Afirmar.Igual("ad", Saneado.Texto("a<style>b{}</style><iframe>c</iframe>d"), "style e iframe");
        Afirmar.Igual("antes", Saneado.Texto("antes<script>alert(1)"), "script sin cerrar");
        Afirmar.Igual("&lt;script&gt;alert(1)&lt;/script&gt;", Saneado.Texto("<<b></b>script>alert(1)<<b></b>/script>"), "no se recompone");
        foreach (var ataque in Ataques)
            Afirmar.Verdad(!Saneado.Texto(ataque).Contains('<'), $"{ataque} dejó '<'");
    }

    public static void Seg_026_sanear_nombre()
    {
        Afirmar.Igual("passwd", Saneado.Nombre("../../etc/passwd"), "unix");
        Afirmar.Igual("a.txt", Saneado.Nombre(@"C:\temp\a.txt"), "windows");
        Afirmar.Igual("a.dll", Saneado.Nombre(@"..\..\windows/system32\a.dll"), "mixto");
        Afirmar.Igual("archivo", Saneado.Nombre("/etc/"), "carpeta");
        foreach (var vacio in new[] { "", "...", "..", ".", "/", @"\", "   ", "\0", "../" })
            Afirmar.Igual("archivo", Saneado.Nombre(vacio), vacio);
        Afirmar.Igual("in_forme_rm_-rf.pdf", Saneado.Nombre("in forme;rm -rf.pdf"), "raros");
        Afirmar.Igual("_CON", Saneado.Nombre("CON"), "reservado");
        Afirmar.Igual("_nul.txt", Saneado.Nombre("nul.txt"), "reservado ext");
        Afirmar.Igual(255, Saneado.Nombre(new string('a', 1000) + ".pdf").Length, "tope 255");
    }
}
