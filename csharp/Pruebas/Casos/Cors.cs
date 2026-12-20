using Cero;

namespace Casos;

public static class CorsPruebas
{
    static string? Cabecera(Respuesta r, string nombre) =>
        r.Cabeceras.FirstOrDefault(c => c.Nombre.Equals(nombre, StringComparison.OrdinalIgnoreCase)).Valor;

    static Dictionary<string, string> DeCors(Respuesta r) =>
        r.Cabeceras
            .Where(c => c.Nombre.StartsWith("access-control-", StringComparison.OrdinalIgnoreCase))
            .ToDictionary(c => c.Nombre.ToLowerInvariant(), c => c.Valor);

    static Servidor App(Cors cors, Action contar) =>
        new Servidor()
            .Cors(cors)
            .Get("/api", _ => { contar(); return "ok"; })
            .Get("/variada", _ => Respuesta.Texto("ok").Con("Vary", "Accept-Encoding"));

    static Task<Respuesta> Pedir(Servidor s, string verbo, string destino, params (string, string)[] cab) =>
        s.Responder(new Peticion(verbo, destino, cab) { Cliente = "10.0.0.1" });

    public static async Task Seg_008_origen_permitido_recibe_permiso()
    {
        var llamadas = 0;
        var s = App(new Cors(["https://app.pe"]), () => llamadas++);
        var r = await Pedir(s, "GET", "/api", ("Origin", "https://app.pe"));
        Afirmar.Igual(200, r.Estado, "estado");
        Afirmar.Igual("https://app.pe", Cabecera(r, "Access-Control-Allow-Origin"), "allow-origin");
    }

    public static async Task Seg_009_vary_origin_se_anade_y_se_suma()
    {
        var llamadas = 0;
        var s = App(new Cors(["https://app.pe"]), () => llamadas++);
        foreach (var origen in new[] { "https://app.pe", "https://malo.pe" })
            Afirmar.Verdad((Cabecera(await Pedir(s, "GET", "/api", ("Origin", origen)), "Vary") ?? "").Contains("Origin"), origen);
        var r = await Pedir(s, "GET", "/variada", ("Origin", "https://app.pe"));
        Afirmar.Igual(1, r.Cabeceras.Count(c => c.Nombre.Equals("vary", StringComparison.OrdinalIgnoreCase)), "un solo Vary");
        Afirmar.Igual("Accept-Encoding, Origin", Cabecera(r, "Vary"), "Vary combinado");
    }

    public static async Task Seg_010_origen_ajeno_sin_permiso_pero_no_bloqueado()
    {
        var llamadas = 0;
        var s = App(new Cors(["https://app.pe"], credenciales: true), () => llamadas++);
        var r = await Pedir(s, "GET", "/api", ("Origin", "https://malo.pe"));
        Afirmar.Igual(200, r.Estado, "estado");
        Afirmar.Igual(1, llamadas, "la acción corre");
        Afirmar.Igual(0, DeCors(r).Count, "sin cabeceras CORS");
    }

    public static async Task Seg_011_sin_origin_ninguna_cabecera_cors()
    {
        var llamadas = 0;
        var s = App(new Cors(["https://app.pe"], credenciales: true), () => llamadas++);
        var r = await Pedir(s, "GET", "/api");
        Afirmar.Igual(200, r.Estado, "estado");
        Afirmar.Igual(0, DeCors(r).Count, "sin cabeceras CORS");
    }

    public static async Task Seg_012_preflight_admitido_204_y_solo_lo_anunciado()
    {
        var llamadas = 0;
        var s = App(new Cors(["https://app.pe"]), () => llamadas++);
        var r = await Pedir(s, "OPTIONS", "/api", ("Origin", "https://app.pe"), ("Access-Control-Request-Method", "POST"));
        Afirmar.Igual(204, r.Estado, "estado");
        Afirmar.Igual(0, llamadas, "preflight no ejecuta");
        Afirmar.Igual("https://app.pe", Cabecera(r, "Access-Control-Allow-Origin"), "allow-origin");
        Afirmar.Verdad((Cabecera(r, "Access-Control-Allow-Methods") ?? "").Contains("POST"), "POST");
        Afirmar.Verdad((Cabecera(r, "Access-Control-Allow-Headers") ?? "").Contains("Content-Type"), "Content-Type");
        Afirmar.Verdad(int.TryParse(Cabecera(r, "Access-Control-Max-Age"), out var edad) && edad > 0, "Max-Age");
        Afirmar.Igual(204, (await Pedir(s, "OPTIONS", "/api", ("Origin", "https://app.pe"), ("Access-Control-Request-Method", "PUT"), ("Access-Control-Request-Headers", "content-type, X-CSRF-TOKEN"))).Estado, "case insensitive");
        Afirmar.Igual(403, (await Pedir(s, "OPTIONS", "/api", ("Origin", "https://app.pe"), ("Access-Control-Request-Method", "PROPFIND"))).Estado, "método no admitido");
        Afirmar.Igual(403, (await Pedir(s, "OPTIONS", "/api", ("Origin", "https://app.pe"), ("Access-Control-Request-Method", "POST"), ("Access-Control-Request-Headers", "content-type, x-secreta"))).Estado, "cabecera no admitida");
    }

    public static async Task Seg_013_preflight_ajeno_403()
    {
        var llamadas = 0;
        var s = App(new Cors(["https://app.pe"]), () => llamadas++);
        var r = await Pedir(s, "OPTIONS", "/api", ("Origin", "https://malo.pe"), ("Access-Control-Request-Method", "POST"));
        Afirmar.Igual(403, r.Estado, "estado");
        Afirmar.Igual(0, llamadas, "no ejecuta");
        Afirmar.Igual(0, DeCors(r).Count, "sin cabeceras CORS");
    }

    public static async Task Seg_014_comodin_y_credenciales()
    {
        var llamadas = 0;
        var comodin = App(new Cors(["*"]), () => llamadas++);
        Afirmar.Igual("*", Cabecera(await Pedir(comodin, "GET", "/api", ("Origin", "https://cualquiera.pe")), "Access-Control-Allow-Origin"), "comodín");
        var cred = App(new Cors(["https://app.pe"], credenciales: true), () => llamadas++);
        var r = await Pedir(cred, "GET", "/api", ("Origin", "https://app.pe"));
        Afirmar.Igual("https://app.pe", Cabecera(r, "Access-Control-Allow-Origin"), "origen concreto");
        Afirmar.Igual("true", Cabecera(r, "Access-Control-Allow-Credentials"), "credenciales");
        Afirmar.Lanza<ArgumentException>(() => new Cors(["*"], credenciales: true));
    }

    public static async Task El_429_lleva_cors()
    {
        var llamadas = 0;
        var s = App(new Cors(["https://app.pe"]), () => llamadas++).Limite(1, TimeSpan.FromMinutes(1));
        await Pedir(s, "GET", "/api", ("Origin", "https://app.pe"));
        var r = await Pedir(s, "GET", "/api", ("Origin", "https://app.pe"));
        Afirmar.Igual(429, r.Estado, "429");
        Afirmar.Igual("https://app.pe", Cabecera(r, "Access-Control-Allow-Origin"), "CORS en 429");
    }

    public static async Task Options_sin_request_method_no_es_preflight()
    {
        var llamadas = 0;
        var s = App(new Cors(["https://app.pe"]), () => llamadas++);
        Afirmar.Igual(405, (await Pedir(s, "OPTIONS", "/api", ("Origin", "https://app.pe"))).Estado, "405");
    }
}
