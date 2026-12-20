using System.Text;
using Cero;

namespace Casos;

public static class Sesiones
{
    const string Galleta = "cero_sid=";

    sealed class Navegador(Servidor servidor, string? galleta = null)
    {
        public string? Id { get; private set; } = galleta;
        public string? Token { get; set; }
        public Servidor Servidor { get; set; } = servidor;

        public async Task<Respuesta> Pedir(string verbo, string destino)
        {
            List<(string, string)> cabeceras = [];
            if (Id is not null)
                cabeceras.Add(("Cookie", $"otra=1; {Galleta}{Id}"));
            if (Token is not null)
                cabeceras.Add(("X-CSRF-Token", Token));
            var respuesta = await Servidor.Responder(new Peticion(verbo, destino, cabeceras));
            if (Puesta(respuesta) is { } nueva)
                Id = nueva[Galleta.Length..].Split(';')[0];
            return respuesta;
        }

        public async Task<string> Leer(string clave) => Texto(await Pedir("GET", "/leer/" + clave));
    }

    static string Texto(Respuesta r) => Encoding.UTF8.GetString(r.Cuerpo);

    static string? Puesta(Respuesta r) => r.Cabeceras.Where(c => c.Nombre == "Set-Cookie").Select(c => c.Valor).SingleOrDefault();

    static Servidor Nuevo() => new Servidor()
        .Get("/leer/{k}", p => p.Sesion().Leer(p.Variable("k")!) ?? "")
        .Post("/poner/{k}/{v}", p => { p.Sesion().Poner(p.Variable("k")!, p.Variable("v")!); return "ok"; })
        .Post("/quitar/{k}", p => { p.Sesion().Quitar(p.Variable("k")!); return "ok"; })
        .Post("/rotar", p => { p.Sesion().Rotar(); return "ok"; })
        .Post("/salir", p => { p.Sesion().Invalidar(); return "ok"; })
        .Post("/falla/{v}", p => { p.Sesion().Poner("a", p.Variable("v")!); p.Sesion().Rotar(); throw new InvalidOperationException("después de escribir"); });

    public static async Task Ses_001_sin_cookie_no_se_recupera_nada()
    {
        var servidor = Nuevo();
        await new Navegador(servidor).Pedir("POST", "/poner/a/1");
        foreach (var galleta in new[] { null, "inventada", new string('a', 64), new string('A', 64) })
            Afirmar.Igual("", await new Navegador(servidor, galleta).Leer("a"), $"SES-001 con {galleta}");
    }

    public static void Ses_002_ses_003_identificador_largo_aleatorio_y_distinto()
    {
        var vistos = new HashSet<string>();
        for (var i = 0; i < 10_000; i++)
        {
            var id = Sesion.Identificador();
            Afirmar.Verdad(id.Length == 64 && id.All(char.IsAsciiHexDigitLower) && vistos.Add(id), $"SES-002, SES-003: {id}");
        }
    }

    public static async Task Ses_004_ses_006_invalidada_no_se_lee_ni_se_escribe_ni_se_rota()
    {
        foreach (var (nombre, usar) in new (string, Action<Sesion>)[] { ("leer", s => s.Leer("a")), ("poner", s => s.Poner("a", "2")), ("rotar", s => s.Rotar()) })
        {
            var ana = new Navegador(Nuevo().Post("/mal", p => { p.Sesion().Invalidar(); usar(p.Sesion()); return "no debería"; }));
            await ana.Pedir("POST", "/poner/a/1");
            Afirmar.Igual(500, (await ana.Pedir("POST", "/mal")).Estado, $"SES-004, SES-006: {nombre} tras invalidar");
            Afirmar.Igual("", await ana.Leer("a"), "SES-004: ya no existe");
        }
    }

