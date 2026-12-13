using System.Diagnostics;
using System.Net;
using System.Net.Sockets;
using System.Text;
using Cero;

namespace Casos;

public static class Robustez
{
    public static async Task Cliente_que_corta_a_media_respuesta_no_tumba_el_servidor()
    {
        using var banco = Banco.Nuevo();
        for (var i = 0; i < 3; i++)
        {
            using var cliente = await Cliente.Abrir(banco.Puerto);
            await cliente.Mandar("GET /grande HTTP/1.1\r\nHost: x\r\n\r\n");
            await cliente.Socket.ReceiveAsync(new byte[1024], SocketFlags.None);
            cliente.Socket.LingerState = new LingerOption(true, 0);
        }
        var visto = await Cliente.Get(banco.Puerto, "/grande");
        Afirmar.Igual(8 << 20, visto.Cuerpo.Length, "la descarga siguiente llega entera:");
    }

    public static async Task Un_fallo_de_la_accion_no_cierra_la_conexion()
    {
        using var banco = Banco.Nuevo();
        using var cliente = await Cliente.Abrir(banco.Puerto);
        await cliente.Mandar("GET /falla HTTP/1.1\r\nHost: x\r\n\r\n");
        Afirmar.Igual(500, (await cliente.Respuesta()).Estado);
        await cliente.Mandar("GET / HTTP/1.1\r\nHost: x\r\n\r\n");
        Afirmar.Igual("ok", (await cliente.Respuesta()).Texto);
    }

    public static void Puerto_ocupado_da_un_error_claro()
    {
        using var banco = Banco.Nuevo();
        using var otro = new Servidor();
        var fallo = Afirmar.Lanza<IOException>(() => otro.Arrancar(banco.Puerto));
        Afirmar.Verdad(fallo.Message.Contains("ocupado"), fallo.Message);
    }

    public static async Task Conexiones_de_mas_reciben_503()
    {
        using var banco = Banco.Nuevo(s => s.MaximoConexiones(1));
        using var primera = await Cliente.Abrir(banco.Puerto);
        await primera.Mandar("GET / HTTP/1.1\r\nHost: x\r\n\r\n");
        await primera.Respuesta();
        Afirmar.Igual(503, (await Cliente.Get(banco.Puerto, "/")).Estado);
        primera.Dispose();
        await Task.Delay(200);
        Afirmar.Igual(200, (await Cliente.Get(banco.Puerto, "/")).Estado, "al soltarse, el cupo vuelve:");
    }

    public static async Task Cien_clientes_a_la_vez()
    {
        using var banco = Banco.Nuevo();
        var vistos = await Task.WhenAll(Enumerable.Range(0, 100).Select(i =>
            Cliente.Pedir(banco.Puerto, $"POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: {i.ToString().Length}\r\n\r\n{i}")));
        for (var i = 0; i < vistos.Length; i++)
            Afirmar.Igual(i.ToString(), vistos[i].Texto);
    }

    public static async Task Al_parar_el_servidor_se_cierran_sus_conexiones()
    {
        var banco = Banco.Nuevo();
        using var cliente = await Cliente.Abrir(banco.Puerto);
        await cliente.Mandar("GET / HTTP/1.1\r\nHost: x\r\n\r\n");
        await cliente.Respuesta();
        banco.Dispose();
        Afirmar.Verdad(await cliente.Cerrada(TimeSpan.FromSeconds(2)), "la conexión viva se cierra con el servidor");
    }

    public static async Task Un_estado_imposible_da_500()
    {
        using var banco = Banco.Nuevo(s => s.Get("/cien", _ => Respuesta.Vacia(100)).Get("/mil", _ => throw new Rechazo(1000, "no")));
        Afirmar.Igual(500, (await Cliente.Get(banco.Puerto, "/cien")).Estado, "100:");
        Afirmar.Igual(500, (await Cliente.Get(banco.Puerto, "/mil")).Estado, "1000:");
    }

    public static void Http_031_escuchar_sin_puerto_toma_PUERTO_o_8080()
    {
        var antes = Environment.GetEnvironmentVariable("PUERTO");
        try
        {
            Environment.SetEnvironmentVariable("PUERTO", null);
            Afirmar.Igual(8080, Servidor.PuertoDelEntorno(), "sin PUERTO:");
            Environment.SetEnvironmentVariable("PUERTO", "25999");
            Afirmar.Igual(25999, Servidor.PuertoDelEntorno(), "con PUERTO:");
            foreach (var (borde, numero) in new[] { ("1", 1), ("65535", 65535) })
            {
                Environment.SetEnvironmentVariable("PUERTO", borde);
                Afirmar.Igual(numero, Servidor.PuertoDelEntorno(), "en el borde:");
            }
            foreach (var malo in new[] { "", "abc", "0", "65536", "-1", "+8080", " 8080", "8080 ", "8080\n", "8,080", "0x50", "٨٠٨٠", "99999999999" })
            {
                Environment.SetEnvironmentVariable("PUERTO", malo);
                var fallo = Afirmar.Lanza<ArgumentException>(() => Servidor.PuertoDelEntorno());
                Afirmar.Verdad(fallo.Message.Contains("PUERTO"), $"el mensaje nombra PUERTO: {fallo.Message}");
            }
        }
        finally
        {
            Environment.SetEnvironmentVariable("PUERTO", antes);
        }
    }

