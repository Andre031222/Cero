using System.Security.Cryptography;
using System.Text;
using Cero;

namespace Casos;

public static class Pagos
{
    const string Secreto = "un-secreto-de-prueba-largo";
    static int avisos;
    static int cobros;
    static int corridas;

    static readonly Servidor servidor = new Servidor()
        .Aviso("/aviso/{origen}", Secreto, async p =>
        {
            await Task.Yield();
            if (p.Texto().Contains("falla"))
                throw new InvalidOperationException("falla");
            if (p.Texto().Contains("lento"))
                await Task.Delay(300);
            return new { avisos = Interlocked.Increment(ref avisos) };
        })
        .Aviso("/stripe", Secreto, _ => "ok", "Stripe-Signature")
        .Post("/cobro", p => (Interlocked.Increment(ref corridas), p.Texto()).Item2 switch
        {
            "falla" => throw new InvalidOperationException("falla"),
            "devuelve503" => Respuesta.Texto("pasarela caída", 503),
            "redirige" => Respuesta.Redirigir("/recibo"),
            "rechazo" => throw new Rechazo(402, "sin fondos"),
            "nan" => new { n = double.NaN },
            "galleta" => Respuesta.Texto("hecho").Con("Set-Cookie", "a=1"),
            "grande" => new byte[(1 << 20) + 1],
            _ => new { cobro = Interlocked.Increment(ref cobros) },
        })
        .Post("/lento", async _ =>
        {
            await Task.Delay(300);
            return (object?)new { cobro = Interlocked.Increment(ref cobros) };
        })
        .Idempotente();

    static string Firma(string cuerpo, long? t = null, string secreto = Secreto)
    {
        var marca = (t ?? DateTimeOffset.UtcNow.ToUnixTimeSeconds()).ToString();
        var hmac = HMACSHA256.HashData(Encoding.UTF8.GetBytes(secreto), Encoding.UTF8.GetBytes(marca + "." + cuerpo));
        return $"t={marca},v1={Convert.ToHexStringLower(hmac)}";
    }

    static Respuesta Pedir(string destino, string cuerpo, params (string, string)[] cabeceras) =>
        servidor.Responder(new Peticion("POST", destino, cabeceras, Encoding.UTF8.GetBytes(cuerpo))).GetAwaiter().GetResult();

    static string Texto(Respuesta r) => Encoding.UTF8.GetString(r.Cuerpo);

    static string? Cabecera(Respuesta r, string nombre) =>
        r.Cabeceras.Where(c => c.Nombre.Equals(nombre, StringComparison.OrdinalIgnoreCase)).Select(c => c.Valor).FirstOrDefault();

    public static void Pag_001_002_firma_sobre_el_cuerpo_crudo()
    {
        var cuerpo = "{ \"b\" :1,\t\"a\":\"\\u00f1\" }";
        Afirmar.Igual(200, Pedir("/aviso/x", cuerpo, ("Firma", Firma(cuerpo))).Estado, "PAG-001 PAG-002");
    }

    public static void Pag_004_cabecera_ausente_ilegible_o_repetida()
    {
        var cuerpo = "{\"id\":4}";
        Afirmar.Igual(400, Pedir("/aviso/x", cuerpo).Estado, "PAG-004 sin firma");
        foreach (var mala in new[] { "basura", "v1=00", "t=1", "t=1a,v1=00", "t=+1,v1=00", "t=1,v0=00" })
            Afirmar.Igual(400, Pedir("/aviso/x", cuerpo, ("Firma", mala)).Estado, $"PAG-004 {mala}");
        Afirmar.Igual(400, Pedir("/aviso/x", cuerpo, ("Firma", Firma(cuerpo)), ("Firma", Firma(cuerpo))).Estado, "PAG-004 dos");
    }

    public static void Pag_005_016_firma_mala_sin_pistas()
    {
        var cuerpo = "{\"id\":5}";
        var mala = Pedir("/aviso/x", cuerpo, ("Firma", Firma(cuerpo, secreto: "otro-secreto-de-prueba-largo")));
        var vieja = Pedir("/aviso/x", cuerpo, ("Firma", Firma(cuerpo, DateTimeOffset.UtcNow.ToUnixTimeSeconds() - 600)));
        var alterada = Pedir("/aviso/x", cuerpo + " ", ("Firma", Firma(cuerpo)));
        Afirmar.Igual(401, mala.Estado, "PAG-005");
        Afirmar.Igual(401, alterada.Estado, "PAG-005 cuerpo alterado");
        Afirmar.Igual("Firma", Cabecera(mala, "WWW-Authenticate"), "PAG-005");
        Afirmar.Igual(Texto(mala), Texto(vieja), "PAG-016");
        Afirmar.Verdad(!Texto(mala).Contains(Secreto), "PAG-016 PAG-029");
    }