    public static async Task Ses_004_otra_vista_no_resucita_la_invalidada()
    {
        Navegador? ana = null;
        ana = new Navegador(Nuevo().Post("/lenta", async p =>
        {
            p.Sesion().Poner("a", "2");
            await new Navegador(ana!.Servidor, ana.Id).Pedir("POST", "/salir");
            return "ok";
        }));
        await ana.Pedir("POST", "/poner/a/1");
        await ana.Pedir("POST", "/lenta");
        Afirmar.Igual("", await ana.Leer("a"), "SES-004: la que terminó tarde no la resucita");
    }

    public static async Task Ses_005_rotar_cambia_el_id_y_conserva_los_datos()
    {
        var ana = new Navegador(Nuevo());
        await ana.Pedir("POST", "/poner/a/1");
        var vieja = ana.Id;
        Afirmar.Verdad(Puesta(await ana.Pedir("POST", "/rotar")) is not null && ana.Id != vieja, "SES-005: rotar reemite la cookie");
        var r = await ana.Pedir("GET", "/leer/a");
        Afirmar.Igual("1", Texto(r) + Puesta(r), "SES-005: los datos siguen y la cookie sale una vez");
        Afirmar.Igual("", await new Navegador(ana.Servidor, vieja).Leer("a"), "SES-005: el viejo ya no vale");
    }

    public static async Task Ses_007_peticiones_a_la_vez_no_se_pisan()
    {
        var ana = new Navegador(Nuevo());
        await ana.Pedir("POST", "/poner/a/1");
        await Parallel.ForAsync(0, 500, async (i, _) => await new Navegador(ana.Servidor, ana.Id).Pedir("POST", $"/poner/k{i}/{i}"));
        for (var i = 0; i < 500; i++)
            Afirmar.Igual($"{i}", await ana.Leer($"k{i}"), "SES-007: escritura perdida");
    }

    public static async Task Ses_008_ses_009_la_cookie_sale_una_vez_y_con_sus_banderas()
    {
        var ana = new Navegador(Nuevo().Post("/propia", p => { p.Sesion().Rotar(); return Respuesta.Texto("ok").Con("Set-Cookie", "tema=oscuro"); }));
        Afirmar.Igual(null, Puesta(await ana.Pedir("GET", "/leer/a")), "leer no abre sesión");
        var puesta = Puesta(await ana.Pedir("POST", "/poner/a/1"));
        Afirmar.Igual($"{Galleta}{ana.Id}; Path=/; HttpOnly; SameSite=Lax", puesta, "SES-009");
        Afirmar.Igual(null, Puesta(await ana.Pedir("POST", "/poner/a/2")), "SES-008: no se reemite");
        var segura = await ana.Servidor.Responder(new Peticion("POST", "/poner/a/1") { Segura = true });
        Afirmar.Verdad(Puesta(segura)!.EndsWith("; Secure"), "SES-009: Secure en una conexión segura");
        var dos = await ana.Servidor.Responder(new Peticion("POST", "/propia", [("Cookie", Galleta + ana.Id)]));
        Afirmar.Igual(2, dos.Cabeceras.Count(c => c.Nombre == "Set-Cookie"), "la cookie de la aplicación no se pierde");
    }

    public static async Task Ses_010_la_cookie_viaja_por_el_socket_y_vuelve()
    {
        using var servidor = Nuevo();
        servidor.Arrancar();
        var visto = await Cliente.Pedir(servidor.Puerto, "POST /poner/a/1 HTTP/1.1\r\nHost: x\r\nContent-Length: 0\r\n\r\n");
        var galleta = visto.Cabecera("set-cookie")!.Split(';')[0];
        visto = await Cliente.Pedir(servidor.Puerto, $"GET /leer/a HTTP/1.1\r\nHost: x\r\nCookie: {galleta}\r\n\r\n");
        Afirmar.Igual("1", visto.Texto, "SES-010");
    }

    public static async Task Ses_012_un_almacen_compartido_vale_en_dos_instancias()
    {
        var almacen = new SesionesEnMemoria();
        var ana = new Navegador(Nuevo().Sesiones(almacen));
        await ana.Pedir("POST", "/poner/a/1");
        ana.Servidor = Nuevo().Sesiones(almacen);
        Afirmar.Igual("1", await ana.Leer("a"), "SES-012");
    }

