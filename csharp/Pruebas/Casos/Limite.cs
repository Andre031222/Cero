using Cero;

namespace Casos;

public static class Limite
{
    static string? Cabecera(Respuesta r, string nombre) =>
        r.Cabeceras.FirstOrDefault(c => c.Nombre.Equals(nombre, StringComparison.OrdinalIgnoreCase)).Valor;

    static Servidor ConLimite(int cupo, TimeSpan ventana, Action contar) =>
        new Servidor()
            .Limite(cupo, ventana)
            .Get("/", p => { contar(); p.Sesion().Poner("visto", "1"); return "ok"; })
            .Get("/otra/{x}", p => { contar(); p.Sesion().Poner("visto", "1"); return "ok"; });

    static Task<Respuesta> Pedir(Servidor s, string verbo, string destino, string cliente) =>
        s.Responder(new Peticion(verbo, destino) { Cliente = cliente });

    public static async Task Seg_021_anuncia_el_limite_y_lo_que_queda()
    {
        var atendidas = 0;
        var s = ConLimite(3, TimeSpan.FromSeconds(30), () => atendidas++);
        foreach (var queda in new[] { "2", "1", "0" })
        {
            var r = await Pedir(s, "GET", "/", "10.0.0.1");
            Afirmar.Igual(200, r.Estado, "estado");
            Afirmar.Igual("3", Cabecera(r, "X-RateLimit-Limit"), "límite");
            Afirmar.Igual(queda, Cabecera(r, "X-RateLimit-Remaining"), "restante");
        }
        Afirmar.Igual(3, atendidas, "atendidas");
    }

    public static async Task Seg_020_al_alcanzar_el_limite_429_con_retry_after()
    {
        var atendidas = 0;
        var s = ConLimite(3, TimeSpan.FromSeconds(30), () => atendidas++);
        for (var i = 0; i < 3; i++)
            Afirmar.Igual(200, (await Pedir(s, "GET", "/", "10.0.0.1")).Estado, "cupo");
        var r = await Pedir(s, "GET", "/", "10.0.0.1");
        Afirmar.Igual(429, r.Estado, "SEG-020 estado");
        Afirmar.Igual(3, atendidas, "no corre al pasarse");
        Afirmar.Igual("0", Cabecera(r, "X-RateLimit-Remaining"), "restante");
        Afirmar.Verdad(Cabecera(r, "Set-Cookie") is null, "sin Set-Cookie en 429");
        Afirmar.Verdad(int.TryParse(Cabecera(r, "Retry-After"), out var espera) && espera is >= 1 and <= 30, "Retry-After válido");
    }

    public static async Task Seg_022_cambiar_de_ruta_no_da_cupo_nuevo()
    {
        var atendidas = 0;
        var s = ConLimite(3, TimeSpan.FromSeconds(30), () => atendidas++);
        for (var i = 0; i < 3; i++)
            Afirmar.Igual(200, (await Pedir(s, "GET", "/", "10.0.0.1")).Estado, "cupo");
        foreach (var (verbo, destino) in new[] { ("GET", "/otra/1"), ("GET", "/otra/2"), ("GET", "/nada"), ("GET", "/OTRA"), ("GET", "//"), ("OPTIONS", "*") })
        {
            var r = await Pedir(s, verbo, destino, "10.0.0.1");
            Afirmar.Igual(429, r.Estado, $"{verbo} {destino}");
            Afirmar.Verdad(Cabecera(r, "Set-Cookie") is null, "sin Set-Cookie");
        }
        Afirmar.Igual(200, (await Pedir(s, "GET", "/", "10.0.0.2")).Estado, "otro cliente");
    }

    public static async Task Seg_022_otra_conexion_del_mismo_cliente_no_da_cupo_nuevo()
    {
        var atendidas = 0;
        using var s = ConLimite(3, TimeSpan.FromSeconds(30), () => atendidas++);
        s.Arrancar();
        var esperados = new[] { 200, 200, 200, 429, 429 };
        for (var i = 0; i < esperados.Length; i++)
        {
            var visto = await Cliente.Get(s.Puerto, $"/otra/{i}");
            Afirmar.Igual(esperados[i], visto.Estado, $"petición {i}");
        }
    }

