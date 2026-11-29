using System.Net;
using System.Net.Sockets;

namespace Cero;

public sealed class Servidor : IDisposable
{
    static readonly byte[] Continuar = "HTTP/1.1 100 Continue\r\n\r\n"u8.ToArray();

    readonly Router router = new();
    readonly CancellationTokenSource parada = new();
    string direccion = "127.0.0.1";
    TimeSpan espera = TimeSpan.FromSeconds(30);
    TimeSpan plazoCabecera = TimeSpan.FromSeconds(10);
    TimeSpan plazoCuerpo = TimeSpan.FromSeconds(60);
    TimeSpan inactividad = TimeSpan.FromSeconds(10);
    long limiteCuerpo = 10 << 20;
    int maximoConexiones = 256;
    Socket? oyente;
    SemaphoreSlim? cupo;
    Task bucle = Task.CompletedTask;

    public int Puerto { get; private set; }

    Servidor Ruta(string verbo, string patron, Func<Peticion, object?> accion)
    {
        router.Agregar(verbo, patron, accion);
        return this;
    }

    public Servidor Get(string patron, Func<Peticion, object?> accion) => Ruta("GET", patron, accion);
    public Servidor Post(string patron, Func<Peticion, object?> accion) => Ruta("POST", patron, accion);
    public Servidor Put(string patron, Func<Peticion, object?> accion) => Ruta("PUT", patron, accion);
    public Servidor Delete(string patron, Func<Peticion, object?> accion) => Ruta("DELETE", patron, accion);
    public Servidor Patch(string patron, Func<Peticion, object?> accion) => Ruta("PATCH", patron, accion);

    public Servidor Direccion(string ip)
    {
        direccion = IPAddress.Parse(ip).ToString();
        return this;
    }

    public Servidor Espera(TimeSpan plazo) => Fijar(ref espera, plazo, nameof(Espera));
    public Servidor PlazoCabecera(TimeSpan plazo) => Fijar(ref plazoCabecera, plazo, nameof(PlazoCabecera));
    public Servidor PlazoCuerpo(TimeSpan plazo) => Fijar(ref plazoCuerpo, plazo, nameof(PlazoCuerpo));
    public Servidor Inactividad(TimeSpan plazo) => Fijar(ref inactividad, plazo, nameof(Inactividad));

    public Servidor LimiteCuerpo(long octetos)
    {
        ArgumentOutOfRangeException.ThrowIfNegativeOrZero(octetos, nameof(LimiteCuerpo));
        limiteCuerpo = octetos;
        return this;
    }

    public Servidor MaximoConexiones(int conexiones)
    {
        ArgumentOutOfRangeException.ThrowIfNegativeOrZero(conexiones, nameof(MaximoConexiones));
        maximoConexiones = conexiones;
        return this;
    }

    Servidor Fijar(ref TimeSpan campo, TimeSpan plazo, string nombre)
    {
        ArgumentOutOfRangeException.ThrowIfLessThanOrEqual(plazo, TimeSpan.Zero, nombre);
        ArgumentOutOfRangeException.ThrowIfGreaterThan(plazo, TimeSpan.FromMilliseconds(int.MaxValue), nombre);
        campo = plazo;
        return this;
    }

    public Respuesta Responder(Peticion peticion)
    {
        if (peticion.Destino == "*")
            return Respuesta.Vacia(200).Con("Allow", string.Join(", ", Http1.Metodos));
        var resultado = router.Resolver(peticion.Verbo, peticion.Camino);
        if (resultado is NoEncontrado)
            return Respuesta.Texto("no encontrado", 404);
        if (resultado is NoPermitido noPermitido)
            return Respuesta.Texto("método no permitido", 405).Con("Allow", string.Join(", ", noPermitido.Verbos));
        var resuelto = (Resuelto)resultado;
        peticion.Variables = resuelto.Variables;
        peticion.Ruta = resuelto.Patron;
        try
        {
            return Respuesta.De(resuelto.Accion(peticion));
        }
        catch (Rechazo rechazo)
        {
            return Respuesta.Texto(rechazo.Message, rechazo.Estado);
        }
        catch (Exception fallo)
        {
            Console.Error.WriteLine($"cero: {peticion.Verbo} {resuelto.Patron} falló: {fallo}");
            return Respuesta.Texto($"error interno en {peticion.Verbo} {peticion.Camino}", 500);
        }
    }

    public int Arrancar(int puerto = 0)
    {
        if (oyente is not null)
            throw new InvalidOperationException("el servidor ya escucha");
        var ip = IPAddress.Parse(direccion);
        var socket = new Socket(ip.AddressFamily, SocketType.Stream, ProtocolType.Tcp);
        try
        {
            socket.Bind(new IPEndPoint(ip, puerto));
            socket.Listen(512);
        }
        catch (SocketException fallo) when (fallo.SocketErrorCode == SocketError.AddressAlreadyInUse)
        {
            socket.Dispose();
            throw new IOException($"no se puede escuchar en {direccion}:{puerto}: el puerto está ocupado", fallo);
        }
        catch
        {
            socket.Dispose();
            throw;
        }
        ThreadPool.GetMinThreads(out var hilos, out var puertos);
        var necesarios = maximoConexiones + Environment.ProcessorCount;
        if (hilos < necesarios)
            ThreadPool.SetMinThreads(necesarios, puertos);
        oyente = socket;
        Puerto = ((IPEndPoint)socket.LocalEndPoint!).Port;
        cupo = new SemaphoreSlim(maximoConexiones);
        bucle = Aceptar(socket, cupo);
        return Puerto;
    }

