using System.Globalization;
using System.Net;
using System.Net.Sockets;
using System.Runtime.InteropServices;
using System.Text.Json;

namespace Cero;

public sealed class Servidor : IDisposable
{
    const int ReservaDescriptores = 128;
    const int MaximoRechazos = 16;
    const int Cola = 512;

    static readonly byte[] Continuar = "HTTP/1.1 100 Continue\r\n\r\n"u8.ToArray();

    readonly Router router = new();
    readonly List<Func<Peticion, Func<Task<Respuesta>>, Task<Respuesta>>> medios = [];
    Idempotencia? idempotencia;
    IAlmacenSesiones sesiones = new SesionesEnMemoria();
    Csrf? csrf;
    internal Limitador? limitador;
    Cors? cors;
    CabecerasSeguridad cabeceras = new();
    Func<Peticion, Task<object?>?>? defecto;
    Func<Peticion, Exception, Respuesta>? alFallar;
    Metricas? metricas;
    Acceso? acceso;
    readonly CancellationTokenSource apagado = new();
    readonly CancellationTokenSource parada = new();
    string direccion = "127.0.0.1";
    TimeSpan espera = TimeSpan.FromSeconds(30);
    TimeSpan plazoCabecera = TimeSpan.FromSeconds(10);
    TimeSpan plazoCuerpo = TimeSpan.FromSeconds(60);
    TimeSpan inactividad = TimeSpan.FromSeconds(10);
    TimeSpan margenApagado = TimeSpan.FromSeconds(10);
    long limiteCuerpo = 10 << 20;
    int maximoConexiones = 256;
    Socket? oyente;
    SemaphoreSlim? cupo;
    Task bucle = Task.CompletedTask;
    int rechazando;

    internal int Puerto { get; private set; }

    Servidor Ruta(string verbo, string patron, Func<Peticion, Task<object?>?> accion, bool aviso = false)
    {
        router.Agregar(verbo, patron, accion, aviso);
        return this;
    }

    Servidor Ruta(string verbo, string patron, Func<Peticion, object?> accion) =>
        Ruta(verbo, patron, p => Task.FromResult(accion(p)));

    public Servidor Get(string patron, Func<Peticion, object?> accion) => Ruta("GET", patron, accion);
    public Servidor Post(string patron, Func<Peticion, object?> accion) => Ruta("POST", patron, accion);
    public Servidor Put(string patron, Func<Peticion, object?> accion) => Ruta("PUT", patron, accion);
    public Servidor Delete(string patron, Func<Peticion, object?> accion) => Ruta("DELETE", patron, accion);
    public Servidor Patch(string patron, Func<Peticion, object?> accion) => Ruta("PATCH", patron, accion);
    public Servidor Get(string patron, Func<Peticion, Task<object?>?> accion) => Ruta("GET", patron, accion);
    public Servidor Post(string patron, Func<Peticion, Task<object?>?> accion) => Ruta("POST", patron, accion);
    public Servidor Put(string patron, Func<Peticion, Task<object?>?> accion) => Ruta("PUT", patron, accion);
    public Servidor Delete(string patron, Func<Peticion, Task<object?>?> accion) => Ruta("DELETE", patron, accion);
    public Servidor Patch(string patron, Func<Peticion, Task<object?>?> accion) => Ruta("PATCH", patron, accion);

    public Servidor Aviso(string camino, string secreto, Func<Peticion, Task<object?>?> accion, string cabecera = "Firma", TimeSpan? tolerancia = null)
    {
        var aviso = new Aviso(secreto, accion, cabecera, tolerancia ?? TimeSpan.FromSeconds(300));
        return Ruta("POST", camino, aviso.Atender, true);
    }

    public Servidor Aviso(string camino, string secreto, Func<Peticion, object?> accion, string cabecera = "Firma", TimeSpan? tolerancia = null) =>
        Aviso(camino, secreto, p => Task.FromResult(accion(p)), cabecera, tolerancia);

    public Servidor Idempotente(IAlmacenIdempotente? almacen = null)
    {
        idempotencia = new Idempotencia(almacen ?? new AlmacenIdempotenteEnMemoria());
        return this;
    }

