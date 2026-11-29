using System.Diagnostics;
using Cero.Http;

namespace Casos;

public static class Plazos
{
    static readonly TimeSpan Corto = TimeSpan.FromMilliseconds(400);

    public static async Task Http_024_conexion_ociosa_se_cierra()
    {
        using var banco = Banco.Nuevo(s => s.Inactividad(Corto));
        using var cliente = await Cliente.Abrir(banco.Puerto);
        await cliente.Mandar("GET / HTTP/1.1\r\nHost: x\r\n\r\n");
        await cliente.Respuesta();
        await Task.Delay(Corto / 2);
        await cliente.Mandar("GET / HTTP/1.1\r\nHost: x\r\n\r\n");
        Afirmar.Igual(200, (await cliente.Respuesta()).Estado, "a media inactividad todavía se atiende:");
        var reloj = Stopwatch.StartNew();
        Afirmar.Verdad(await cliente.Cerrada(TimeSpan.FromSeconds(3)), "la conexión ociosa se cierra");
        Afirmar.Verdad(reloj.Elapsed >= Corto * 0.75, $"no antes de tiempo: {reloj.Elapsed.TotalMilliseconds:0} ms");
    }

    public static async Task Http_024_conexion_que_no_habla_se_cierra()
    {
        using var banco = Banco.Nuevo(s => s.Inactividad(Corto).PlazoCabecera(Corto));
        using var cliente = await Cliente.Abrir(banco.Puerto);
        Afirmar.Verdad(await cliente.Cerrada(TimeSpan.FromSeconds(3)), "una conexión que nunca habla se cierra");
    }

    public static async Task Cabecera_lenta_recibe_408()
    {
        using var banco = Banco.Nuevo(s => s.PlazoCabecera(Corto));
        using var cliente = await Cliente.Abrir(banco.Puerto);
        await cliente.Mandar("GET / HTTP/1.1\r\nHost: x\r\n");
        Afirmar.Igual(408, (await cliente.Respuesta()).Estado);
    }

    public static async Task Acciones_que_bloquean_no_retrasan_los_plazos()
    {
        using var banco = Banco.Nuevo(s => s.PlazoCabecera(Corto).Get("/bloquea", _ =>
        {
            Thread.Sleep(3000);
            return "tarde";
        }));
        var bloqueadas = Enumerable.Range(0, 64).Select(_ => Cliente.Get(banco.Puerto, "/bloquea")).ToList();
        await Task.Delay(300);
        using var lento = await Cliente.Abrir(banco.Puerto);
        await lento.Mandar("GET / HTTP/1.1\r\n");
        var reloj = Stopwatch.StartNew();
        Afirmar.Igual(408, (await lento.Respuesta()).Estado);
        var tardo = reloj.Elapsed;
        await Task.WhenAll(bloqueadas);
        Afirmar.Verdad(tardo < Corto * 2.5, $"el 408 llega a tiempo con 64 acciones bloqueadas: {tardo.TotalMilliseconds:0} ms");
    }

    public static async Task Cuerpo_lento_recibe_408()
    {
        using var banco = Banco.Nuevo(s => s.PlazoCuerpo(Corto));
        using var cliente = await Cliente.Abrir(banco.Puerto);
        await cliente.Mandar("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 10\r\n\r\nabc");
        Afirmar.Igual(408, (await cliente.Respuesta()).Estado);
    }

    public static void Http_025_plazos_y_topes_a_cero_o_negativos_no_arrancan()
    {
        var malos = new[] { TimeSpan.Zero, TimeSpan.FromMilliseconds(-1) };
        foreach (var malo in malos)
        {
            Afirmar.Lanza<ArgumentOutOfRangeException>(() => Servidor.Vacio().Espera(malo));
            Afirmar.Lanza<ArgumentOutOfRangeException>(() => Servidor.Vacio().Inactividad(malo));
            Afirmar.Lanza<ArgumentOutOfRangeException>(() => Servidor.Vacio().PlazoCabecera(malo));
            Afirmar.Lanza<ArgumentOutOfRangeException>(() => Servidor.Vacio().PlazoCuerpo(malo));
        }
        foreach (var malo in new[] { 0, -1 })
        {
            Afirmar.Lanza<ArgumentOutOfRangeException>(() => Servidor.Vacio().LimiteCuerpo(malo));
            Afirmar.Lanza<ArgumentOutOfRangeException>(() => Servidor.Vacio().MaximoConexiones(malo));
        }
    }

    public static async Task Http_026_content_length_de_mas_recibe_413_sin_esperar_el_cuerpo()
    {
        using var banco = Banco.Nuevo();
        var visto = await Cliente.Pedir(banco.Puerto, $"POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: {11 << 20}\r\n\r\n");
        Afirmar.Igual(413, visto.Estado, "11 MiB con el tope por defecto:");
    }

    public static async Task Http_026_el_tope_configurado_es_el_que_vale()
    {
        using var banco = Banco.Nuevo(s => s.LimiteCuerpo(1000));
        var justo = await Cliente.Pedir(banco.Puerto, $"POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 1000\r\n\r\n{new string('a', 1000)}");
        Afirmar.Igual(200, justo.Estado, "en el tope:");
        var demas = await Cliente.Pedir(banco.Puerto, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 1001\r\n\r\n");
        Afirmar.Igual(413, demas.Estado, "un octeto de más:");
    }

    public static async Task Http_026_trozos_de_mas_reciben_413()
    {
        using var banco = Banco.Nuevo(s => s.LimiteCuerpo(1000));
        using var cliente = await Cliente.Abrir(banco.Puerto);
        await cliente.Mandar($"POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n3e8\r\n{new string('a', 1000)}\r\n1\r\n");
        Afirmar.Igual(413, (await cliente.Respuesta()).Estado);
    }
}
