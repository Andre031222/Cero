using System.Net;
using System.Net.Sockets;
using System.Text;

namespace Cero;

sealed class Conexion(Socket socket, TimeSpan espera)
{
    const int Porcion = 64 * 1024;
    const int AvanceMinimo = 1 << 20;
    static readonly TimeSpan UltimaEspera = TimeSpan.FromMilliseconds(100);

    readonly byte[] buffer = new byte[16 * 1024];
    int inicio, fin;
    long limite = long.MaxValue;

    public Socket Socket => socket;
    public string Cliente { get; } = (socket.RemoteEndPoint as IPEndPoint)?.Address.ToString() ?? "";

    public void Plazo(TimeSpan duracion) => limite = Environment.TickCount64 + (long)duracion.TotalMilliseconds;

    async ValueTask<int> Recibir(Memory<byte> destino, TimeSpan tope, CancellationToken apagado = default)
    {
        var resta = Math.Min((long)tope.TotalMilliseconds, limite - Environment.TickCount64);
        if (resta <= 0)
            throw new TimeoutException();
        using var reloj = CancellationTokenSource.CreateLinkedTokenSource(apagado);
        reloj.CancelAfter(TimeSpan.FromMilliseconds(resta));
        try
        {
            return await socket.ReceiveAsync(destino, SocketFlags.None, reloj.Token);
        }
        catch (OperationCanceledException)
        {
            throw new TimeoutException();
        }
    }

    async ValueTask<int> Rellenar(TimeSpan tope, CancellationToken apagado = default)
    {
        if (fin == buffer.Length)
        {
            Buffer.BlockCopy(buffer, inicio, buffer, 0, fin - inicio);
            fin -= inicio;
            inicio = 0;
        }
        var n = await Recibir(buffer.AsMemory(fin), tope, apagado);
        fin += n;
        return n;
    }

    public async ValueTask<string?> Linea(int maximo, int estadoSiLarga) =>
        await Octetos(maximo, estadoSiLarga) is { } linea ? Encoding.Latin1.GetString(linea.Span) : null;

    public async ValueTask<ReadOnlyMemory<byte>?> Octetos(int maximo, int estadoSiLarga)
    {
        var vistos = 0;
        while (true)
        {
            var i = Array.IndexOf(buffer, (byte)'\n', inicio + vistos, fin - inicio - vistos);
            if (i >= 0)
            {
                var largo = i + 1 - inicio;
                if (largo > maximo)
                    throw new Rechazo(estadoSiLarga, "línea demasiado larga");
                if (largo < 2 || buffer[i - 1] != '\r')
                    throw new Rechazo(400, "la línea no termina en CRLF");
                var linea = buffer.AsMemory(inicio, largo - 2);
                inicio = i + 1;
                return linea;
            }
            vistos = fin - inicio;
            if (vistos >= maximo)
                throw new Rechazo(estadoSiLarga, "línea demasiado larga");
            if (await Rellenar(espera) > 0)
                continue;
            if (vistos > 0)
                throw new Rechazo(400, "la conexión se cerró a media línea");
            return null;
        }
    }

    public async ValueTask Leer(Memory<byte> destino)
    {
        var copiados = Math.Min(destino.Length, fin - inicio);
        buffer.AsMemory(inicio, copiados).CopyTo(destino);
        inicio += copiados;
        while (copiados < destino.Length)
        {
            var n = await Recibir(destino[copiados..], espera);
            if (n == 0)
                throw new Rechazo(400, "el cuerpo es más corto de lo anunciado");
            copiados += n;
        }
    }

    public bool Pendiente => fin > inicio || socket.Available > 0;

    public ReadOnlyMemory<byte> Resto()
    {
        var datos = buffer.AsMemory(inicio, fin - inicio).ToArray();
        inicio = fin = 0;
        return datos;
    }

    public async ValueTask<bool> EsPreambulo(ReadOnlyMemory<byte> preambulo)
    {
        var n = 0;
        while (n < preambulo.Length)
        {
            if (fin - inicio <= n && await Rellenar(espera) == 0)
                return false;
            var comparar = Math.Min(fin - inicio, preambulo.Length);
            if (!buffer.AsSpan(inicio, comparar).SequenceEqual(preambulo.Span[..comparar]))
                return false;
            n = comparar;
        }
        inicio += preambulo.Length;
        return true;
    }

    public async ValueTask<bool> Asomar(TimeSpan inactividad, CancellationToken apagado)
    {
        if (fin > inicio)
            return true;
        inicio = fin = 0;
        Plazo(inactividad);
        try
        {
            return await Rellenar(inactividad, apagado) > 0;
        }
        catch (TimeoutException)
        {
            return apagado.IsCancellationRequested && await Asomar(UltimaEspera, default);
        }
    }

    public async ValueTask Enviar(params ReadOnlyMemory<byte>[] partes)
    {
        using var reloj = new CancellationTokenSource(espera);
        var avance = 0;
        try
        {
            foreach (var parte in partes)
                for (var desde = 0; desde < parte.Length;)
                {
                    var n = await socket.SendAsync(parte.Slice(desde, Math.Min(Porcion, parte.Length - desde)),
                                                   SocketFlags.None, reloj.Token);
                    desde += n;
                    avance += n;
                    if (avance >= AvanceMinimo && reloj.TryReset())
                    {
                        reloj.CancelAfter(espera);
                        avance = 0;
                    }
                }
        }
        catch (OperationCanceledException)
        {
            socket.Close(0);
            throw new TimeoutException();
        }
    }

    public async Task Rechazar(Respuesta respuesta, TimeSpan drenaje)
    {
        try
        {
            await Enviar(respuesta.Cabeza("close"), respuesta.LlevaCuerpo ? respuesta.Cuerpo : default);
            socket.Shutdown(SocketShutdown.Send);
            Plazo(drenaje);
            inicio = fin = 0;
            while (await Rellenar(drenaje) > 0)
                inicio = fin = 0;
        }
        catch (Exception fallo) when (fallo is SocketException or TimeoutException or ObjectDisposedException)
        {
        }
    }
}