    static string Conforme => Path.Combine(AppContext.BaseDirectory.Replace($"{Path.DirectorySeparatorChar}Pruebas{Path.DirectorySeparatorChar}", $"{Path.DirectorySeparatorChar}Conforme{Path.DirectorySeparatorChar}"), "Conforme.dll");

    public static async Task Http_031_un_PUERTO_malo_sale_con_1_y_una_linea()
    {
        foreach (var malo in new[] { "", "abc", "8080\n" })
        {
            var arranque = new ProcessStartInfo("dotnet", [Conforme]) { RedirectStandardError = true };
            arranque.Environment["PUERTO"] = malo;
            using var proceso = Process.Start(arranque)!;
            var errores = await proceso.StandardError.ReadToEndAsync();
            await proceso.WaitForExitAsync();
            Afirmar.Igual(1, proceso.ExitCode, "sale con:");
            Afirmar.Verdad(errores.Contains("PUERTO") && errores.TrimEnd('\r', '\n').Split('\n').Length == 1, $"una línea que nombra PUERTO: {errores}");
        }
    }

    public static async Task Sin_descriptores_libres_el_proceso_sigue_vivo()
    {
        if (OperatingSystem.IsWindows())
            return;
        var libre = new TcpListener(IPAddress.Loopback, 0);
        libre.Start();
        var puerto = ((IPEndPoint)libre.LocalEndpoint).Port;
        libre.Stop();
        var arranque = new ProcessStartInfo("sh", ["-c", $"ulimit -n 256 && exec dotnet \"{Conforme}\" {puerto}"])
        {
            RedirectStandardError = true,
        };
        using var proceso = Process.Start(arranque)!;
        var errores = proceso.StandardError.ReadToEndAsync();
        var abiertos = new List<Cliente>();
        try
        {
            for (var i = 0; i < 50 && abiertos.Count == 0; i++)
            {
                try
                {
                    abiertos.Add(await Cliente.Abrir(puerto));
                }
                catch (SocketException)
                {
                    await Task.Delay(100);
                }
            }
            for (var i = 0; i < 300; i++)
            {
                var cliente = await Cliente.Abrir(puerto);
                abiertos.Add(cliente);
                await cliente.Mandar("GET / HTTP/1.1\r\n");
            }
            await Task.Delay(1500);
            Afirmar.Verdad(!proceso.HasExited, $"el proceso sigue vivo: {(proceso.HasExited ? await errores : "")}");
            abiertos.ForEach(c => c.Dispose());
            abiertos.Clear();
            var estado = 0;
            for (var i = 0; i < 30 && estado != 200; i++)
            {
                await Task.Delay(100);
                try
                {
                    estado = (await Cliente.Get(puerto, "/")).Estado;
                }
                catch (Exception fallo) when (fallo is SocketException or Fallo)
                {
                }
            }
            Afirmar.Igual(200, estado, "al soltarse, atiende otra vez:");
        }
        finally
        {
            abiertos.ForEach(c => c.Dispose());
            proceso.Kill();
            await proceso.WaitForExitAsync();
        }
    }

    static async Task<(Servidor Servidor, Task Fin)> Escuchando(Func<Servidor, Servidor> ajustar)
    {
        var servidor = ajustar(new Servidor().Get("/", _ => "ok").Post("/eco", p => p.Cuerpo));
        var fin = Task.Factory.StartNew(() => servidor.Escuchar(0), TaskCreationOptions.LongRunning);
        while (servidor.Puerto == 0 && !fin.IsCompleted)
            await Task.Delay(10);
        return (servidor, fin);
    }

    static Task Sigterm() => Process.Start("kill", ["-TERM", Environment.ProcessId.ToString()]).WaitForExitAsync();

