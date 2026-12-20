using System.Security.Cryptography;
using System.Text;
using Cero;

namespace Casos;

public static class PagosRevision
{
    const string Secreto = "un-secreto-de-prueba-largo";

    static Peticion Cobro(string clave, string cuerpo = "{}", string verbo = "POST", string camino = "/cobro", params (string, string)[] mas) =>
        new(verbo, camino, [("Idempotency-Key", clave), .. mas], Encoding.UTF8.GetBytes(cuerpo));

    static Peticion Aviso(string cuerpo, long t)
    {
        var firma = Convert.ToHexStringLower(HMACSHA256.HashData(Encoding.UTF8.GetBytes(Secreto), Encoding.UTF8.GetBytes(t + "." + cuerpo)));
        return new Peticion("POST", "/aviso", [("Firma", $"t={t},v1={firma}")], Encoding.UTF8.GetBytes(cuerpo));
    }

    static Servidor Corto(Servidor servidor) =>
        servidor.Espera(TimeSpan.FromMilliseconds(50)).PlazoCuerpo(TimeSpan.FromMilliseconds(50));

    public static async Task Pag_026_la_marca_no_vence_con_la_accion_corriendo()
    {
        var cobros = 0;
        var servidor = Corto(new Servidor()
            .Post("/cobro", async _ =>
            {
                Interlocked.Increment(ref cobros);
                await Task.Delay(400);
                return (object?)"cobrado";
            })
            .Idempotente());
        var primera = servidor.Responder(Cobro("k"));
        await Task.Delay(250);
        var reintento = await servidor.Responder(Cobro("k"));
        Afirmar.Igual(409, reintento.Estado, "PAG-026 el reintento con la acción corriendo");
        Afirmar.Igual(200, (await primera).Estado, "PAG-026");
        Afirmar.Igual(1, cobros, "PAG-026 un solo cobro");
    }

    public static async Task Pag_023_solo_cuenta_authorization_sin_sesiones()
    {
        var cobros = 0;
        var servidor = new Servidor().Post("/cobro", _ => Interlocked.Increment(ref cobros)).Idempotente();
        await servidor.Responder(Cobro("k", mas: [("Authorization", "Bearer t"), ("Cookie", "sesion=a; AWSALB=uno")]));
        var otra = await servidor.Responder(Cobro("k", mas: [("Authorization", "Bearer t"), ("Cookie", "AWSALB=dos; sesion=a")]));
        Afirmar.Igual("true", otra.Cabeceras.FirstOrDefault(c => c.Nombre == "Idempotent-Replayed").Valor, "PAG-023 otra cookie no es otra operación");
        await servidor.Responder(Cobro("k", mas: [("Authorization", "Bearer u")]));
        Afirmar.Igual(2, cobros, "PAG-023 otra Authorization sí lo es");
    }

    public static async Task Pag_032_un_patch_en_el_camino_de_un_aviso_es_idempotente()
    {
        var cobros = 0;
        var servidor = new Servidor().Aviso("/x", Secreto, _ => "aviso").Patch("/x", _ => Interlocked.Increment(ref cobros)).Idempotente();
        await servidor.Responder(Cobro("k", verbo: "PATCH", camino: "/x"));
        await servidor.Responder(Cobro("k", verbo: "PATCH", camino: "/x"));
        Afirmar.Igual(1, cobros, "PAG-032 solo la ruta del aviso se salta idempotente()");
        Afirmar.Igual(10L << 20, servidor.LimiteDe(servidor.Resolver(new Peticion("PATCH", "/x"))), "PAG-011 el tope del aviso es de su ruta");
    }

    public static async Task Pag_009_un_aviso_repetido_a_la_vez_corre_una_vez()
    {
        var avisos = 0;
        var servidor = new Servidor().Aviso("/aviso", Secreto, async _ =>
        {
            await Task.Yield();
            return (object?)Interlocked.Increment(ref avisos);
        });
        var t = DateTimeOffset.UtcNow.ToUnixTimeSeconds();
        for (var i = 0; i < 300; i++)
        {
            var cuerpo = $"{{\"id\":{i}}}";
            await Task.WhenAll(Enumerable.Range(0, 4).Select(_ => Task.Run(() => servidor.Responder(Aviso(cuerpo, t)))));
        }
        Afirmar.Igual(300, avisos, "PAG-009 cada aviso una sola vez");
    }

    public static async Task Pag_031_un_estado_imposible_se_repite_como_500()
    {
        var cobros = 0;
        var servidor = new Servidor().Post("/cobro", _ =>
        {
            Interlocked.Increment(ref cobros);
            throw new Rechazo(700, "estado imposible");
        }).Idempotente();
        Afirmar.Igual(500, (await servidor.Responder(Cobro("k"))).Estado, "PAG-031");
        Afirmar.Igual(500, (await servidor.Responder(Cobro("k"))).Estado, "PAG-031 el reintento");
        Afirmar.Igual(1, cobros, "PAG-031 un solo cobro");
    }

