using System.Text;
using System.Text.Json;
using Cero;

namespace Casos;

public static class ObservabilidadPruebas
{
    public static async Task Obs_001_a_007_salud()
    {
        var bd = true;
        var salud = new Salud(publico: false)
            .Comprobacion("bd", () => bd)
            .Comprobacion("cola", () => true);
        var s = new Servidor().Get("/salud/vida", salud.Vivo).Get("/salud/lista", salud.Listo);

        var r = await s.Responder(new Peticion("GET", "/salud/vida"));
        Afirmar.Igual(200, r.Estado, "OBS-001");
        Afirmar.Verdad(Encoding.UTF8.GetString(r.Cuerpo).Contains("activo_ms"), "OBS-001 activo_ms");

        r = await s.Responder(new Peticion("GET", "/salud/lista"));
        Afirmar.Igual(200, r.Estado, "OBS-002");
        Afirmar.Verdad(Encoding.UTF8.GetString(r.Cuerpo).Contains("bd"), "OBS-002 bd");

        bd = false;
        Afirmar.Igual(200, (await s.Responder(new Peticion("GET", "/salud/vida"))).Estado, "OBS-003 vida");
        r = await s.Responder(new Peticion("GET", "/salud/lista"));
        Afirmar.Igual(503, r.Estado, "OBS-003 lista");
        using var doc = JsonDocument.Parse(r.Cuerpo);
        var comp = doc.RootElement.GetProperty("comprobaciones");
        Afirmar.Igual("mal", comp.GetProperty("bd").GetString(), "OBS-004 bd");
        Afirmar.Igual("bien", comp.GetProperty("cola").GetString(), "OBS-004 cola");

        var lanza = new Salud().Comprobacion("caida", () => throw new InvalidOperationException("boom"));
        Afirmar.Igual(503, (await new Servidor().Get("/salud/lista", lanza.Listo).Responder(new Peticion("GET", "/salud/lista"))).Estado, "OBS-005");

        var pub = new Salud(publico: true).Comprobacion("bd-secreta", () => throw new InvalidOperationException("clave-secreta"));
        var rp = await new Servidor().Get("/salud/lista", pub.Listo).Responder(new Peticion("GET", "/salud/lista"));
        Afirmar.Igual(503, rp.Estado, "OBS-006");
        var textoP = Encoding.UTF8.GetString(rp.Cuerpo);
        Afirmar.Verdad(!textoP.Contains("bd-secreta") && !textoP.Contains("clave-secreta"), "OBS-006 sin filtrar");

        var pubOk = new Salud(publico: true).Comprobacion("bd-secreta", () => true);
        var rpOk = await new Servidor().Get("/salud/lista", pubOk.Listo).Responder(new Peticion("GET", "/salud/lista"));
        Afirmar.Igual(200, rpOk.Estado, "OBS-007");
        Afirmar.Verdad(!Encoding.UTF8.GetString(rpOk.Cuerpo).Contains("bd-secreta"), "OBS-007 sin nombres");
    }

    public static async Task Obs_008_a_012_registro()
    {
        List<string> lineas = [];
        var reg = new Registrador(Nivel.Info, lineas.Add);
        reg.Escribir(Nivel.Depura, "app", "silenciada");
        reg.Escribir(Nivel.Info, "app", "usuario {} edad {}", null, "ana", 30);
        reg.Escribir(Nivel.Error, "app", "fallo {}", new InvalidOperationException("roto"));
        Afirmar.Igual(2, lineas.Count, "OBS-009");
        Afirmar.Verdad(lineas[0].Contains("INFO") && lineas[0].Contains("app") && lineas[0].Contains("usuario ana edad 30"), "OBS-008");
        Afirmar.Verdad(lineas[1].Contains("InvalidOperationException") && lineas[1].Contains("roto") && lineas[1].Contains("{}"), "OBS-010/011");
        Afirmar.Igual("a=1 b={}", Registrador.Interpolar("a={} b={}", 1), "OBS-011 menos");
        Afirmar.Igual("a=1", Registrador.Interpolar("a={}", 1, 2, 3), "OBS-011 más");

        List<string> vacio = [];
        new Registrador(Nivel.Nada, vacio.Add).Escribir(Nivel.Error, "app", "callado");
        Afirmar.Igual(0, vacio.Count, "OBS-009 NADA");

        List<string> acc = [];
        var s = new Servidor()
            .ConAcceso(new Acceso(acc.Add))
            .Get("/vista", _ => Respuesta.Texto("ok").Con("X-Mala", "a\nb"));
        var r = await s.Responder(new Peticion("GET", "/vista"));
        Afirmar.Igual(500, r.Estado, "estado final");
        Afirmar.Verdad(acc.Count == 1 && acc[0].Contains(" 500 "), "OBS-012");
    }

    public static async Task Obs_013_a_023_metricas_y_acceso()
    {
        var m = new Metricas("/salud", "/metricas");
        List<string> acc = [];
        var a = new Acceso(acc.Add, "/salud", "/metricas");
        var s = new Servidor()
            .ConMetricas(m)
            .ConAcceso(a)
            .Get("/usuarios/{id}", _ => "ok")
            .Get("/falla", _ => throw new InvalidOperationException("boom"))
            .Get("/salud/vida", new Salud().Vivo)
            .Get("/metricas", m.Exponer);

        await s.Responder(new Peticion("GET", "/usuarios/1?activo=true"));
        await s.Responder(new Peticion("GET", "/usuarios/2"));
        await s.Responder(new Peticion("GET", "/nada"));
        await s.Responder(new Peticion("GET", "/falla"));
        await s.Responder(new Peticion("GET", "/salud/vida"));

        var expo = Encoding.UTF8.GetString((await s.Responder(new Peticion("GET", "/metricas"))).Cuerpo);
        foreach (var esperado in new[]
        {
            "cero_requests_total{ruta=\"/usuarios/{id}\"} 2",
            "cero_requests_total{ruta=\"(sin ruta)\"} 1",
            "cero_request_errors_total{ruta=\"(sin ruta)\"} 1",
            "cero_all_requests_total 4",
            "cero_all_request_errors_total 2",
            "quantile=\"0.95\"",
        })
        {
            Afirmar.Verdad(expo.Contains(esperado), $"falta {esperado}");
        }
        Afirmar.Verdad(!expo.Contains("/usuarios/1") && !expo.Contains("/salud"), "OBS-014/017");
        Afirmar.Igual(4, acc.Count, "OBS-023");
        Afirmar.Verdad(acc[0].Contains("GET /usuarios/1?activo=true") && acc[0].Contains(" - - ["), "OBS-019/020/021");
        Afirmar.Verdad(acc[3].Contains(" 500 "), "OBS-022");
    }
}
