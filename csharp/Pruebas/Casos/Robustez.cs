using System.Diagnostics;
using System.Net;
using System.Net.Sockets;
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
                var fallo = Afirmar.Lanza<ArgumentException>(() => new Servidor().Escuchar());
                Afirmar.Verdad(fallo.Message.Contains("PUERTO"), $"el mensaje nombra PUERTO: {fallo.Message}");
            }
        }
        finally
        {
            Environment.SetEnvironmentVariable("PUERTO", antes);
        }
    }

    public static async Task Sin_descriptores_libres_el_proceso_sigue_vivo()
    {
        if (OperatingSystem.IsWindows())
            return;
        var conforme = AppContext.BaseDirectory.Replace($"{Path.DirectorySeparatorChar}Pruebas{Path.DirectorySeparatorChar}", $"{Path.DirectorySeparatorChar}Conforme{Path.DirectorySeparatorChar}");
        var libre = new TcpListener(IPAddress.Loopback, 0);
        libre.Start();
        var puerto = ((IPEndPoint)libre.LocalEndpoint).Port;
        libre.Stop();
        var arranque = new ProcessStartInfo("sh", ["-c", $"ulimit -n 256 && exec dotnet \"{Path.Combine(conforme, "Conforme.dll")}\" {puerto}"])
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
}
