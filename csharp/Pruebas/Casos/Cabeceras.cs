using Cero;

namespace Casos;

public static class Cabeceras
{
    static string? Cabecera(Respuesta r, string nombre) =>
        r.Cabeceras.FirstOrDefault(c => c.Nombre.Equals(nombre, StringComparison.OrdinalIgnoreCase)).Valor;

    static Servidor App() =>
        new Servidor()
            .Get("/", _ => "ok")
            .Get("/falla", _ => throw new InvalidOperationException("boom"))
            .Get("/propia", _ => Respuesta.Texto("ok").Con("X-Frame-Options", "SAMEORIGIN"))
            .Get("/mal", _ => Respuesta.Texto("ok").Con("X-Vista", "a\nb"));

    static Task<Respuesta> Pedir(Servidor s, string verbo, string destino, bool segura = false) =>
        s.Responder(new Peticion(verbo, destino) { Segura = segura });

    public static async Task Seg_001_nosniff_en_toda_respuesta()
    {
        var s = App();
        foreach (var (verbo, destino, estado) in new[] { ("GET", "/", 200), ("GET", "/nada", 404), ("PUT", "/", 405), ("GET", "/falla", 500) })
        {
            var r = await Pedir(s, verbo, destino);
            Afirmar.Igual(estado, r.Estado, $"{verbo} {destino}");
            Afirmar.Igual("nosniff", Cabecera(r, "X-Content-Type-Options"), "nosniff");
        }
        s.Limite(1, TimeSpan.FromMinutes(1));
        await s.Responder(new Peticion("GET", "/") { Cliente = "10.0.0.1" });
        var limite = await s.Responder(new Peticion("GET", "/") { Cliente = "10.0.0.1" });
        Afirmar.Igual(429, limite.Estado, "429");
        Afirmar.Igual("nosniff", Cabecera(limite, "X-Content-Type-Options"), "nosniff en 429");
    }

    public static async Task Seg_001_nosniff_en_rechazo_del_parser()
    {
        using var s = App();
        s.Arrancar();
        var visto = await Cliente.Pedir(s.Puerto, "GET / HTTP/1.1\r\nConnection: close\r\n\r\n");
        Afirmar.Igual(400, visto.Estado, "400 sin Host");
        Afirmar.Igual("nosniff", visto.Cabecera("x-content-type-options"), "nosniff en 400");
        Afirmar.Igual("DENY", visto.Cabecera("x-frame-options"), "X-Frame-Options en 400");
    }

    public static async Task Seg_002_impide_el_enmarcado()
    {
        var r = await Pedir(App(), "GET", "/");
        Afirmar.Igual("DENY", Cabecera(r, "X-Frame-Options"), "X-Frame-Options");
    }

    public static async Task Seg_003_declara_politica_de_referente()
    {
        var r = await Pedir(App(), "GET", "/");
        Afirmar.Igual("strict-origin-when-cross-origin", Cabecera(r, "Referrer-Policy"), "Referrer-Policy");
    }

    public static async Task Seg_004_deniega_camara_microfono_y_ubicacion()
    {
        var politica = Cabecera(await Pedir(App(), "GET", "/"), "Permissions-Policy") ?? "";
        foreach (var permiso in new[] { "camera=()", "microphone=()", "geolocation=()" })
            Afirmar.Verdad(politica.Contains(permiso), $"falta {permiso} en {politica}");
    }

    public static async Task Seg_005_sin_tls_no_hay_hsts()
    {
        var s = App();
        Afirmar.Verdad(Cabecera(await Pedir(s, "GET", "/", false), "Strict-Transport-Security") is null, "sin TLS");
        Afirmar.Verdad((Cabecera(await Pedir(s, "GET", "/", true), "Strict-Transport-Security") ?? "").Contains("max-age="), "con TLS");
        using var vivo = App();
        vivo.Arrancar();
        var visto = await Cliente.Get(vivo.Puerto, "/");
        Afirmar.Igual(200, visto.Estado, "estado");
        Afirmar.Verdad(visto.Cabecera("strict-transport-security") is null, "sin TLS por socket");
    }

    public static async Task Seg_006_sin_csp_declarada_no_se_inventa()
    {
        var s = App();
        foreach (var segura in new[] { false, true })
            Afirmar.Verdad(Cabecera(await Pedir(s, "GET", "/", segura), "Content-Security-Policy") is null, "sin CSP");
    }

    public static async Task Seg_007_aflojar_enmarcado_y_declarar_csp_sin_tocar_el_resto()
    {
        var baseR = await Pedir(App(), "GET", "/");
        var medida = App().Cabeceras(new CabecerasSeguridad(Enmarcado: "SAMEORIGIN", Csp: "default-src 'self'"));
        var r = await Pedir(medida, "GET", "/");
        Afirmar.Igual("SAMEORIGIN", Cabecera(r, "X-Frame-Options"), "enmarcado");
        Afirmar.Igual("default-src 'self'", Cabecera(r, "Content-Security-Policy"), "CSP");
        foreach (var nombre in new[] { "X-Content-Type-Options", "Referrer-Policy", "Permissions-Policy" })
            Afirmar.Igual(Cabecera(baseR, nombre), Cabecera(r, nombre), nombre);
    }

    public static async Task La_cabecera_propia_gana_sin_duplicarse()
    {
        var r = await Pedir(App(), "GET", "/propia");
        Afirmar.Igual(1, r.Cabeceras.Count(c => c.Nombre.Equals("x-frame-options", StringComparison.OrdinalIgnoreCase)), "una sola X-Frame-Options");
        Afirmar.Igual("SAMEORIGIN", Cabecera(r, "X-Frame-Options"), "gana la propia");
    }

    public static async Task Cada_servidor_tiene_sus_cabeceras()
    {
        var a = App().Cabeceras(new CabecerasSeguridad(Enmarcado: "SAMEORIGIN"));
        var b = App();
        Afirmar.Igual("SAMEORIGIN", Cabecera(await Pedir(a, "GET", "/"), "X-Frame-Options"), "a");
        Afirmar.Igual("DENY", Cabecera(await Pedir(b, "GET", "/"), "X-Frame-Options"), "b intacto");
    }

    public static async Task Cabeceras_al_azar()
    {
        const int semilla = 20261219;
        var azar = new Random(semilla);
        var s = App();
        string[] caminos = ["/", "/nada", "/propia", "/falla", "/mal"];
        string[] verbos = ["GET", "POST", "PUT", "DELETE"];
        for (var paso = 0; paso < 2000; paso++)
        {
            var verbo = verbos[azar.Next(verbos.Length)];
            var camino = caminos[azar.Next(caminos.Length)];
            var segura = azar.Next(2) == 1;
            var r = await Pedir(s, verbo, camino, segura);
            Afirmar.Igual("nosniff", Cabecera(r, "X-Content-Type-Options"), $"semilla={semilla} paso={paso}");
            Afirmar.Igual("strict-origin-when-cross-origin", Cabecera(r, "Referrer-Policy"), $"semilla={semilla} paso={paso}");
            Afirmar.Igual(segura, Cabecera(r, "Strict-Transport-Security") is not null, $"semilla={semilla} paso={paso} hsts");
            Afirmar.Verdad(Cabecera(r, "Content-Security-Policy") is null, $"semilla={semilla} paso={paso} csp");
        }
    }
}