    public static async Task Pag_012_un_aviso_con_claves_repetidas_no_es_json()
    {
        var servidor = new Servidor().Aviso("/aviso", Secreto, _ => "ok");
        var cuerpo = "{\"id\":1,\"id\":2}";
        Afirmar.Igual(400, (await servidor.Responder(Aviso(cuerpo, DateTimeOffset.UtcNow.ToUnixTimeSeconds()))).Estado, "PAG-012");
    }

    public static void Pag_008_la_tolerancia_es_de_un_segundo_o_mas()
    {
        Afirmar.Lanza<ArgumentOutOfRangeException>(() => new Servidor().Aviso("/a", Secreto, _ => null, tolerancia: TimeSpan.FromMilliseconds(500)));
    }

    sealed class Prestado(Func<string, Exception?> falla, TimeSpan? concesion = null) : IAlmacenIdempotente
    {
        readonly AlmacenIdempotenteEnMemoria memoria = new();
        public int Renovaciones;

        public TimeSpan? Concesion => concesion;

        public Reserva Reservar(string clave, string huella) => falla("reservar") is { } e ? throw e : memoria.Reservar(clave, huella);

        public void Renovar(string clave, string ficha) => Interlocked.Increment(ref Renovaciones);

        public void Guardar(string clave, string ficha, Guardada guardada, TimeSpan retencion)
        {
            if (falla("guardar") is { } e)
                throw e;
            memoria.Guardar(clave, ficha, guardada, retencion);
        }
    }

    public static void Pag_026_guardar_solo_la_reserva_propia()
    {
        var almacen = new AlmacenIdempotenteEnMemoria();
        var ficha = ((Reserva.Hecha)almacen.Reservar("k", "h")).Ficha;
        almacen.Guardar("k", "otra", new Guardada("h", EstadoClave.Guardada, 200, [], []), TimeSpan.FromHours(1));
        Afirmar.Verdad(almacen.Reservar("k", "h") is Reserva.Ocupada { Guardada.Estado: EstadoClave.EnCurso }, "PAG-026 otra ficha no toca la reserva");
        almacen.Guardar("k", ficha, new Guardada("h", EstadoClave.Guardada, 201, [], []), TimeSpan.FromHours(1));
        Afirmar.Verdad(almacen.Reservar("k", "h") is Reserva.Ocupada { Guardada.Codigo: 201 }, "PAG-026 la propia sí");
    }

    public static async Task Pag_026_un_almacen_compartido_se_renueva_mientras_corre()
    {
        var almacen = new Prestado(_ => null, TimeSpan.FromMilliseconds(100));
        var servidor = new Servidor().Post("/cobro", async _ =>
        {
            await Task.Delay(400);
            return (object?)"ok";
        }).Idempotente(almacen);
        await servidor.Responder(Cobro("k"));
        var tras = almacen.Renovaciones;
        Afirmar.Verdad(tras >= 3, $"PAG-026 renovó {tras} veces");
        await Task.Delay(200);
        Afirmar.Igual(tras, almacen.Renovaciones, "PAG-026 deja de renovar al terminar");
    }

    public static async Task Pag_027_si_el_almacen_falla_antes_503_y_despues_la_respuesta_llega()
    {
        var cobros = 0;
        var antes = new Servidor().Post("/cobro", _ => Interlocked.Increment(ref cobros))
            .Idempotente(new Prestado(paso => paso == "reservar" ? new IOException("caído") : null));
        Afirmar.Igual(503, (await antes.Responder(Cobro("k"))).Estado, "PAG-027 antes de la acción");
        Afirmar.Igual(0, cobros, "PAG-027 sin acción");
        var despues = new Servidor().Post("/cobro", _ => Interlocked.Increment(ref cobros))
            .Idempotente(new Prestado(paso => paso == "guardar" ? new IOException("caído") : null));
        var r = await despues.Responder(Cobro("k"));
        Afirmar.Igual(200, r.Estado, "PAG-027 la respuesta de la acción llega");
        Afirmar.Igual("1", Encoding.UTF8.GetString(r.Cuerpo), "PAG-027");
    }

    public static void Pag_027_cien_mil_claves_y_las_cabeceras_cuentan()
    {
        var muchas = new AlmacenIdempotenteEnMemoria(maximoOctetos: long.MaxValue);
        for (var i = 0; i < 100_000; i++)
        {
            var ficha = ((Reserva.Hecha)muchas.Reservar($"k{i}", "h")).Ficha;
            muchas.Guardar($"k{i}", ficha, new Guardada("h", EstadoClave.Guardada, 200, [], []), TimeSpan.FromHours(1));
        }
        Afirmar.Verdad(muchas.Reservar("otra", "h") is Reserva.Llena, "PAG-027 100 000 claves");
        var justo = new AlmacenIdempotenteEnMemoria(maximoOctetos: (64 << 10) + 1000);
        var propia = ((Reserva.Hecha)justo.Reservar("a", "h")).Ficha;
        justo.Guardar("a", propia, new Guardada("h", EstadoClave.Guardada, 200, [("X", new string('x', 1500))], []), TimeSpan.FromHours(1));
        Afirmar.Verdad(justo.Reservar("b", "h") is Reserva.Llena, "PAG-027 las cabeceras guardadas ocupan");
    }