    public static void Pag_006_007_varias_firmas_y_v0_ignorado()
    {
        var cuerpo = "{\"id\":6}";
        var buena = Firma(cuerpo);
        var t = buena.Split(',')[0];
        Afirmar.Igual(200, Pedir("/aviso/x", cuerpo, ("Firma", $"{t},v1={new string('0', 64)},{buena[(t.Length + 1)..]}")).Estado, "PAG-006");
        Afirmar.Igual(401, Pedir("/aviso/x", cuerpo, ("Firma", $"{t},v1={new string('0', 64)},v0={buena[(t.Length + 4)..]}")).Estado, "PAG-006 v0");
        Afirmar.Igual(401, Pedir("/aviso/x", cuerpo, ("Firma", $"{t},v1={buena[(t.Length + 4)..].ToUpperInvariant()}x")).Estado, "PAG-007");
    }

    public static void Pag_008_tolerancia()
    {
        var cuerpo = "{\"id\":8}";
        var ahora = DateTimeOffset.UtcNow.ToUnixTimeSeconds();
        Afirmar.Igual(401, Pedir("/aviso/x", cuerpo, ("Firma", Firma(cuerpo, ahora + 600))).Estado, "PAG-008 futura");
        Afirmar.Igual(200, Pedir("/aviso/x", cuerpo, ("Firma", Firma(cuerpo, ahora - 240))).Estado, "PAG-008 dentro");
    }

    public static async Task Pag_009_repeticion_y_en_curso()
    {
        var cuerpo = "{\"id\":9,\"lento\":1}";
        var firma = Firma(cuerpo);
        var antes = avisos;
        var primera = servidor.Responder(new Peticion("POST", "/aviso/x", [("Firma", firma)], Encoding.UTF8.GetBytes(cuerpo)));
        await Task.Delay(50);
        Afirmar.Igual(409, Pedir("/aviso/x", cuerpo, ("Firma", firma)).Estado, "PAG-009 en curso");
        Afirmar.Igual(200, (await primera).Estado, "PAG-009");
        Afirmar.Igual(200, Pedir("/aviso/x", cuerpo, ("Firma", firma)).Estado, "PAG-009 repetido");
        Afirmar.Igual(antes + 1, avisos, "PAG-009 una vez");
    }

    public static async Task Pag_003_011_por_trozos_y_tope_sobre_el_socket()
    {
        using var red = Banco.Nuevo(s => s.Aviso("/red/{x}", Secreto, _ => "ok"));
        var cuerpo = "{\"id\":3}";
        var trozos = $"{cuerpo[..4].Length:x}\r\n{cuerpo[..4]}\r\n{cuerpo[4..].Length:x}\r\n{cuerpo[4..]}\r\n0\r\n\r\n";
        var visto = await Cliente.Pedir(red.Puerto, $"POST /red/a HTTP/1.1\r\nHost: x\r\nFirma: {Firma(cuerpo)}\r\nTransfer-Encoding: chunked\r\n\r\n{trozos}");
        Afirmar.Igual(200, visto.Estado, "PAG-003");
        var grande = await Cliente.Pedir(red.Puerto, $"POST /red/b HTTP/1.1\r\nHost: x\r\nFirma: t=1,v1=00\r\nContent-Length: {(1 << 20) + 1}\r\n\r\n");
        Afirmar.Igual(413, grande.Estado, "PAG-011 por patrón, sin esperar el cuerpo");
        Afirmar.Igual(1L << 20, servidor.LimiteDe(servidor.Resolver(new Peticion("POST", "/aviso/otro"))), "PAG-011");
    }

    public static void Pag_010_los_vistos_vencen_con_la_tolerancia()
    {
        var aviso = new Aviso(Secreto, _ => Task.FromResult<object?>("ok"), "Firma", TimeSpan.FromSeconds(300));
        var cuerpo = "{}";
        aviso.Atender(new Peticion("POST", "/a", [("Firma", Firma(cuerpo))], Encoding.UTF8.GetBytes(cuerpo))).GetAwaiter().GetResult();
        Afirmar.Igual(1, aviso.Vistos, "PAG-010");
        aviso.Purgar(DateTimeOffset.UtcNow.ToUnixTimeSeconds() + 301);
        Afirmar.Igual(0, aviso.Vistos, "PAG-010 olvida lo que ya es viejo");
    }