    public static async Task Seg_022_las_claves_no_crecen_con_las_rutas()
    {
        var atendidas = 0;
        var s = ConLimite(3, TimeSpan.FromSeconds(30), () => atendidas++);
        for (var i = 0; i < 200; i++)
            await Pedir(s, "GET", $"/otra/{i}", "10.0.0.1");
        Afirmar.Igual(1, s.limitador!.Claves(), "claves");
    }

    public static void Los_clientes_vencidos_se_barren()
    {
        long reloj = 1000;
        var l = new Limitador(3, TimeSpan.FromSeconds(10), 1000, () => reloj);
        for (var i = 0; i < 100; i++)
            l.Pedir($"10.0.{i}.1");
        reloj += 11_000;
        l.Pedir("10.9.9.9");
        Afirmar.Igual(1, l.Claves(), "claves tras vencer");
    }

    public static async Task Un_bloque_ipv6_es_un_solo_cliente()
    {
        var atendidas = 0;
        var s = ConLimite(3, TimeSpan.FromSeconds(30), () => atendidas++);
        for (var i = 0; i < 3; i++)
            Afirmar.Igual(200, (await Pedir(s, "GET", "/", $"2001:db8:1:2::{i + 1}")).Estado, "mismo /64");
        Afirmar.Igual(429, (await Pedir(s, "GET", "/", "2001:db8:1:2:ffff:ffff:ffff:ffff")).Estado, "bloque agotado");
        Afirmar.Igual(200, (await Pedir(s, "GET", "/", "2001:db8:1:3::1")).Estado, "otro /64");
    }

    public static async Task Ipv4_dentro_de_ipv6_es_la_misma_direccion()
    {
        var atendidas = 0;
        var s = ConLimite(3, TimeSpan.FromSeconds(30), () => atendidas++);
        for (var i = 0; i < 3; i++)
            await Pedir(s, "GET", "/", "10.0.0.1");
        Afirmar.Igual(429, (await Pedir(s, "GET", "/", "::ffff:10.0.0.1")).Estado, "ipv4 mapeada");
    }

    public static void La_tabla_tiene_tope_y_echa_a_la_mas_vieja()
    {
        var l = new Limitador(1, TimeSpan.FromSeconds(30), 3);
        for (var i = 0; i < 10; i++)
            l.Pedir($"10.0.0.{i}");
        Afirmar.Igual(3, l.Claves(), "tope");
        Afirmar.Verdad(!l.Pedir("10.0.0.9").Admitida, "la reciente sigue agotada");
        Afirmar.Verdad(l.Pedir("10.0.0.0").Admitida, "la vieja salió y vuelve con cupo");
    }

    public static async Task Pasada_la_ventana_vuelve_el_cupo()
    {
        long reloj = 1000;
        var atendidas = 0;
        var s = ConLimite(1, TimeSpan.FromSeconds(10), () => atendidas++);
        s.limitador = new Limitador(1, TimeSpan.FromSeconds(10), 1000, () => reloj);
        Afirmar.Igual(200, (await Pedir(s, "GET", "/", "10.0.0.1")).Estado, "primera");
        Afirmar.Igual(429, (await Pedir(s, "GET", "/", "10.0.0.1")).Estado, "segunda");
        reloj += 11_000;
        Afirmar.Igual(200, (await Pedir(s, "GET", "/", "10.0.0.1")).Estado, "tras la ventana");
    }