    public static async Task Pag_027_caben_cuatro_mil_cobros_a_la_vez()
    {
        var sigue = new TaskCompletionSource<object?>();
        var servidor = new Servidor().Post("/cobro", _ => sigue.Task).Idempotente();
        var cobros = Enumerable.Range(0, 5000).Select(i => servidor.Responder(Cobro($"k{i}"))).ToList();
        var corriendo = cobros.Count(c => !c.IsCompleted);
        sigue.SetResult("ok");
        var estados = (await Task.WhenAll(cobros)).CountBy(r => r.Estado).ToDictionary();
        Afirmar.Verdad(corriendo is >= 4000 and < 4096, $"PAG-027 {corriendo} a la vez en 256 MiB");
        Afirmar.Igual(corriendo, estados[200], "PAG-027");
        Afirmar.Igual(5000 - corriendo, estados[503], "PAG-027 el resto, 503 sin acción");
    }

    public static async Task Pag_030_se_guardan_hasta_64_kib_con_las_cabeceras()
    {
        const int tope = 64 << 10;
        var cobros = 0;
        var servidor = new Servidor().Post("/cobro", p =>
        {
            Interlocked.Increment(ref cobros);
            return new Respuesta(200, [("X", "123")], new byte[int.Parse(p.Texto())]).Con("Set-Cookie", "a=1");
        }).Idempotente();
        foreach (var (clave, octetos, estado) in new[] { ("cabe", tope - 4, 200), ("pasa", tope - 3, 409) })
        {
            Afirmar.Igual(octetos, (await servidor.Responder(Cobro(clave, octetos.ToString()))).Cuerpo.Length, "PAG-030 se entrega entera");
            Afirmar.Igual(estado, (await servidor.Responder(Cobro(clave, octetos.ToString()))).Estado, $"PAG-030 {clave}");
        }
        Afirmar.Igual(2, cobros, "PAG-030 cada acción una vez");
    }

    public static async Task Pag_023_lo_guardado_no_cambia_si_la_aplicacion_reutiliza_su_bufer()
    {
        var bufer = new byte[4];
        var servidor = new Servidor().Post("/cobro", p =>
        {
            p.Cuerpo.CopyTo(bufer, 0);
            return new Respuesta(200, [], bufer);
        }).Idempotente();
        await servidor.Responder(Cobro("ana1", "ana1"));
        await servidor.Responder(Cobro("luis", "luis"));
        var repetida = await servidor.Responder(Cobro("ana1", "ana1"));
        Afirmar.Igual("ana1", System.Text.Encoding.ASCII.GetString(repetida.Cuerpo), "PAG-023 la copia es de quien la pidió");
    }

    public static async Task Pag_010_la_purga_no_olvida_un_aviso_en_curso()
    {
        var sigue = new TaskCompletionSource<object?>();
        var aviso = new Aviso(Secreto, _ => sigue.Task, "Firma", TimeSpan.FromSeconds(300));
        var t = DateTimeOffset.UtcNow.ToUnixTimeSeconds();
        var primero = aviso.Atender(Aviso("{}", t));
        aviso.Purgar(t + 1000);
        var repetido = aviso.Atender(Aviso("{}", t));
        sigue.SetResult("ok");
        Afirmar.Igual(409, ((Respuesta)(await repetido)!).Estado, "PAG-009 PAG-010");
        Afirmar.Igual(200, ((Respuesta)(await primero)!).Estado, "PAG-009");
    }

    public static async Task Pag_013_un_2xx_que_no_se_puede_mandar_no_cuenta_como_visto()
    {
        foreach (var imposible in new object[] { Respuesta.Texto("ok").Con("X", "a\r\nb"), Respuesta.Texto("ok").Con("mala cabecera", "x"), Respuesta.Texto("ok", 2000), new { n = double.NaN } })
        {
            var corridas = 0;
            using var servidor = Banco.Nuevo(s => s.Aviso("/aviso", Secreto, _ => ++corridas == 1 ? imposible : "ok"));
            var aviso = Aviso("{}", DateTimeOffset.UtcNow.ToUnixTimeSeconds());
            var crudo = $"POST /aviso HTTP/1.1\r\nHost: x\r\nFirma: {aviso.Cabecera("firma")}\r\nContent-Length: 2\r\n\r\n{{}}";
            Afirmar.Igual(500, (await Cliente.Pedir(servidor.Puerto, crudo)).Estado, "PAG-013 el proveedor recibe un 500");
            Afirmar.Igual(200, (await Cliente.Pedir(servidor.Puerto, crudo)).Estado, "PAG-013 el reintento");
            Afirmar.Igual(2, corridas, "PAG-013 el reintento vuelve a ejecutar la acción");
        }
    }
}