    public Servidor Sesiones(IAlmacenSesiones almacen)
    {
        sesiones = almacen;
        return this;
    }

    public Servidor Csrf(params string[] exentas)
    {
        csrf = new Csrf(exentas);
        return this;
    }

    public Servidor Cabeceras(CabecerasSeguridad cabeceras)
    {
        this.cabeceras = cabeceras;
        return this;
    }

    public Servidor Cors(Cors cors)
    {
        this.cors = cors;
        return this;
    }

    public Servidor Limite(int cupo, TimeSpan ventana)
    {
        ArgumentOutOfRangeException.ThrowIfNegativeOrZero(cupo, nameof(Limite));
        ArgumentOutOfRangeException.ThrowIfLessThanOrEqual(ventana, TimeSpan.Zero, nameof(Limite));
        limitador = new Limitador(cupo, ventana);
        return this;
    }

    public Servidor Usar(Func<Peticion, Func<Task<Respuesta>>, Task<Respuesta>> medio)
    {
        medios.Add(medio);
        return this;
    }

    public Servidor PorDefecto(Func<Peticion, object?> accion)
    {
        defecto = p => Task.FromResult(accion(p));
        return this;
    }

    public Servidor AlFallar(Func<Peticion, Exception, Respuesta> manejador)
    {
        alFallar = manejador;
        return this;
    }

    public Servidor ConMetricas(Metricas metricas)
    {
        this.metricas = metricas;
        return this;
    }

    public Servidor ConAcceso(Acceso acceso)
    {
        this.acceso = acceso;
        return this;
    }

    public Servidor Direccion(string ip)
    {
        direccion = IPAddress.Parse(ip).ToString();
        return this;
    }

    public Servidor Espera(TimeSpan plazo) => Fijar(ref espera, plazo, nameof(Espera));
    public Servidor PlazoCabecera(TimeSpan plazo) => Fijar(ref plazoCabecera, plazo, nameof(PlazoCabecera));
    public Servidor PlazoCuerpo(TimeSpan plazo) => Fijar(ref plazoCuerpo, plazo, nameof(PlazoCuerpo));
    public Servidor Inactividad(TimeSpan plazo) => Fijar(ref inactividad, plazo, nameof(Inactividad));
    public Servidor Apagado(TimeSpan plazo) => Fijar(ref margenApagado, plazo, nameof(Apagado));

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

    public Task<Respuesta> Responder(Peticion peticion) => Responder(peticion, Resolver(peticion));

    internal Resultado Resolver(Peticion peticion) => router.Resolver(peticion.Verbo, peticion.Camino);

    internal long LimiteDe(Resultado resultado) =>
        resultado is Resuelto { Aviso: true } ? Math.Min(limiteCuerpo, Cero.Aviso.Tope) : limiteCuerpo;

    async Task<Respuesta> Responder(Peticion peticion, Resultado resultado)
    {
        var inicio = System.Diagnostics.Stopwatch.GetTimestamp();
        List<(string Nombre, string Valor)> extra = [];
        Respuesta? corte = null;
        if (limitador is not null)
        {
            var (admitida, lim) = limitador.Pedir(peticion.Cliente);
            extra.AddRange(lim);
            if (!admitida)
                corte = Respuesta.Texto("demasiadas peticiones", 429);
        }
        if (cors is not null)
        {
            var (estado, cab) = cors.Decidir(
                peticion.Verbo,
                peticion.Cabecera("origin"),
                peticion.Cabecera("access-control-request-method"),
                peticion.Cabecera("access-control-request-headers"));
            extra.AddRange(cab);
            if (corte is null && estado is { } codigo)
                corte = Respuesta.Vacia(codigo);
        }
        var respuesta = corte ?? await Contestar(peticion, resultado);
        respuesta = Limitador.ConCabeceras(Limitador.ConCabeceras(respuesta, [.. extra]), cabeceras.Para(peticion.Segura));
        if (metricas is not null)
            metricas.Anotar(peticion.Ruta, peticion.Camino, respuesta.Estado, System.Diagnostics.Stopwatch.GetElapsedTime(inicio).TotalMilliseconds);
        acceso?.Anotar(peticion, respuesta.Estado, respuesta.Cuerpo.Length);
        return respuesta;
    }

