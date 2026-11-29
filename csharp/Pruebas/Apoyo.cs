using System.Net.Sockets;
using System.Text;
using Cero.Http;

sealed class Fallo(string mensaje) : Exception(mensaje);

static class Afirmar
{
    public static void Igual<T>(T esperado, T visto, string que = "")
    {
        if (!EqualityComparer<T>.Default.Equals(esperado, visto))
            throw new Fallo($"{que} esperado «{esperado}», visto «{visto}»");
    }

    public static void Verdad(bool condicion, string que)
    {
        if (!condicion)
            throw new Fallo(que);
    }

    public static TExcepcion Lanza<TExcepcion>(Action accion) where TExcepcion : Exception
    {
        try
        {
            accion();
        }
        catch (TExcepcion fallo)
        {
            return fallo;
        }
        throw new Fallo($"no lanzó {typeof(TExcepcion).Name}");
    }
}

sealed record Visto(int Estado, string Cabeza, byte[] Cuerpo)
{
    public string Texto => Encoding.UTF8.GetString(Cuerpo);

    public string? Cabecera(string nombre) => Cabeza.Split("\r\n").Skip(1)
        .Select(l => l.Split(':', 2))
        .Where(p => p.Length == 2 && p[0].Equals(nombre, StringComparison.OrdinalIgnoreCase))
        .Select(p => p[1].Trim()).FirstOrDefault();
}

sealed class Cliente(Socket socket) : IDisposable
{
    readonly List<byte> pendiente = [];

    public static async Task<Cliente> Abrir(int puerto)
    {
        var socket = new Socket(AddressFamily.InterNetwork, SocketType.Stream, ProtocolType.Tcp);
        await socket.ConnectAsync("127.0.0.1", puerto);
        return new Cliente(socket);
    }

    public static async Task<Visto> Pedir(int puerto, string crudo)
    {
        using var cliente = await Abrir(puerto);
        await cliente.Mandar(crudo);
        return await cliente.Respuesta();
    }

    public static Task<Visto> Get(int puerto, string camino) => Pedir(puerto, $"GET {camino} HTTP/1.1\r\nHost: x\r\n\r\n");

    public Socket Socket => socket;

    public Task Mandar(string crudo) => Mandar(Encoding.UTF8.GetBytes(crudo));

    public async Task Mandar(byte[] datos) => await socket.SendAsync(datos);

    async Task<bool> Recibir(TimeSpan plazo)
    {
        var trozo = new byte[64 * 1024];
        using var reloj = new CancellationTokenSource(plazo);
        var n = await socket.ReceiveAsync(trozo, SocketFlags.None, reloj.Token);
        pendiente.AddRange(trozo.AsSpan(0, n));
        return n > 0;
    }

    public async Task<Visto> Respuesta(bool sinCuerpo = false)
    {
        int fin;
        while ((fin = Fin()) < 0)
            if (!await Recibir(TimeSpan.FromSeconds(5)))
                throw new Fallo($"la conexión se cerró sin respuesta completa: {Encoding.Latin1.GetString([.. pendiente])}");
        var cabeza = Encoding.Latin1.GetString([.. pendiente.Take(fin)]);
        pendiente.RemoveRange(0, fin + 4);
        var estado = int.Parse(cabeza.Split(' ')[1]);
        var visto = new Visto(estado, cabeza, []);
        var largo = sinCuerpo || estado is 100 or 204 or 304 ? 0 : int.Parse(visto.Cabecera("content-length") ?? "0");
        while (pendiente.Count < largo)
            if (!await Recibir(TimeSpan.FromSeconds(5)))
                throw new Fallo("la conexión se cerró a medio cuerpo");
        var cuerpo = pendiente.Take(largo).ToArray();
        pendiente.RemoveRange(0, largo);
        return visto with { Cuerpo = cuerpo };
    }

    int Fin()
    {
        for (var i = 0; i + 3 < pendiente.Count; i++)
            if (pendiente[i] == '\r' && pendiente[i + 1] == '\n' && pendiente[i + 2] == '\r' && pendiente[i + 3] == '\n')
                return i;
        return -1;
    }

    public async Task<bool> Cerrada(TimeSpan plazo)
    {
        try
        {
            while (await Recibir(plazo))
            {
            }
            return true;
        }
        catch (OperationCanceledException)
        {
            return false;
        }
        catch (SocketException)
        {
            return true;
        }
    }

    public void Dispose() => socket.Dispose();
}

static class Banco
{
    public static Servidor Nuevo(Func<Servidor, Servidor>? ajustar = null)
    {
        var servidor = Servidor.Vacio()
            .Get("/", _ => "ok")
            .Get("/eco", p => p.Cuerpo)
            .Post("/eco", p => p.Cuerpo)
            .Get("/cabecera/{nombre}", p => $"[{p.Cabecera(p.Variable("nombre")!)}]")
            .Get("/grande", _ => new byte[8 << 20])
            .Get("/falla", _ => throw new InvalidOperationException("SECRETO-7f3"));
        servidor = ajustar?.Invoke(servidor) ?? servidor;
        servidor.Arrancar();
        return servidor;
    }
}
