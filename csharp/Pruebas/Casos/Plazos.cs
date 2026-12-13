using System.Diagnostics;
using System.Net.Sockets;
using System.Text;
using Cero;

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
            Afirmar.Lanza<ArgumentOutOfRangeException>(() => new Servidor().Espera(malo));
            Afirmar.Lanza<ArgumentOutOfRangeException>(() => new Servidor().Inactividad(malo));
            Afirmar.Lanza<ArgumentOutOfRangeException>(() => new Servidor().PlazoCabecera(malo));
            Afirmar.Lanza<ArgumentOutOfRangeException>(() => new Servidor().PlazoCuerpo(malo));
        }
        Afirmar.Lanza<ArgumentOutOfRangeException>(() => new Servidor().Espera(TimeSpan.FromDays(30)));
        Afirmar.Lanza<ArgumentOutOfRangeException>(() => new Servidor().Inactividad(TimeSpan.MaxValue));
        foreach (var malo in new[] { 0, -1 })
        {
            Afirmar.Lanza<ArgumentOutOfRangeException>(() => new Servidor().LimiteCuerpo(malo));
            Afirmar.Lanza<ArgumentOutOfRangeException>(() => new Servidor().MaximoConexiones(malo));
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

    static async Task<long> Crece(Func<Task> carga)
    {
        await Task.Delay(300);
        var antes = GC.GetTotalMemory(true);
        await carga();
        await Task.Delay(300);
        return GC.GetTotalMemory(true) - antes;
    }

    public static async Task Http_027_un_content_length_anunciado_no_reserva_memoria()
    {
        using var banco = Banco.Nuevo();
        var clientes = new List<Cliente>();
        var crece = await Crece(async () =>
        {
            for (var i = 0; i < 16; i++)
            {
                var cliente = await Cliente.Abrir(banco.Puerto);
                clientes.Add(cliente);
                await cliente.Mandar($"POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: {10 << 20}\r\n\r\nabc");
            }
        });
        clientes.ForEach(c => c.Dispose());
        Afirmar.Verdad(crece < 16 << 20, $"16 conexiones que anuncian 10 MiB hacen crecer el montón {crece >> 20} MiB");
    }

    public static async Task Http_027_un_trozo_anunciado_no_reserva_memoria()
    {
        using var banco = Banco.Nuevo();
        var clientes = new List<Cliente>();
        var crece = await Crece(async () =>
        {
            for (var i = 0; i < 16; i++)
            {
                var cliente = await Cliente.Abrir(banco.Puerto);
                clientes.Add(cliente);
                await cliente.Mandar("POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\na00000\r\nabc");
            }
        });
        clientes.ForEach(c => c.Dispose());
        Afirmar.Verdad(crece < 16 << 20, $"16 trozos anunciados de 10 MiB hacen crecer el montón {crece >> 20} MiB");
    }

    public static async Task Http_027_trozos_de_un_octeto_ocupan_sus_datos()
    {
        using var banco = Banco.Nuevo();
        using var cliente = await Cliente.Abrir(banco.Puerto);
        const int octetos = 256 << 10;
        var trozos = Encoding.ASCII.GetBytes(string.Concat(Enumerable.Repeat("1\r\na\r\n", octetos)));
        var crece = await Crece(async () =>
        {
            await cliente.Mandar("POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n");
            await cliente.Mandar(trozos);
        });
        await cliente.Mandar("0\r\n\r\n");
        var visto = await cliente.Respuesta();
        Afirmar.Igual(octetos, visto.Cuerpo.Length, "el cuerpo vuelve entero:");
        Afirmar.Verdad(crece < 8 << 20, $"256 KiB en trozos de un octeto hacen crecer el montón {crece >> 20} MiB");
    }

    public static async Task Http_030_quien_lee_despacio_pierde_la_conexion()
    {
        using var banco = Banco.Nuevo(s => s.Espera(TimeSpan.FromSeconds(1)).Get("/descarga", _ => new byte[32 << 20]));
        using var cliente = await Cliente.Abrir(banco.Puerto);
        cliente.Socket.ReceiveBufferSize = 64 << 10;
        await cliente.Mandar("GET /descarga HTTP/1.1\r\nHost: x\r\n\r\n");
        var trozo = new byte[16 << 10];
        long leidos = 0;
        var reloj = Stopwatch.StartNew();
        try
        {
            while (reloj.Elapsed < TimeSpan.FromSeconds(6))
            {
                var n = await cliente.Socket.ReceiveAsync(trozo);
                if (n == 0)
                    break;
                leidos += n;
                await Task.Delay(40);
            }
        }
        catch (SocketException)
        {
        }
        Afirmar.Verdad(reloj.Elapsed < TimeSpan.FromSeconds(6), $"a unos 400 KiB/s con un plazo de 1 s se corta: {leidos >> 10} KiB en {reloj.Elapsed.TotalSeconds:0.0} s");
    }

    public static async Task Http_030_quien_avanza_un_mib_por_plazo_recibe_todo()
    {
        var plazo = TimeSpan.FromSeconds(1);
        using var banco = Banco.Nuevo(s => s.Espera(plazo));
        using var cliente = await Cliente.Abrir(banco.Puerto);
        await cliente.Mandar("GET /grande HTTP/1.1\r\nHost: x\r\n\r\n");
        var trozo = new byte[64 << 10];
        long leidos = 0;
        var reloj = Stopwatch.StartNew();
        while (leidos < 8 << 20)
        {
            var n = await cliente.Socket.ReceiveAsync(trozo);
            Afirmar.Verdad(n > 0, $"la conexión se cerró con {leidos >> 10} KiB");
            leidos += n;
            var adelanto = TimeSpan.FromSeconds(leidos / (3.0 * (1 << 20))) - reloj.Elapsed;
            if (adelanto > TimeSpan.Zero)
                await Task.Delay(adelanto);
        }
        Afirmar.Verdad(reloj.Elapsed > plazo * 2, $"dura más de un plazo: {reloj.Elapsed.TotalSeconds:0.0} s");
    }
}