    public static void Pag_012_013_no_json_y_fallo()
    {
        Afirmar.Igual(400, Pedir("/aviso/x", "no json", ("Firma", Firma("no json"))).Estado, "PAG-012");
        var cuerpo = "{\"falla\":1}";
        Afirmar.Igual(500, Pedir("/aviso/x", cuerpo, ("Firma", Firma(cuerpo))).Estado, "PAG-013");
        Afirmar.Igual(500, Pedir("/aviso/x", cuerpo, ("Firma", Firma(cuerpo))).Estado, "PAG-013 reintento");
    }

    public static void Pag_014_032_aviso_sin_cookie_ni_idempotencia()
    {
        var cuerpo = "{\"id\":14}";
        var r = Pedir("/aviso/x", cuerpo, ("Firma", "t=1,v1=00"), ("Idempotency-Key", "k14"));
        Afirmar.Igual(401, r.Estado, "PAG-032");
        var bien = Pedir("/aviso/x", cuerpo, ("Firma", Firma(cuerpo)), ("Idempotency-Key", "k14"));
        Afirmar.Igual(200, bien.Estado, "PAG-032");
        Afirmar.Igual(null, Cabecera(bien, "Set-Cookie"), "PAG-014");
        Afirmar.Igual(200, Pedir("/stripe", "{}", ("Stripe-Signature", Firma("{}"))).Estado, "cabecera configurable");
    }

    public static void Pag_015_secreto_corto_falla_al_registrar()
    {
        Afirmar.Lanza<ArgumentException>(() => new Servidor().Aviso("/a", "corto", _ => null));
        Afirmar.Lanza<ArgumentException>(() => new Servidor().Aviso("/a", Secreto, _ => null, "mala cabecera"));
    }

    public static void Pag_017_018_sin_clave_o_get()
    {
        var antes = cobros;
        Pedir("/cobro", "x");
        Pedir("/cobro", "x");
        Afirmar.Igual(antes + 2, cobros, "PAG-018");
        var get = servidor.Responder(new Peticion("GET", "/cobro", [("Idempotency-Key", "mala clave")])).GetAwaiter().GetResult();
        Afirmar.Igual(405, get.Estado, "PAG-017");
    }

    public static void Pag_019_clave_mala()
    {
        foreach (var mala in new[] { "", new string('a', 256), "a b", "ñ", "a/b" })
            Afirmar.Igual(400, Pedir("/cobro", "x", ("Idempotency-Key", mala)).Estado, $"PAG-019 {mala}");
        Afirmar.Igual(400, Pedir("/cobro", "x", ("Idempotency-Key", "a"), ("Idempotency-Key", "a")).Estado, "PAG-019 dos");
        var clave = Guid.NewGuid().ToString();
        Pedir("/cobro", "x", ("Idempotency-Key", clave));
        Afirmar.Igual("true", Cabecera(Pedir("/cobro", "x", ("Idempotency-Key", $"\"{clave}\"")), "Idempotent-Replayed"), "PAG-019 comillas");
    }

    public static void Pag_020_021_repeticion_y_otra_huella()
    {
        var clave = Guid.NewGuid().ToString();
        var primera = Pedir("/cobro", "x", ("Idempotency-Key", clave));
        Afirmar.Igual(null, Cabecera(primera, "Idempotent-Replayed"), "PAG-020 primera");
        var otra = Pedir("/cobro", "x", ("Idempotency-Key", clave));
        Afirmar.Igual(Texto(primera), Texto(otra), "PAG-020");
        Afirmar.Igual("true", Cabecera(otra, "Idempotent-Replayed"), "PAG-020");
        Afirmar.Igual(422, Pedir("/cobro", "y", ("Idempotency-Key", clave)).Estado, "PAG-021");
        var huella = servidor.Responder(new Peticion("POST", "/cobro%3Fa", [("Idempotency-Key", clave)], "x"u8.ToArray())).GetAwaiter().GetResult();
        Afirmar.Verdad(huella.Estado != 200 || Cabecera(huella, "Idempotent-Replayed") is null, "PAG-021 sin ambigüedad");
    }

