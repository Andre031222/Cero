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

    public static async Task Pag_026_quien_termina_tarde_no_toca_otra_reserva()
    {
        var cobros = 0;
        var servidor = Corto(new Servidor()
            .Post("/cobro", async _ =>
            {
                var n = Interlocked.Increment(ref cobros);
                await Task.Delay(n == 1 ? 300 : 500);
                return n == 1 ? throw new InvalidOperationException("pasarela caída") : (object?)"cobrado";
            })
            .Idempotente());
        var a = servidor.Responder(Cobro("k"));
        await Task.Delay(200);
        var b = servidor.Responder(Cobro("k"));
        await a;
        var c = await servidor.Responder(Cobro("k"));
        Afirmar.Igual(500, (await a).Estado, "PAG-026");
        Afirmar.Verdad((await b).Estado == 409 || c.Estado == 409, "PAG-026 nunca dos acciones a la vez");
        Afirmar.Verdad(cobros <= 2, $"PAG-026 cobros {cobros}");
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

    public static async Task Pag_031_un_estado_imposible_deja_la_clave_usada()
    {
        var cobros = 0;
        var servidor = new Servidor().Post("/cobro", _ =>
        {
            Interlocked.Increment(ref cobros);
            throw new Rechazo(700, "estado imposible");
        }).Idempotente();
        Afirmar.Igual(500, (await servidor.Responder(Cobro("k"))).Estado, "PAG-031");
        Afirmar.Igual(409, (await servidor.Responder(Cobro("k"))).Estado, "PAG-031 el reintento");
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

        public void Liberar(string clave, string ficha) => memoria.Liberar(clave, ficha);
    }

    public static void Pag_026_guardar_o_liberar_solo_la_reserva_propia()
    {
        var almacen = new AlmacenIdempotenteEnMemoria();
        var ficha = ((Reserva.Hecha)almacen.Reservar("k", "h")).Ficha;
        almacen.Liberar("k", "otra");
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
        var justo = new AlmacenIdempotenteEnMemoria(maximoOctetos: (1 << 20) + 1000);
        var propia = ((Reserva.Hecha)justo.Reservar("a", "h")).Ficha;
        justo.Guardar("a", propia, new Guardada("h", EstadoClave.Guardada, 200, [("X", new string('x', 1500))], []), TimeSpan.FromHours(1));
        Afirmar.Verdad(justo.Reservar("b", "h") is Reserva.Llena, "PAG-027 las cabeceras guardadas ocupan");
    }

    public static void Pag_027_cada_clave_en_curso_aparta_un_mebiocteto_de_256()
    {
        var almacen = new AlmacenIdempotenteEnMemoria();
        var caben = Enumerable.Range(0, 1000).TakeWhile(i => almacen.Reservar($"k{i}", "h") is Reserva.Hecha).Count();
        Afirmar.Igual(255, caben, "PAG-027 255 en curso y sus claves llenan 256 MiB");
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
}