    public static async Task El_almacen_olvida_lo_inactivo_y_tiene_tope()
    {
        var almacen = new SesionesEnMemoria(TimeSpan.FromMilliseconds(400), 2);
        Dictionary<string, string> datos = new() { ["a"] = "1" };
        almacen.Crear("1", datos);
        almacen.Crear("2", datos);
        almacen.Abrir("1");
        almacen.Crear("3", datos);
        Afirmar.Verdad(almacen.Abrir("1") is not null && almacen.Abrir("2") is null && almacen.Cuantas == 2, "sale la que lleva más sin usarse");
        await Task.Delay(600);
        almacen.Crear("4", datos);
        Afirmar.Igual(1, almacen.Cuantas, "lo inactivo se suelta");
    }

    public static async Task Ses_al_azar_contra_un_modelo()
    {
        var azar = new Random(7);
        var servidor = Nuevo();
        var ellas = Enumerable.Range(0, 5).Select(_ => new Navegador(servidor)).ToArray();
        var modelo = ellas.Select(_ => new Dictionary<string, string>()).ToArray();
        List<string> viejas = [];
        var errores = Console.Error;
        Console.SetError(TextWriter.Null);
        try
        {
            for (var paso = 0; paso < 50_000; paso++)
            {
                var i = azar.Next(ellas.Length);
                var (ella, suyo, clave) = (ellas[i], modelo[i], ((char)('a' + azar.Next(4))).ToString());
                var antes = ella.Id;
                switch (azar.Next(8))
                {
                    case 0 or 1:
                        await ella.Pedir("POST", $"/poner/{clave}/{paso}");
                        suyo[clave] = $"{paso}";
                        break;
                    case 2:
                        await ella.Pedir("POST", "/quitar/" + clave);
                        suyo.Remove(clave);
                        break;
                    case 3:
                        await ella.Pedir("POST", "/rotar");
                        break;
                    case 4 when paso % 5 == 0:
                        Afirmar.Igual(500, (await ella.Pedir("POST", $"/falla/{paso}")).Estado, "la acción falla");
                        Afirmar.Igual(antes, ella.Id, "un 5xx no cambia la cookie");
                        break;
                    case 5 when azar.Next(10) == 0 && antes is not null:
                        await ella.Pedir("POST", "/salir");
                        suyo.Clear();
                        viejas.Add(antes);
                        break;
                    case 6 when viejas.Count > 0:
                        Afirmar.Igual("", await new Navegador(servidor, viejas[azar.Next(viejas.Count)]).Leer(clave), "una cookie vieja no recupera nada");
                        break;
                }
                if (antes is not null && antes != ella.Id)
                    viejas.Add(antes);
                foreach (var k in "abcd")
                    Afirmar.Igual(suyo.GetValueOrDefault($"{k}", ""), await ella.Leer($"{k}"), $"paso {paso}, persona {i}, clave {k}");
            }
        }
        finally
        {
            Console.SetError(errores);
        }
    }

    static Servidor ConGuardia(Action escribir)
    {
        object? Escribir(Peticion _) { escribir(); return "hecho"; }
        return new Servidor().Csrf("/api/publico/")
            .Get("/token", p => p.TokenCsrf())
            .Post("/escribir", Escribir).Put("/escribir", Escribir).Patch("/escribir", Escribir).Delete("/escribir", Escribir)
            .Post("/api/publico", Escribir).Post("/api/publico/{x}", Escribir).Post("/api/publicoSECRETO", Escribir)
            .Post("/rotar", p => { p.Sesion().Rotar(); return "ok"; });
    }