    public static void Limite_invalido_lanza()
    {
        Afirmar.Lanza<ArgumentOutOfRangeException>(() => new Servidor().Limite(0, TimeSpan.FromSeconds(1)));
        Afirmar.Lanza<ArgumentOutOfRangeException>(() => new Servidor().Limite(-1, TimeSpan.FromSeconds(1)));
        Afirmar.Lanza<ArgumentOutOfRangeException>(() => new Servidor().Limite(1, TimeSpan.Zero));
        Afirmar.Lanza<ArgumentOutOfRangeException>(() => new Servidor().Limite(1, TimeSpan.FromSeconds(-1)));
    }

    public static void No_pisa_cabeceras_existentes()
    {
        var original = new Respuesta(200, [("x-ratelimit-remaining", "propia")], []);
        var r = Limitador.ConCabeceras(original, [("X-RateLimit-Limit", "5"), ("X-RateLimit-Remaining", "4")]);
        Afirmar.Igual(1, original.Cabeceras.Count, "no muta la original");
        Afirmar.Igual("propia", Cabecera(r, "X-RateLimit-Remaining"), "conserva la existente");
        Afirmar.Igual("5", Cabecera(r, "X-RateLimit-Limit"), "añade la que falta");
    }

    public static async Task Limite_al_azar_contra_un_modelo()
    {
        const int semilla = 20261219;
        var azar = new Random(semilla);
        const long ventana = 10_000;
        const int cupo = 3;
        long reloj = 1000;
        var atendidas = 0;
        var s = ConLimite(cupo, TimeSpan.FromMilliseconds(ventana), () => atendidas++);
        s.limitador = new Limitador(cupo, TimeSpan.FromMilliseconds(ventana), 1000, () => reloj);

        string[] clientes =
        [
            "10.0.0.1", "::ffff:10.0.0.1", "10.0.0.2",
            "2001:db8:1:2::1", "2001:db8:1:2::ffff", "2001:db8:1:3::1",
            "no-es-ip",
        ];
        var grupo = new Dictionary<string, string>
        {
            ["10.0.0.1"] = "a",
            ["::ffff:10.0.0.1"] = "a",
            ["10.0.0.2"] = "b",
            ["2001:db8:1:2::1"] = "c",
            ["2001:db8:1:2::ffff"] = "c",
            ["2001:db8:1:3::1"] = "d",
            ["no-es-ip"] = "e",
        };
        var modelo = new Dictionary<string, (int Usadas, long Desde)>();
        string[] caminos = ["/", "/otra/1", "/otra/2", "/nada", "//"];
        var aceptadas = 0;

        for (var paso = 0; paso < 20_000; paso++)
        {
            if (azar.Next(4) == 0)
            {
                reloj += azar.Next((int)(ventana / 2));
                continue;
            }
            var cliente = clientes[azar.Next(clientes.Length)];
            var camino = caminos[azar.Next(caminos.Length)];
            var r = await Pedir(s, "GET", camino, cliente);

            var g = grupo[cliente];
            if (!modelo.TryGetValue(g, out var e) || reloj - e.Desde > ventana)
                e = (0, reloj);
            e = (e.Usadas + 1, e.Desde);
            modelo[g] = e;

            var esperado = camino switch { "/nada" => 404, "//" => 400, _ => 200 };
            if (e.Usadas > cupo)
                esperado = 429;
            else if (esperado == 200)
                aceptadas++;

            Afirmar.Igual(esperado, r.Estado, $"semilla={semilla} paso={paso} cliente={cliente} camino={camino}");
            var queda = Math.Max(cupo - e.Usadas, 0).ToString();
            Afirmar.Igual(queda, Cabecera(r, "X-RateLimit-Remaining"), $"semilla={semilla} paso={paso} remaining");
            if (e.Usadas > cupo)
            {
                var espera = Math.Max((long)Math.Ceiling((e.Desde + ventana - reloj) / 1000.0), 1).ToString();
                Afirmar.Igual(espera, Cabecera(r, "Retry-After"), $"semilla={semilla} paso={paso} retry");
            }
        }
        Afirmar.Igual(aceptadas, atendidas, "atendidas igual a 200");
    }
}