    public static async Task Pag_022_026_en_curso_una_vez()
    {
        var clave = Guid.NewGuid().ToString();
        var antes = cobros;
        var primera = servidor.Responder(new Peticion("POST", "/lento", [("Idempotency-Key", clave)]));
        await Task.Delay(50);
        Afirmar.Igual(409, Pedir("/lento", "", ("Idempotency-Key", clave)).Estado, "PAG-022");
        Afirmar.Igual(200, (await primera).Estado, "PAG-022");
        Afirmar.Igual(antes + 1, cobros, "PAG-022 una vez");
        var almacen = new AlmacenIdempotenteEnMemoria();
        Afirmar.Verdad(almacen.Reservar("k", "h") is Reserva.Hecha, "PAG-026");
        Afirmar.Verdad(almacen.Reservar("k", "h") is Reserva.Ocupada { Guardada.Estado: EstadoClave.EnCurso }, "PAG-026 atómica");
    }

    public static void Pag_023_identidad()
    {
        var clave = Guid.NewGuid().ToString();
        var antes = cobros;
        Pedir("/cobro", "x", ("Idempotency-Key", clave), ("Cookie", "pref=1"), ("Cookie", "sesion=a"));
        Pedir("/cobro", "x", ("Idempotency-Key", clave), ("Cookie", "pref=1"), ("Cookie", "sesion=b"));
        Pedir("/cobro", "x", ("Idempotency-Key", clave), ("Authorization", "Bearer c"));
        Afirmar.Igual(antes + 2, cobros, "PAG-023 sin sesiones la cookie no cuenta, Authorization sí");
    }

    public static void Pag_024_si_la_accion_empezo_la_clave_se_gasto()
    {
        foreach (var (cuerpo, estado) in new[] { ("falla", 500), ("devuelve503", 503), ("rechazo", 402), ("nan", 500), ("redirige", 302) })
        {
            var clave = Guid.NewGuid().ToString();
            var antes = corridas;
            var primera = Pedir("/cobro", cuerpo, ("Idempotency-Key", clave));
            var otra = Pedir("/cobro", cuerpo, ("Idempotency-Key", clave));
            Afirmar.Igual(estado, primera.Estado, $"PAG-024 PAG-031 {cuerpo}");
            Afirmar.Igual(estado, otra.Estado, $"PAG-024 PAG-031 {cuerpo} repetido");
            Afirmar.Igual(Texto(primera), Texto(otra), $"PAG-024 {cuerpo}");
            Afirmar.Igual(Cabecera(primera, "Location"), Cabecera(otra, "Location"), $"PAG-024 {cuerpo}");
            Afirmar.Igual("true", Cabecera(otra, "Idempotent-Replayed"), $"PAG-024 {cuerpo}");
            Afirmar.Igual(antes + 1, corridas, $"PAG-024 {cuerpo} corre una vez");
        }
    }

    public static void Pag_025_027_almacen_lleno()
    {
        var lleno = new Servidor().Post("/c", _ => "ok").Idempotente(new AlmacenIdempotenteEnMemoria(1));
        Afirmar.Igual(200, lleno.Responder(new Peticion("POST", "/c", [("Idempotency-Key", "a")])).GetAwaiter().GetResult().Estado, "PAG-027");
        var r = lleno.Responder(new Peticion("POST", "/c", [("Idempotency-Key", "b")])).GetAwaiter().GetResult();
        Afirmar.Igual(503, r.Estado, "PAG-027");
        Afirmar.Verdad(Cabecera(r, "Retry-After") is not null, "PAG-027 Retry-After");
        Afirmar.Igual("true", Cabecera(lleno.Responder(new Peticion("POST", "/c", [("Idempotency-Key", "a")])).GetAwaiter().GetResult(), "Idempotent-Replayed"), "PAG-025 sigue valiendo");
    }

    public static void Pag_030_033_no_guardado_y_sin_cookie()
    {
        var grande = Guid.NewGuid().ToString();
        Afirmar.Igual(200, Pedir("/cobro", "grande", ("Idempotency-Key", grande)).Estado, "PAG-030");
        Afirmar.Igual(409, Pedir("/cobro", "grande", ("Idempotency-Key", grande)).Estado, "PAG-030");
        var galleta = Guid.NewGuid().ToString();
        Afirmar.Igual("a=1", Cabecera(Pedir("/cobro", "galleta", ("Idempotency-Key", galleta)), "Set-Cookie"), "PAG-033");
        Afirmar.Igual(null, Cabecera(Pedir("/cobro", "galleta", ("Idempotency-Key", galleta)), "Set-Cookie"), "PAG-033");
    }

    public static void Pag_028_029_nada_sensible_en_el_log()
    {
        var cuerpo = "{\"falla\":\"tarjeta\"}";
        var r = Pedir("/aviso/x", cuerpo, ("Firma", Firma(cuerpo)));
        Afirmar.Verdad(!Texto(r).Contains(Secreto) && !Texto(r).Contains("tarjeta"), "PAG-028 PAG-029");
    }
}