    async Task<Respuesta> Contestar(Peticion peticion, Resultado resultado)
    {
        if (peticion.Destino == "*")
            return Respuesta.Vacia(200).Con("Allow", string.Join(", ", Http1.Metodos));
        if (!peticion.Camino.StartsWith('/') || peticion.Camino.Contains("//"))
            return Respuesta.Texto("camino mal formado", 400);
        (peticion.Sesiones, peticion.Abierta) = (sesiones, null);
        var respuesta = await Ejecutar(peticion, async _ => await Encadenar(0, peticion, resultado), alFallar);
        if (peticion.Abierta is not { } sesion || respuesta.Estado >= 500)
            return respuesta;
        try
        {
            return sesion.Guardar(peticion.Segura) is { } galleta
                ? respuesta with { Cabeceras = [.. respuesta.Cabeceras, ("Set-Cookie", galleta)] }
                : respuesta;
        }
        catch (Exception fallo)
        {
            Console.Error.WriteLine($"cero: {peticion.Verbo} {peticion.Ruta}: no se pudo guardar la sesión: {fallo.Message}");
            return Respuesta.Texto("error interno", 500);
        }
    }

    Task<Respuesta> Encadenar(int i, Peticion peticion, Resultado resultado) =>
        i < medios.Count ? medios[i](peticion, () => Encadenar(i + 1, peticion, resultado)) : Despachar(peticion, resultado);

    async Task<Respuesta> Despachar(Peticion peticion, Resultado resultado)
    {
        if (resultado is NoEncontrado)
            return defecto is null ? Respuesta.Texto("no encontrado", 404) : await Ejecutar(peticion, defecto, alFallar);
        if (resultado is NoPermitido noPermitido)
            return Respuesta.Texto("método no permitido", 405).Con("Allow", string.Join(", ", noPermitido.Verbos));
        var resuelto = (Resuelto)resultado;
        peticion.Variables = resuelto.Variables;
        peticion.Ruta = resuelto.Patron;
        if (resuelto.Aviso)
            (peticion.Sesiones, peticion.Abierta) = (null, null);
        else if (csrf?.Admite(peticion) is false)
            return Respuesta.Texto("token CSRF ausente o inválido", 403);
        if (idempotencia is not null && !resuelto.Aviso && Idempotencia.Aplica(peticion))
            return await idempotencia.Atender(peticion, () => Ejecutar(peticion, resuelto.Accion, alFallar));
        return await Ejecutar(peticion, resuelto.Accion, alFallar);
    }

    internal static async Task<Respuesta> Ejecutar(Peticion peticion, Func<Peticion, Task<object?>?> accion, Func<Peticion, Exception, Respuesta>? alFallar = null)
    {
        object? valor;
        try
        {
            var tarea = accion(peticion);
            valor = tarea is null ? null : await tarea;
            if (valor is Task)
                throw new InvalidOperationException("la acción devolvió una Task sin esperarla: escríbela con async y await");
        }
        catch (Rechazo rechazo)
        {
            valor = Respuesta.Texto(rechazo.Message, rechazo.Estado);
        }
        catch (Exception fallo)
        {
            if (alFallar is not null)
                return alFallar(peticion, fallo);
            Console.Error.WriteLine($"cero: {peticion.Verbo} {peticion.Ruta} falló: {fallo}");
            return Respuesta.Texto($"error interno en {peticion.Verbo} {peticion.Camino}", 500);
        }
        try
        {
            var respuesta = Respuesta.De(valor);
            respuesta.Cabeza(null);
            return respuesta;
        }
        catch (Exception fallo)
        {
            Console.Error.WriteLine($"cero: {peticion.Verbo} {peticion.Ruta}: respuesta imposible de formar: {fallo.Message}");
            return Respuesta.Texto("error interno", 500);
        }
    }