    public static async Task Http_032_sigterm_termina_lo_empezado_y_cierra_lo_ocioso()
    {
        if (OperatingSystem.IsWindows())
            return;
        var empezada = new TaskCompletionSource();
        var (servidor, fin) = await Escuchando(s => s.Get("/lenta", async _ =>
        {
            empezada.SetResult();
            await Task.Delay(800);
            return "lenta";
        }));
        using var muda = await Cliente.Abrir(servidor.Puerto);
        using var ociosa = await Cliente.Abrir(servidor.Puerto);
        await ociosa.Mandar("GET / HTTP/1.1\r\nHost: x\r\n\r\n");
        await ociosa.Respuesta();
        using var leyendo = await Cliente.Abrir(servidor.Puerto);
        await leyendo.Mandar("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 10\r\n\r\nhola,");
        using var cabecera = await Cliente.Abrir(servidor.Puerto);
        await cabecera.Mandar("GET / HTTP/1.1\r\nHo");
        using var lenta = await Cliente.Abrir(servidor.Puerto);
        await lenta.Mandar("GET /lenta HTTP/1.1\r\nHost: x\r\n\r\nPOST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 3\r\n\r\ndos");
        await empezada.Task;
        await Task.Delay(100);
        await Sigterm();
        Afirmar.Verdad(await ociosa.Cerrada(TimeSpan.FromMilliseconds(500)), "la ociosa se cierra enseguida");
        Afirmar.Verdad(await muda.Cerrada(TimeSpan.FromMilliseconds(500)), "la que no ha hablado se cierra enseguida");
        try
        {
            using var nueva = await Cliente.Abrir(servidor.Puerto);
            throw new Fallo("acepta una conexión nueva");
        }
        catch (SocketException)
        {
        }
        Afirmar.Verdad(!fin.IsCompleted, "Escuchar espera a lo empezado");
        await leyendo.Mandar("adios");
        var eco = await leyendo.Respuesta();
        Afirmar.Igual("hola,adios", eco.Texto);
        Afirmar.Igual("close", eco.Cabecera("connection"));
        await cabecera.Mandar("st: x\r\n\r\n");
        Afirmar.Igual("ok", (await cabecera.Respuesta()).Texto);
        Afirmar.Igual("lenta", (await lenta.Respuesta()).Texto);
        Afirmar.Igual("dos", (await lenta.Respuesta()).Texto, "la canalizada que ya había llegado:");
        await fin.WaitAsync(TimeSpan.FromSeconds(2));
    }

    public static async Task Http_032_agotado_el_margen_se_corta_lo_que_queda()
    {
        if (OperatingSystem.IsWindows())
            return;
        Afirmar.Lanza<ArgumentOutOfRangeException>(() => new Servidor().MargenApagado(TimeSpan.Zero));
        var margen = TimeSpan.FromMilliseconds(500);
        var (servidor, fin) = await Escuchando(s => s.MargenApagado(margen));
        using var cliente = await Cliente.Abrir(servidor.Puerto);
        await cliente.Mandar("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 10\r\n\r\nhola,");
        await Task.Delay(100);
        var reloj = Stopwatch.StartNew();
        await Sigterm();
        await fin.WaitAsync(TimeSpan.FromSeconds(5));
        Afirmar.Verdad(reloj.Elapsed >= margen * 0.9, $"espera el margen: {reloj.Elapsed.TotalMilliseconds:0} ms");
        Afirmar.Verdad(await cliente.Cerrada(TimeSpan.FromSeconds(1)), "lo que queda se corta");
    }

    public static void Http_032_la_cola_del_sistema_se_atiende_antes_de_cerrar()
    {
        using var banco = Banco.Nuevo();
        ThreadPool.GetMinThreads(out var hilos, out _);
        using var suelta = new ManualResetEventSlim();
        var ocupan = Enumerable.Range(0, hilos * 2).Select(_ => Task.Run(suelta.Wait)).ToArray();
        Thread.Sleep(300);
        var clientes = Enumerable.Range(0, 20).Select(_ => new Socket(AddressFamily.InterNetwork, SocketType.Stream, ProtocolType.Tcp) { ReceiveTimeout = 5000 }).ToList();
        foreach (var cliente in clientes)
        {
            cliente.Connect("127.0.0.1", banco.Puerto);
            cliente.Send("GET / HTTP/1.1\r\nHost: x\r\n\r\n"u8);
        }
        banco.Apagar();
        suelta.Set();
        Task.WaitAll(ocupan);
        var atendidas = clientes.Count(cliente =>
        {
            using (cliente)
                try
                {
                    var trozo = new byte[512];
                    return Encoding.ASCII.GetString(trozo, 0, cliente.Receive(trozo)).StartsWith("HTTP/1.1 200");
                }
                catch (SocketException)
                {
                    return false;
                }
        });
        Afirmar.Igual(clientes.Count, atendidas, "las que esperaban en la cola:");
    }
}