    public static async Task Seg_015_seg_016_seg_018_solo_escribe_quien_trae_su_token()
    {
        var veces = 0;
        var servidor = ConGuardia(() => veces++);
        var (ana, eva) = (new Navegador(servidor), new Navegador(servidor));
        var deAna = Texto(await ana.Pedir("GET", "/token"));
        var deEva = Texto(await eva.Pedir("GET", "/token"));
        foreach (var verbo in new[] { "POST", "PUT", "PATCH", "DELETE" })
        {
            foreach (var malo in new[] { null, "", "x", deEva, deAna[..63], deAna + "0", deAna.ToUpperInvariant() })
            {
                ana.Token = malo;
                Afirmar.Igual(403, (await ana.Pedir(verbo, "/escribir")).Estado, $"SEG-016 {verbo} con {malo}");
            }
            Afirmar.Igual(0, veces, "SEG-016: la acción no corre");
            ana.Token = deAna;
            Afirmar.Igual(200, (await ana.Pedir(verbo, "/escribir")).Estado, $"SEG-018 {verbo}");
            veces = 0;
        }
        Afirmar.Igual(403, (await new Navegador(servidor) { Token = deAna }.Pedir("POST", "/escribir")).Estado, "SEG-018: el token sin su sesión no vale");
        Afirmar.Igual(404, (await ana.Pedir("POST", "/no-hay")).Estado, "el CSRF no tapa el 404");
        await ana.Pedir("POST", "/rotar");
        Afirmar.Igual(403, (await ana.Pedir("POST", "/escribir")).Estado, "rotar descarta el token viejo");
    }

    public static async Task Seg_017_el_token_abre_la_sesion_que_lo_ata()
    {
        var ana = new Navegador(ConGuardia(() => { }));
        var r = await ana.Pedir("GET", "/token");
        Afirmar.Verdad(Puesta(r) is not null && r.Cuerpo.Length >= 40, "SEG-017");
        Afirmar.Igual(Texto(r), Texto(await ana.Pedir("GET", "/token")), "SEG-017: dura lo que la sesión");
    }

    public static async Task Seg_018_el_token_puede_venir_en_el_formulario()
    {
        var ana = new Navegador(ConGuardia(() => { }));
        var token = Texto(await ana.Pedir("GET", "/token"));
        foreach (var (cuerpo, estado) in new[] { ("a=1&_csrf=" + token, 200), ("_csrf=x", 403), ($"_csrf={token}&_csrf={token}", 403) })
        {
            var p = new Peticion("POST", "/escribir", [("Cookie", Galleta + ana.Id), ("Content-Type", "application/x-www-form-urlencoded; charset=utf-8")], Encoding.UTF8.GetBytes(cuerpo));
            Afirmar.Igual(estado, (await ana.Servidor.Responder(p)).Estado, "SEG-018 " + cuerpo);
        }
    }

    public static async Task Seg_019_la_exencion_casa_por_segmento_completo()
    {
        var ana = new Navegador(ConGuardia(() => { }));
        Afirmar.Igual(200, (await ana.Pedir("POST", "/api/publico")).Estado, "SEG-019: la exenta");
        Afirmar.Igual(200, (await ana.Pedir("POST", "/api/publico/x")).Estado, "SEG-019: lo que cuelga de ella");
        Afirmar.Igual(403, (await ana.Pedir("POST", "/api/publicoSECRETO")).Estado, "SEG-019: por prefijo pelado no");
        Afirmar.Lanza<ArgumentException>(() => new Servidor().Csrf("/"));
    }

    public static async Task El_medio_envuelve_toda_peticion_y_su_fallo_es_un_500()
    {
        var ana = new Navegador(new Servidor().Get("/a", _ => "a").Usar(async (p, siguiente) =>
            p.Camino == "/falla" ? throw new InvalidOperationException("medio") : (await siguiente()).Con("X-Medio", "1")));
        foreach (var (camino, estado) in new[] { ("/a", 200), ("/b", 404), ("/falla", 500) })
        {
            var r = await ana.Pedir("GET", camino);
            Afirmar.Igual(estado, r.Estado, camino);
            Afirmar.Igual(estado != 500, r.Cabeceras.Any(c => c.Nombre == "X-Medio"), camino + ": el medio también ve el 404");
        }
    }
}