    internal void Arrancar(int puerto = 0)
    {
        if (oyente is not null)
            throw new InvalidOperationException("el servidor ya escucha");
        var ip = IPAddress.Parse(direccion);
        var socket = new Socket(ip.AddressFamily, SocketType.Stream, ProtocolType.Tcp);
        try
        {
            socket.Bind(new IPEndPoint(ip, puerto));
            socket.Listen(Cola);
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
        var tope = Tope();
        ThreadPool.GetMinThreads(out var hilos, out var puertos);
        if (hilos < tope + Environment.ProcessorCount)
            ThreadPool.SetMinThreads(tope + Environment.ProcessorCount, puertos);
        oyente = socket;
        Puerto = ((IPEndPoint)socket.LocalEndPoint!).Port;
        cupo = new SemaphoreSlim(tope);
        bucle = Atender(socket, cupo, tope);
    }

    int Tope()
    {
        if (Descriptores.Limite() is not { } limite || limite - ReservaDescriptores - MaximoRechazos >= maximoConexiones)
            return maximoConexiones;
        var tope = (int)Math.Max(1, limite - ReservaDescriptores - MaximoRechazos);
        Console.Error.WriteLine($"cero: el tope de conexiones baja de {maximoConexiones} a {tope}, porque el proceso solo puede abrir {limite} descriptores");
        return tope;
    }

    public void Escuchar(int? puerto = null)
    {
        using var senal = PosixSignalRegistration.Create(PosixSignal.SIGTERM, contexto =>
        {
            contexto.Cancel = true;
            Apagar();
        });
        try
        {
            puerto ??= PuertoDelEntorno();
        }
        catch (ArgumentException fallo)
        {
            Console.Error.WriteLine($"cero: {fallo.Message}");
            Environment.Exit(1);
        }
        Arrancar(puerto.Value);
        bucle.GetAwaiter().GetResult();
    }

    internal static int PuertoDelEntorno()
    {
        var valor = Environment.GetEnvironmentVariable("PUERTO");
        if (valor is null)
            return 8080;
        return int.TryParse(valor, NumberStyles.None, CultureInfo.InvariantCulture, out var puerto) && puerto is > 0 and <= IPEndPoint.MaxPort
            ? puerto
            : throw new ArgumentException($"PUERTO tiene que ser un número de 1 a 65535, solo con dígitos, y es {JsonSerializer.Serialize(valor, Formato.Json)}");
    }

    internal void Apagar() => apagado.Cancel();

    public void Dispose()
    {
        Apagar();
        parada.Cancel();
        oyente?.Dispose();
    }

    async Task Atender(Socket socket, SemaphoreSlim cupo, int tope)
    {
        await Aceptar(socket, cupo);
        Vaciar(socket, cupo);
        socket.Dispose();
        using var margen = CancellationTokenSource.CreateLinkedTokenSource(parada.Token);
        margen.CancelAfter(margenApagado);
        try
        {
            for (var i = 0; i < tope; i++)
                await cupo.WaitAsync(margen.Token);
        }
        catch (OperationCanceledException)
        {
        }
        parada.Cancel();
    }

    async Task Aceptar(Socket socket, SemaphoreSlim cupo)
    {
        while (true)
        {
            Socket conexion;
            try
            {
                conexion = await socket.AcceptAsync(apagado.Token);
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
            Recibir(conexion, cupo);
        }
    }

    void Vaciar(Socket socket, SemaphoreSlim cupo)
    {
        for (var i = 0; i < Cola && !parada.IsCancellationRequested; i++)
        {
            try
            {
                socket.Blocking = false;
                Recibir(socket.Accept(), cupo);
            }
            catch (SocketException fallo) when (fallo.SocketErrorCode != SocketError.WouldBlock)
            {
            }
            catch (Exception fallo) when (fallo is SocketException or ObjectDisposedException)
            {
                return;
            }
        }
    }

    void Recibir(Socket conexion, SemaphoreSlim cupo)
    {
        if (cupo.Wait(0))
            _ = Task.Run(() => Atender(conexion, cupo));
        else if (Interlocked.Increment(ref rechazando) <= MaximoRechazos)
            _ = Task.Run(() => Lleno(conexion));
        else
        {
            Interlocked.Decrement(ref rechazando);
            conexion.Dispose();
        }
    }

    async Task Lleno(Socket socket)
    {
        using var cierre = parada.Token.Register(socket.Dispose);
        try
        {
            await new Conexion(socket, espera).Rechazar(Limitador.ConCabeceras(Respuesta.Texto("demasiadas conexiones", 503), cabeceras.Para(false)), TimeSpan.FromMilliseconds(50));
        }
        finally
        {
            socket.Dispose();
            Interlocked.Decrement(ref rechazando);
        }
    }

    async Task Atender(Socket socket, SemaphoreSlim cupo)
    {
        using var cierre = parada.Token.Register(socket.Dispose);
        try
        {
            socket.NoDelay = true;
            var conexion = new Conexion(socket, espera);
            if (!await conexion.Asomar(inactividad, apagado.Token))
                return;
            conexion.Plazo(plazoCabecera);
            if (await conexion.EsPreambulo(Http2.Preambulo))
            {
                await Http2.Atender(this, socket, conexion.Cliente, conexion.Resto(), null, null, true,
                    espera, plazoCabecera, plazoCuerpo, inactividad, limiteCuerpo, cabeceras, apagado.Token);
                return;
            }
            while (await Una(conexion) && await conexion.Asomar(inactividad, apagado.Token))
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
        Resultado resultado;
        try
        {
            peticion = await Http1.Cabecera(conexion);
            if (peticion is null)
                return false;
            peticion.Cliente = conexion.Cliente;
            resultado = Resolver(peticion);
            var limite = LimiteDe(resultado);
            var forma = Http1.Encuadre(peticion, limite);
            conexion.Plazo(plazoCuerpo);
            var expect = peticion.Cabecera("expect");
            if (expect is not null)
            {
                if (!expect.Equals("100-continue", StringComparison.OrdinalIgnoreCase))
                    throw new Rechazo(417, "Expect no admitido");
                if (peticion.Version == "HTTP/1.1" && forma != 0)
                    await conexion.Enviar(Continuar);
            }
            peticion.Cuerpo = await Http1.Cuerpo(conexion, forma, limite);
        }
        catch (Rechazo rechazo)
        {
            await conexion.Rechazar(Limitador.ConCabeceras(Respuesta.Texto(rechazo.Message, rechazo.Estado), cabeceras.Para(false)), TimeSpan.FromSeconds(1));
            return false;
        }
        catch (TimeoutException)
        {
            await conexion.Rechazar(Limitador.ConCabeceras(Respuesta.Texto("la petición tardó demasiado", 408), cabeceras.Para(false)), TimeSpan.FromSeconds(1));
            return false;
        }

        if (Http2.Ascenso(peticion) is { } ajustesH2)
        {
            await Http2.Atender(this, conexion.Socket, conexion.Cliente, conexion.Resto(), peticion, ajustesH2, false,
                espera, plazoCabecera, plazoCuerpo, inactividad, limiteCuerpo, cabeceras, apagado.Token);
            return false;
        }
        var respuesta = await Responder(peticion, resultado);
        var seguir = Persistente(peticion) && (!apagado.IsCancellationRequested || conexion.Pendiente);
        var modo = !seguir ? "close" : peticion.Version == "HTTP/1.0" ? "keep-alive" : null;
        var sinCuerpo = peticion.Verbo == "HEAD";
        byte[] cabeza;
        try
        {
            cabeza = respuesta.Cabeza(modo);
        }
        catch (Exception fallo)
        {
            Console.Error.WriteLine($"cero: {peticion.Verbo} {peticion.Ruta}: respuesta imposible de enviar: {fallo.Message}");
            respuesta = Limitador.ConCabeceras(Respuesta.Texto("error interno", 500), cabeceras.Para(peticion.Segura));
            cabeza = respuesta.Cabeza("close");
            (seguir, sinCuerpo) = (false, false);
        }
        await conexion.Enviar(cabeza, respuesta.LlevaCuerpo && !sinCuerpo ? respuesta.Cuerpo : default);
        return seguir;
    }

    static bool Persistente(Peticion peticion)
    {
        var tokens = (peticion.Cabecera("connection") ?? "").Split(',').Select(t => t.Trim().ToLowerInvariant()).ToList();
        if (tokens.Contains("close"))
            return false;
        return peticion.Version == "HTTP/1.1"
            || tokens.Contains("keep-alive") && peticion.Cabecera("transfer-encoding") is null;
    }
}