    public void Escuchar(int? puerto = null)
    {
        Arrancar(puerto ?? PuertoDelEntorno());
        bucle.GetAwaiter().GetResult();
    }

    internal static int PuertoDelEntorno()
    {
        var valor = Environment.GetEnvironmentVariable("PUERTO");
        if (string.IsNullOrEmpty(valor))
            return 8080;
        return int.TryParse(valor, out var puerto) && puerto is > 0 and <= IPEndPoint.MaxPort
            ? puerto
            : throw new ArgumentException($"PUERTO no es un puerto válido: {valor}");
    }

    public void Dispose()
    {
        parada.Cancel();
        oyente?.Dispose();
    }

    async Task Aceptar(Socket socket, SemaphoreSlim cupo)
    {
        while (!parada.IsCancellationRequested)
        {
            Socket conexion;
            try
            {
                conexion = await socket.AcceptAsync(parada.Token);
            }
            catch (Exception fallo) when (fallo is OperationCanceledException or ObjectDisposedException)
            {
                return;
            }
            catch (SocketException)
            {
                await Task.Delay(100);
                continue;
            }
            if (cupo.Wait(0))
                _ = Task.Run(() => Atender(conexion, cupo));
            else
                _ = Task.Run(() => Lleno(conexion));
        }
    }

    async Task Lleno(Socket socket)
    {
        using var cierre = parada.Token.Register(socket.Dispose);
        using (socket)
            await new Conexion(socket, espera).Rechazar(Respuesta.Texto("demasiadas conexiones", 503), TimeSpan.FromMilliseconds(50));
    }

    async Task Atender(Socket socket, SemaphoreSlim cupo)
    {
        using var cierre = parada.Token.Register(socket.Dispose);
        try
        {
            socket.NoDelay = true;
            var conexion = new Conexion(socket, espera);
            while (await Una(conexion) && await conexion.Asomar(inactividad))
            {
            }
        }
        catch (Exception fallo) when (fallo is SocketException or IOException or TimeoutException or ObjectDisposedException)
        {
        }
        catch (Exception fallo)
        {
            Console.Error.WriteLine($"cero: la conexión se cerró por un fallo inesperado: {fallo}");
        }
        finally
        {
            socket.Dispose();
            cupo.Release();
        }
    }

    async Task<bool> Una(Conexion conexion)
    {
        conexion.Plazo(plazoCabecera);
        Peticion? peticion;
        try
        {
            peticion = await Http1.Cabecera(conexion);
            if (peticion is null)
                return false;
            var forma = Http1.Encuadre(peticion, limiteCuerpo);
            conexion.Plazo(plazoCuerpo);
            var expect = peticion.Cabecera("expect");
            if (expect is not null)
            {
                if (!expect.Equals("100-continue", StringComparison.OrdinalIgnoreCase))
                    throw new Rechazo(417, "Expect no admitido");
                if (peticion.Version == "HTTP/1.1" && forma != 0)
                    await conexion.Enviar(Continuar);
            }
            peticion.Cuerpo = await Http1.Cuerpo(conexion, forma, limiteCuerpo);
        }
        catch (Rechazo rechazo)
        {
            await conexion.Rechazar(Respuesta.Texto(rechazo.Message, rechazo.Estado), TimeSpan.FromSeconds(1));
            return false;
        }
        catch (TimeoutException)
        {
            await conexion.Rechazar(Respuesta.Texto("la petición tardó demasiado", 408), TimeSpan.FromSeconds(1));
            return false;
        }

        var seguir = Persistente(peticion);
        var modo = !seguir ? "close" : peticion.Version == "HTTP/1.0" ? "keep-alive" : null;
        var sinCuerpo = peticion.Verbo == "HEAD";
        var respuesta = Responder(peticion);
        byte[] cabeza;
        try
        {
            cabeza = respuesta.Cabeza(modo);
        }
        catch (InvalidOperationException fallo)
        {
            Console.Error.WriteLine($"cero: {peticion.Verbo} {peticion.Ruta}: respuesta imposible de enviar: {fallo.Message}");
            respuesta = Respuesta.Texto("error interno", 500);
            cabeza = respuesta.Cabeza("close");
            (seguir, sinCuerpo) = (false, false);
        }
        await conexion.Enviar(cabeza);
        if (respuesta.LlevaCuerpo && !sinCuerpo)
            await conexion.Enviar(respuesta.Cuerpo);
        return seguir;
    }

    static bool Persistente(Peticion peticion)
    {
        var tokens = (peticion.Cabecera("connection") ?? "").Split(',').Select(t => t.Trim().ToLowerInvariant());
        return peticion.Version == "HTTP/1.1" ? !tokens.Contains("close") : tokens.Contains("keep-alive");
    }
}
