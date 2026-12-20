using System.Buffers.Binary;
using System.Net.Sockets;
using System.Text;
using System.Threading.Channels;

namespace Cero;

static class Http2
{
    public static readonly byte[] Preambulo = "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n"u8.ToArray();

    const byte Data = 0;
    const byte Headers = 1;
    const byte Priority = 2;
    const byte RstStream = 3;
    const byte Settings = 4;
    const byte PushPromise = 5;
    const byte Ping = 6;
    const byte GoAway = 7;
    const byte WindowUpdate = 8;
    const byte Continuation = 9;

    const byte FinFlujo = 0x1;
    const byte Ack = 0x1;
    const byte FinCabeceras = 0x4;
    const byte Relleno = 0x8;
    const byte Prioridad = 0x20;

    const int Trama = 16384;
    const int Lista = 16384;
    const int Flujos = 128;
    const int Ventana = 65535;
    const int Bloque = 65536;
    const int Anulados = 200;
    const int Controles = 1000;
    const int Cortes = 1000;
    const int Vacias = 100;
    const uint Maxima = 0x7FFFFFFF;
    const int Recuerdo = 256;
    const int EnVuelo = 8 << 20;
    const int AvancePorPlazo = 1 << 20;

    static readonly HashSet<string> DeConexion = ["connection", "keep-alive", "proxy-connection", "transfer-encoding", "upgrade"];
    static readonly HashSet<string> Pseudo = [":method", ":scheme", ":path", ":authority"];

    static readonly byte[] AjustesServidor = CrearAjustes();

    static byte[] CrearAjustes()
    {
        var b = new byte[30];
        (ushort Id, uint Valor)[] pares = [(2, 0), (3, Flujos), (4, Ventana), (5, Trama), (6, Lista)];
        for (var i = 0; i < pares.Length; i++)
        {
            BinaryPrimitives.WriteUInt16BigEndian(b.AsSpan(i * 6, 2), pares[i].Id);
            BinaryPrimitives.WriteUInt32BigEndian(b.AsSpan(i * 6 + 2, 4), pares[i].Valor);
        }
        return b;
    }

    static byte[] ArmarTrama(byte tipo, byte banderas, uint flujo, ReadOnlySpan<byte> carga)
    {
        var n = carga.Length;
        var outBuf = new byte[9 + n];
        outBuf[0] = (byte)(n >> 16);
        outBuf[1] = (byte)(n >> 8);
        outBuf[2] = (byte)n;
        outBuf[3] = tipo;
        outBuf[4] = banderas;
        BinaryPrimitives.WriteUInt32BigEndian(outBuf.AsSpan(5, 4), flujo & Maxima);
        carga.CopyTo(outBuf.AsSpan(9));
        return outBuf;
    }

    public static byte[]? Ascenso(Peticion p)
    {
        if (p.Version != "HTTP/1.1" || p.Cuerpo.Length > Ventana)
            return null;
        if (!string.Equals(p.Cabecera("upgrade"), "h2c", StringComparison.OrdinalIgnoreCase))
            return null;
        var conn = p.Cabecera("connection") ?? "";
        var fichas = conn.Split(',').Select(s => s.Trim().ToLowerInvariant()).ToHashSet();
        if (!fichas.Contains("upgrade") || !fichas.Contains("http2-settings"))
            return null;
        var ajuste = p.Cabecera("http2-settings");
        if (string.IsNullOrEmpty(ajuste) || ajuste.Length % 4 == 1)
            return null;
        try
        {
            var normal = ajuste.Replace('-', '+').Replace('_', '/');
            normal = normal.PadRight(normal.Length + ((4 - normal.Length % 4) % 4), '=');
            var crudo = Convert.FromBase64String(normal);
            return crudo.Length % 6 == 0 ? crudo : null;
        }
        catch (FormatException)
        {
            return null;
        }
    }

    static Peticion Ascendida(Peticion p)
    {
        var cab = p.Cabeceras.Where(kv => !DeConexion.Contains(kv.Nombre) && kv.Nombre != "http2-settings").ToArray();
        return new Peticion(p.Verbo, p.Destino, cab, p.Cuerpo, "HTTP/2") { Cliente = p.Cliente, Segura = p.Segura };
    }

    sealed record TramaLeida(byte Tipo, byte Banderas, uint Flujo, byte[] Carga);
    sealed record FalloLectura(Exception Error);
    sealed record FinLectura;
    sealed record Hecha(uint Id, int Tamano, byte[] Bloque, byte[] Cuerpo);

    sealed class FlujoEstado
    {
        public int Entrada = Ventana;
        public long VentanaEnvio;
        public bool Remoto;
        public bool Cabeceras;
        public bool Malformado;
        public uint? Por;
        public Peticion? Peticion;
        public Rechazo? Rechazo;
        public long? Declarado;
        public List<byte> Cuerpo = [];
        public byte[]? Respuesta;
        public int Desde;
        public int Debe;
        public bool Atendiendo;
        public long Limite = long.MaxValue;
    }

    sealed class BloqueEstado(uint id, FlujoEstado flujo, byte[] inicio, bool fin, bool trailers, long hasta)
    {
        public uint Id { get; } = id;
        public FlujoEstado Flujo { get; } = flujo;
        public List<byte> Fragmento { get; } = [.. inicio];
        public bool Fin { get; } = fin;
        public bool Trailers { get; } = trailers;
        public long Hasta { get; } = hasta;
    }

    public static Task Atender(
        Servidor servidor,
        Socket socket,
        string cliente,
        ReadOnlyMemory<byte> resto,
        Peticion? primera,
        byte[]? ajustesInit,
        bool yaPreambulo,
        TimeSpan espera,
        TimeSpan plazoCabecera,
        TimeSpan plazoCuerpo,
        TimeSpan inactividad,
        long maxCuerpo,
        CabecerasSeguridad cabecerasSeg,
        CancellationToken apagado)
    {
        var sesion = new SesionH2(servidor, socket, cliente, resto, primera, ajustesInit, yaPreambulo,
            espera, plazoCabecera, plazoCuerpo, inactividad, maxCuerpo, cabecerasSeg, apagado);
        return sesion.Correr();
    }

    sealed class SesionH2(
        Servidor servidor,
        Socket socket,
        string cliente,
        ReadOnlyMemory<byte> resto,
        Peticion? primera,
        byte[]? ajustesInit,
        bool yaPreambulo,
        TimeSpan espera,
        TimeSpan plazoCabecera,
        TimeSpan plazoCuerpo,
        TimeSpan inactividad,
        long maxCuerpo,
        CabecerasSeguridad cabecerasSeg,
        CancellationToken apagado)
    {
        readonly Hpack.Decodificador hpack = new(4096, Lista);
        readonly Dictionary<uint, FlujoEstado> flujos = [];
        readonly Dictionary<uint, bool> cerrados = [];
        readonly Queue<uint> ordenCerrados = [];
        readonly Channel<object> eventos = Channel.CreateUnbounded<object>();
        readonly SemaphoreSlim escribirMu = new(1, 1);

        byte[] bufferLectura = resto.ToArray();
        int bufPos;
        uint ultimo;
        BloqueEstado? bloque;
        long ventanaConexion = Ventana;
        int recepcion = Ventana;
        long inicial = Ventana;
        long retenido;
        long guardado;
        int huerfanos;
        int anulados;
        int control;
        int cortes;
        int vacias;
        long ociosa = Environment.TickCount64;
        bool cerrando;
        bool apagando;

        public async Task Correr()
        {
            if (primera is not null)
                await EscribirCrudo("HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: h2c\r\n\r\n"u8.ToArray());
            await EscribirTrama(Settings, 0, 0, AjustesServidor);

            var imposible = false;
            if (ajustesInit is not null)
            {
                try
                {
                    AplicarAjustes(ajustesInit);
                }
                catch (FalloH2)
                {
                    imposible = true;
                }
            }

            if (!yaPreambulo && primera is not null)
            {
                if (!await LeerPreambulo())
                {
                    await Romper(Hpack.Protocolo);
                    return;
                }
                if (imposible)
                {
                    await Romper(Hpack.Protocolo);
                    return;
                }
            }

            if (primera is not null && !imposible)
            {
                var p = Ascendida(primera);
                var f = new FlujoEstado
                {
                    VentanaEnvio = inicial,
                    Remoto = true,
                    Cabeceras = true,
                    Peticion = p,
                    Cuerpo = [.. p.Cuerpo],
                };
                guardado += f.Cuerpo.Count;
                flujos[1] = f;
                ultimo = 1;
                AtenderFlujo(1, f);
            }

            using var cts = new CancellationTokenSource();
            var lectora = Task.Run(() => LeerBucle(cts.Token));

            try
            {
                while (!cerrando)
                {
                    await Repartir();
                    if (apagado.IsCancellationRequested && !apagando)
                    {
                        apagando = true;
                        var go = new byte[8];
                        BinaryPrimitives.WriteUInt32BigEndian(go.AsSpan(0, 4), ultimo);
                        BinaryPrimitives.WriteUInt32BigEndian(go.AsSpan(4, 4), Hpack.Ninguno);
                        await EscribirTrama(GoAway, 0, 0, go);
                        if (flujos.Count == 0)
                            break;
                    }

                    var esperaMs = 50;
                    using var tick = new CancellationTokenSource(esperaMs);
                    object? ev = null;
                    try
                    {
                        ev = await eventos.Reader.ReadAsync(tick.Token);
                    }
                    catch (OperationCanceledException)
                    {
                    }

                    if (ev is FinLectura)
                    {
                        Despedir();
                        return;
                    }
                    if (ev is FalloLectura fl)
                    {
                        if (fl.Error is FalloH2 fh)
                            await Romper(fh.Codigo);
                        else
                            Despedir();
                        return;
                    }
                    if (ev is TramaLeida tr)
                    {
                        try
                        {
                            await Procesar(tr);
                        }
                        catch (FalloH2 fh)
                        {
                            await Romper(fh.Codigo);
                            return;
                        }
                    }
                    else if (ev is Hecha h)
                    {
                        guardado -= h.Tamano;
                        if (!flujos.ContainsKey(h.Id))
                            huerfanos--;
                        else
                        {
                            try
                            {
                                await Contestado(h);
                            }
                            catch (FalloH2 fh)
                            {
                                await Romper(fh.Codigo);
                                return;
                            }
                        }
                    }

                    var ahora = Environment.TickCount64;
                    if (bloque is not null && ahora >= bloque.Hasta)
                    {
                        await Romper(Hpack.Calma);
                        return;
                    }
                    var enMarcha = false;
                    foreach (var (id, f) in flujos.ToArray())
                    {
                        if (ahora >= f.Limite)
                        {
                            if (f.Respuesta is null)
                                await Rehusar(id, 408);
                            else
                                await Cancelar(id, Hpack.Cancelado);
                        }
                        else if (f.Respuesta is not null || f.Atendiendo)
                            enMarcha = true;
                    }
                    if (enMarcha)
                        ociosa = ahora;
                    else if (ahora >= ociosa + (long)inactividad.TotalMilliseconds)
                    {
                        await Romper(Hpack.Ninguno);
                        return;
                    }
                }
            }
            finally
            {
                cts.Cancel();
                Despedir();
                try
                {
                    await lectora;
                }
                catch
                {
                }
            }
        }

        async Task<bool> LeerExacto(Memory<byte> dst, CancellationToken ct)
        {
            var leidos = 0;
            if (bufPos < bufferLectura.Length)
            {
                var disp = Math.Min(dst.Length, bufferLectura.Length - bufPos);
                bufferLectura.AsMemory(bufPos, disp).CopyTo(dst);
                bufPos += disp;
                leidos += disp;
                if (bufPos == bufferLectura.Length)
                {
                    bufferLectura = [];
                    bufPos = 0;
                }
            }
            while (leidos < dst.Length)
            {
                var n = await socket.ReceiveAsync(dst[leidos..], SocketFlags.None, ct);
                if (n == 0)
                    return false;
                leidos += n;
            }
            return true;
        }

        async Task<bool> LeerPreambulo()
        {
            var buf = new byte[Preambulo.Length];
            using var ct = new CancellationTokenSource(plazoCabecera);
            try
            {
                if (!await LeerExacto(buf, ct.Token))
                    return false;
                return buf.AsSpan().SequenceEqual(Preambulo);
            }
            catch
            {
                return false;
            }
        }

        async Task LeerBucle(CancellationToken ct)
        {
            var cab = new byte[9];
            try
            {
                while (!ct.IsCancellationRequested)
                {
                    if (!await LeerExacto(cab, ct))
                    {
                        eventos.Writer.TryWrite(new FinLectura());
                        return;
                    }
                    var largo = (cab[0] << 16) | (cab[1] << 8) | cab[2];
                    if (largo > Trama)
                    {
                        eventos.Writer.TryWrite(new FalloLectura(new FalloH2(Hpack.Tamano, "trama mayor que el máximo anunciado")));
                        return;
                    }
                    var carga = largo > 0 ? new byte[largo] : [];
                    if (largo > 0 && !await LeerExacto(carga, ct))
                    {
                        eventos.Writer.TryWrite(new FinLectura());
                        return;
                    }
                    var flujo = BinaryPrimitives.ReadUInt32BigEndian(cab.AsSpan(5, 4)) & Maxima;
                    eventos.Writer.TryWrite(new TramaLeida(cab[3], cab[4], flujo, carga));
                }
            }
            catch (Exception ex)
            {
                eventos.Writer.TryWrite(new FalloLectura(ex));
            }
        }

        async Task EscribirCrudo(ReadOnlyMemory<byte> datos)
        {
            await escribirMu.WaitAsync();
            try
            {
                using var ct = new CancellationTokenSource(espera);
                for (var i = 0; i < datos.Length;)
                {
                    var n = await socket.SendAsync(datos[i..], SocketFlags.None, ct.Token);
                    i += n;
                }
            }
            catch
            {
            }
            finally
            {
                escribirMu.Release();
            }
        }

        Task EscribirTrama(byte tipo, byte banderas, uint flujo, ReadOnlySpan<byte> carga) =>
            EscribirCrudo(ArmarTrama(tipo, banderas, flujo, carga));

        async Task Romper(uint codigo)
        {
            var carga = new byte[8];
            BinaryPrimitives.WriteUInt32BigEndian(carga.AsSpan(0, 4), ultimo);
            BinaryPrimitives.WriteUInt32BigEndian(carga.AsSpan(4, 4), codigo);
            await EscribirTrama(GoAway, 0, 0, carga);
            Despedir();
        }

        void Despedir()
        {
            foreach (var id in flujos.Keys.ToArray())
                Olvidar(id, true);
            cerrando = true;
            bloque = null;
        }

        void SinTrabajo()
        {
            control++;
            if (control > Controles)
                throw new FalloH2(Hpack.Calma, "demasiadas tramas de control");
        }

        void Vacia()
        {
            vacias++;
            if (vacias > Vacias)
                throw new FalloH2(Hpack.Calma, "demasiadas tramas vacías");
        }

        async Task Procesar(TramaLeida t)
        {
            if (bloque is not null && (t.Tipo != Continuation || t.Flujo != bloque.Id))
                throw new FalloH2(Hpack.Protocolo, "trama por medio de un bloque de cabeceras");
            if (t.Tipo is Data or Headers or Continuation)
                ociosa = Environment.TickCount64;
            switch (t.Tipo)
            {
                case Data:
                    await Datos(t.Banderas, t.Flujo, t.Carga);
                    break;
                case Headers:
                    await Cabeceras(t.Banderas, t.Flujo, t.Carga);
                    break;
                case Priority:
                    await PrioridadTrama(t.Flujo, t.Carga);
                    break;
                case RstStream:
                    Anulado(t.Flujo, t.Carga);
                    break;
                case Settings:
                    await Ajustes(t.Banderas, t.Flujo, t.Carga);
                    break;
                case PushPromise:
                    throw new FalloH2(Hpack.Protocolo, "PUSH_PROMISE de un cliente");
                case Ping:
                    await PingTrama(t.Banderas, t.Flujo, t.Carga);
                    break;
                case GoAway:
                    if (t.Flujo != 0)
                        throw new FalloH2(Hpack.Protocolo, "GOAWAY sobre un flujo");
                    break;
                case WindowUpdate:
                    await Credito(t.Flujo, t.Carga);
                    break;
                case Continuation:
                    await Continuacion(t.Banderas, t.Carga);
                    break;
                default:
                    SinTrabajo();
                    break;
            }
        }

        async Task Ajustes(byte banderas, uint flujo, byte[] carga)
        {
            if (flujo != 0)
                throw new FalloH2(Hpack.Protocolo, "SETTINGS sobre un flujo");
            if ((banderas & Ack) != 0)
            {
                if (carga.Length != 0)
                    throw new FalloH2(Hpack.Tamano, "SETTINGS con ACK y carga");
                return;
            }
            if (carga.Length % 6 != 0)
                throw new FalloH2(Hpack.Tamano, "SETTINGS no múltiplo de 6");
            SinTrabajo();
            AplicarAjustes(carga);
            await EscribirTrama(Settings, Ack, 0, []);
        }

        void AplicarAjustes(byte[] carga)
        {
            for (var i = 0; i < carga.Length; i += 6)
            {
                var id = BinaryPrimitives.ReadUInt16BigEndian(carga.AsSpan(i, 2));
                var val = BinaryPrimitives.ReadUInt32BigEndian(carga.AsSpan(i + 2, 4));
                switch (id)
                {
                    case 2:
                        if (val > 1)
                            throw new FalloH2(Hpack.Protocolo, "ENABLE_PUSH inválido");
                        break;
                    case 4:
                        if (val > Maxima)
                            throw new FalloH2(Hpack.ControlDeFlujo, "ventana inicial imposible");
                        var delta = (long)val - inicial;
                        foreach (var f in flujos.Values)
                            if (f.VentanaEnvio + delta > Maxima)
                                throw new FalloH2(Hpack.ControlDeFlujo, "la ventana inicial desborda");
                        foreach (var f in flujos.Values)
                            f.VentanaEnvio += delta;
                        inicial = val;
                        break;
                    case 5:
                        if (val < Trama || val > 0xFFFFFF)
                            throw new FalloH2(Hpack.Protocolo, "MAX_FRAME_SIZE fuera de rango");
                        break;
                }
            }
        }

        async Task PingTrama(byte banderas, uint flujo, byte[] carga)
        {
            if (flujo != 0)
                throw new FalloH2(Hpack.Protocolo, "PING sobre un flujo");
            if (carga.Length != 8)
                throw new FalloH2(Hpack.Tamano, "PING no mide 8");
            if ((banderas & Ack) != 0)
                return;
            SinTrabajo();
            await EscribirTrama(Ping, Ack, 0, carga);
        }

        async Task Credito(uint id, byte[] carga)
        {
            if (carga.Length != 4)
                throw new FalloH2(Hpack.Tamano, "WINDOW_UPDATE no mide 4");
            var inc = (long)(BinaryPrimitives.ReadUInt32BigEndian(carga) & Maxima);
            if (id == 0 && inc == 0)
                throw new FalloH2(Hpack.Protocolo, "incremento cero en conexión");
            if (id > ultimo || (id != 0 && id % 2 == 0))
                throw new FalloH2(Hpack.Protocolo, "WINDOW_UPDATE en flujo inexistente");
            SinTrabajo();
            if (id == 0)
            {
                if (ventanaConexion + inc > Maxima)
                    throw new FalloH2(Hpack.ControlDeFlujo, "ventana de conexión desbordada");
                ventanaConexion += inc;
                return;
            }
            if (inc == 0)
            {
                await Cortar(id, Hpack.Protocolo);
                return;
            }
            if (!flujos.TryGetValue(id, out var f))
                return;
            if (f.VentanaEnvio + inc > Maxima)
            {
                await Cortar(id, Hpack.ControlDeFlujo);
                return;
            }
            f.VentanaEnvio += inc;
        }

        async Task PrioridadTrama(uint id, byte[] carga)
        {
            if (id == 0)
                throw new FalloH2(Hpack.Protocolo, "PRIORITY sobre la conexión");
            if (carga.Length != 5)
                throw new FalloH2(Hpack.Tamano, "PRIORITY no mide 5");
            SinTrabajo();
            var dep = BinaryPrimitives.ReadUInt32BigEndian(carga.AsSpan(0, 4)) & Maxima;
            if (dep == id)
                await Cortar(id, Hpack.Protocolo);
        }

        void Anulado(uint id, byte[] carga)
        {
            if (id == 0)
                throw new FalloH2(Hpack.Protocolo, "RST_STREAM sobre la conexión");
            if (carga.Length != 4)
                throw new FalloH2(Hpack.Tamano, "RST_STREAM no mide 4");
            if (id > ultimo || id % 2 == 0)
                throw new FalloH2(Hpack.Protocolo, "RST_STREAM en flujo inexistente");
            if (flujos.ContainsKey(id))
                Olvidar(id, false);
            anulados++;
            if (anulados > Anulados)
                throw new FalloH2(Hpack.Calma, "demasiados flujos anulados");
        }

        static ReadOnlySpan<byte> Recortar(byte tipo, byte banderas, byte[] carga)
        {
            var desde = 0;
            var relleno = 0;
            if ((banderas & Relleno) != 0)
            {
                if (carga.Length == 0)
                    throw new FalloH2(Hpack.Protocolo, "relleno declarado y carga vacía");
                relleno = carga[0];
                desde = 1;
            }
            if (tipo == Headers && (banderas & Prioridad) != 0)
                desde += 5;
            if (desde + relleno > carga.Length)
                throw new FalloH2(Hpack.Protocolo, "relleno mayor que la carga");
            return carga.AsSpan(desde, carga.Length - desde - relleno);
        }

        async Task Cabeceras(byte banderas, uint id, byte[] carga)
        {
            if (id == 0)
                throw new FalloH2(Hpack.Protocolo, "HEADERS sobre el flujo 0");
            if (id % 2 == 0)
                throw new FalloH2(Hpack.Protocolo, "HEADERS sobre un flujo par");
            var frag = Recortar(Headers, banderas, carga).ToArray();
            var fin = (banderas & FinFlujo) != 0;
            flujos.TryGetValue(id, out var f);
            var trailers = f is not null && !f.Remoto && f.Cabeceras;
            if (trailers && !fin)
                throw new FalloH2(Hpack.Protocolo, "segundo bloque de cabeceras sin fin de flujo");
            if (f is not null && f.Remoto)
            {
                f.Malformado = true;
                f.Por = Hpack.FlujoCerrado;
            }
            f ??= Abrir(id, banderas, carga);
            if (frag.Length == 0 && (banderas & FinCabeceras) == 0)
                Vacia();
            var b = new BloqueEstado(id, f, frag, fin, trailers, Environment.TickCount64 + (long)plazoCabecera.TotalMilliseconds);
            if ((banderas & FinCabeceras) != 0)
                await TerminarBloque(b);
            else
                bloque = b;
        }

        FlujoEstado Abrir(uint id, byte banderas, byte[] carga)
        {
            if (cerrados.TryGetValue(id, out var nuestro))
            {
                if (!nuestro)
                    throw new FalloH2(Hpack.FlujoCerrado, "cabeceras sobre flujo cerrado");
                return new FlujoEstado { Malformado = true, Por = null };
            }
            if (id <= ultimo)
                throw new FalloH2(Hpack.Protocolo, "id de flujo no avanza");
            var f = new FlujoEstado { VentanaEnvio = inicial };
            if (apagando || flujos.Count + huerfanos >= Flujos)
            {
                f.Malformado = true;
                f.Por = Hpack.Rechazado;
            }
            else
                control = 0;
            if ((banderas & Prioridad) != 0)
            {
                var desde = (banderas & Relleno) != 0 ? 1 : 0;
                if (carga.Length >= desde + 4 && (BinaryPrimitives.ReadUInt32BigEndian(carga.AsSpan(desde, 4)) & Maxima) == id)
                {
                    f.Malformado = true;
                    f.Por = Hpack.Protocolo;
                }
            }
            ultimo = id;
            flujos[id] = f;
            return f;
        }

        async Task Continuacion(byte banderas, byte[] carga)
        {
            var b = bloque ?? throw new FalloH2(Hpack.Protocolo, "CONTINUATION sin HEADERS");
            b.Fragmento.AddRange(carga);
            if (b.Fragmento.Count > Bloque)
                throw new FalloH2(Hpack.Calma, "bloque de cabeceras sin fin");
            if ((banderas & FinCabeceras) == 0)
            {
                if (carga.Length == 0)
                    Vacia();
                return;
            }
            bloque = null;
            await TerminarBloque(b);
        }

        async Task TerminarBloque(BloqueEstado b)
        {
            var campos = hpack.Decodificar([.. b.Fragmento]);
            var (id, f) = (b.Id, b.Flujo);
            if (!flujos.TryGetValue(id, out var cur) || cur != f)
                return;
            if (f.Malformado)
            {
                if (f.Por is { } codigo)
                    await Cortar(id, codigo);
                return;
            }
            if (b.Trailers)
            {
                if (campos.Any(c => !EsNombreH2(c.Nombre) || DeConexion.Contains(c.Nombre)))
                    await Cortar(id, Hpack.Protocolo);
                else
                    await Completo(id, f);
                return;
            }
            if (!ValidarCampos(campos, out var declarado))
            {
                await Cortar(id, Hpack.Protocolo);
                return;
            }
            f.Cabeceras = true;
            f.Declarado = declarado;
            var (pet, rech) = PeticionDe(campos, cliente);
            f.Peticion = pet;
            f.Rechazo = rech;
            if (b.Fin)
            {
                await Completo(id, f);
                return;
            }
            var tope = pet is not null ? servidor.LimiteDe(servidor.Resolver(pet)) : maxCuerpo;
            if (declarado is { } d && d > tope)
            {
                await Rehusar(id, 413);
                return;
            }
            f.Limite = Environment.TickCount64 + (long)plazoCuerpo.TotalMilliseconds;
        }

        async Task Datos(byte banderas, uint id, byte[] carga)
        {
            if (id == 0)
                throw new FalloH2(Hpack.Protocolo, "DATA sobre el flujo 0");
            if (carga.Length > recepcion)
                throw new FalloH2(Hpack.ControlDeFlujo, "ventana de conexión excedida");
            recepcion = await Reponer(0, recepcion - carga.Length);
            var fin = (banderas & FinFlujo) != 0;
            var datos = Recortar(Data, banderas, carga);
            if (carga.Length == 0 && !fin)
                Vacia();
            if (!flujos.TryGetValue(id, out var f))
            {
                if (id > ultimo)
                    throw new FalloH2(Hpack.Protocolo, "DATA sobre flujo inexistente");
                if (!cerrados.GetValueOrDefault(id, false))
                    await Cortar(id, Hpack.FlujoCerrado);
                return;
            }
            if (f.Remoto)
            {
                await Cortar(id, Hpack.FlujoCerrado);
                return;
            }
            if (carga.Length > f.Entrada)
                throw new FalloH2(Hpack.ControlDeFlujo, "ventana de flujo excedida");
            f.Entrada -= carga.Length;
            var total = (long)f.Cuerpo.Count + datos.Length;
            var tope = f.Peticion is not null ? servidor.LimiteDe(servidor.Resolver(f.Peticion)) : maxCuerpo;
            if (f.Declarado is { } dec && total > dec)
                await Cortar(id, Hpack.Protocolo);
            else if (total > tope)
                await Rehusar(id, 413);
            else if (guardado + datos.Length > EnVuelo)
                await Rehusar(id, 503);
            else
            {
                f.Cuerpo.AddRange(datos);
                guardado += datos.Length;
                if (fin)
                    await Completo(id, f);
                else
                    f.Entrada = await Reponer(id, f.Entrada);
            }
        }

        async Task<int> Reponer(uint id, int ventana)
        {
            if (ventana >= Ventana / 2)
                return ventana;
            var carga = new byte[4];
            BinaryPrimitives.WriteUInt32BigEndian(carga, (uint)(Ventana - ventana));
            await EscribirTrama(WindowUpdate, 0, id, carga);
            return Ventana;
        }

        async Task Completo(uint id, FlujoEstado f)
        {
            f.Remoto = true;
            f.Limite = long.MaxValue;
            if (f.Declarado is { } dec && f.Cuerpo.Count != dec)
            {
                await Cortar(id, Hpack.Protocolo);
                return;
            }
            if (f.Rechazo is { } rech)
            {
                await Rehusar(id, rech.Estado);
                return;
            }
            f.Peticion!.Cuerpo = [.. f.Cuerpo];
            AtenderFlujo(id, f);
        }

        void AtenderFlujo(uint id, FlujoEstado f)
        {
            f.Atendiendo = true;
            var p = f.Peticion!;
            _ = Task.Run(async () =>
            {
                try
                {
                    var r = await servidor.Responder(p);
                    var (bl, cuerpo) = Preparar(r, p.Verbo == "HEAD");
                    eventos.Writer.TryWrite(new Hecha(id, p.Cuerpo.Length, bl, cuerpo));
                }
                catch
                {
                    var r = Limitador.ConCabeceras(Respuesta.Texto("error interno", 500), cabecerasSeg.Para(false));
                    var (bl, cuerpo) = Preparar(r, p.Verbo == "HEAD");
                    eventos.Writer.TryWrite(new Hecha(id, p.Cuerpo.Length, bl, cuerpo));
                }
            });
        }

        async Task Contestado(Hecha h)
        {
            if (!flujos.TryGetValue(h.Id, out var f))
                return;
            f.Atendiendo = false;
            f.Cuerpo = [];
            if (h.Cuerpo.Length > 0 && retenido > 0 && retenido + h.Cuerpo.Length > EnVuelo)
                throw new FalloH2(Hpack.Calma, "presupuesto de respuestas en vuelo excedido");
            await EnviarCabeceras(h.Id, h.Bloque, h.Cuerpo.Length == 0);
            if (h.Cuerpo.Length == 0)
            {
                Olvidar(h.Id, false);
                return;
            }
            f.Respuesta = h.Cuerpo;
            f.Desde = 0;
            f.Debe = Math.Min(h.Cuerpo.Length, AvancePorPlazo);
            f.Limite = Environment.TickCount64 + (long)espera.TotalMilliseconds;
            retenido += h.Cuerpo.Length;
        }

        async Task EnviarCabeceras(uint id, byte[] bl, bool fin)
        {
            if (bl.Length == 0)
            {
                await EscribirTrama(Headers, (byte)(FinCabeceras | (fin ? FinFlujo : 0)), id, []);
                return;
            }
            for (var i = 0; i < bl.Length; i += Trama)
            {
                var len = Math.Min(Trama, bl.Length - i);
                var tipo = i == 0 ? Headers : Continuation;
                byte banderas = 0;
                if (fin && i == 0)
                    banderas |= FinFlujo;
                if (i + len == bl.Length)
                    banderas |= FinCabeceras;
                await EscribirTrama(tipo, banderas, id, bl.AsSpan(i, len));
            }
        }

        async Task Rehusar(uint id, int estado)
        {
            if (!flujos.TryGetValue(id, out var f))
                return;
            var r = Limitador.ConCabeceras(Respuesta.Vacia(estado), cabecerasSeg.Para(false));
            await EnviarCabeceras(id, Hpack.Codificar(Campos(r)), true);
            if (f.Remoto)
                Olvidar(id, false);
            else
                await Cancelar(id, Hpack.Ninguno);
        }

        async Task Cortar(uint id, uint codigo)
        {
            await Cancelar(id, codigo);
            cortes++;
            if (cortes > Cortes)
                throw new FalloH2(Hpack.Calma, "demasiados flujos cortados");
        }

        async Task Cancelar(uint id, uint codigo)
        {
            var carga = new byte[4];
            BinaryPrimitives.WriteUInt32BigEndian(carga, codigo);
            await EscribirTrama(RstStream, 0, id, carga);
            Olvidar(id, true);
        }

        void Olvidar(uint id, bool nuestro)
        {
            if (flujos.Remove(id, out var f))
            {
                if (f.Respuesta is not null)
                    retenido -= f.Respuesta.Length - f.Desde;
                if (f.Atendiendo)
                    huerfanos++;
                else
                    guardado -= f.Cuerpo.Count;
            }
            if (!cerrados.ContainsKey(id))
            {
                ordenCerrados.Enqueue(id);
                if (ordenCerrados.Count > Recuerdo)
                    cerrados.Remove(ordenCerrados.Dequeue());
            }
            cerrados[id] = nuestro;
        }

        async Task Repartir()
        {
            while (ventanaConexion > 0)
            {
                var movido = false;
                foreach (var (id, f) in flujos.ToArray())
                {
                    if (f.Respuesta is null || f.VentanaEnvio <= 0)
                        continue;
                    var resta = f.Respuesta.Length - f.Desde;
                    var n = (int)Math.Min(resta, Math.Min(f.VentanaEnvio, Math.Min(ventanaConexion, Trama)));
                    var fin = n == resta;
                    await EscribirTrama(Data, fin ? FinFlujo : (byte)0, id, f.Respuesta.AsSpan(f.Desde, n));
                    f.Desde += n;
                    f.VentanaEnvio -= n;
                    ventanaConexion -= n;
                    retenido -= n;
                    control = 0;
                    movido = true;
                    if (fin)
                        Olvidar(id, false);
                    else
                    {
                        f.Debe -= n;
                        if (f.Debe <= 0)
                        {
                            f.Debe = Math.Min(resta - n, AvancePorPlazo);
                            f.Limite = Environment.TickCount64 + (long)espera.TotalMilliseconds;
                        }
                    }
                    if (ventanaConexion <= 0)
                        break;
                }
                if (!movido)
                    break;
            }
        }
    }

    static (byte[] Bloque, byte[] Cuerpo) Preparar(Respuesta r, bool sinCuerpo)
    {
        var vacia = sinCuerpo || r.Estado is 204 or 304;
        var bl = Hpack.Codificar(Campos(r));
        return (bl, vacia ? [] : r.Cuerpo);
    }

    static List<(string Nombre, string Valor)> Campos(Respuesta r)
    {
        List<(string, string)> lista =
        [
            (":status", r.Estado.ToString()),
            ("date", DateTime.UtcNow.ToString("r")),
        ];
        foreach (var (nombre, valor) in r.Cabeceras)
        {
            var bajo = nombre.ToLowerInvariant();
            if (!DeConexion.Contains(bajo) && bajo != "content-length")
                lista.Add((bajo, valor));
        }
        if (r.Estado is not (204 or 304))
            lista.Add(("content-length", r.Cuerpo.Length.ToString()));
        return lista;
    }

    static bool EsNombreH2(string s)
    {
        if (s.Length == 0)
            return false;
        foreach (var c in s)
        {
            if (c is >= 'A' and <= 'Z' || c <= ' ' || c >= 0x7f || "(),/:;<=>?@[\\]{}".Contains(c))
                return false;
        }
        return true;
    }

    static bool ValidarCampos(List<(string Nombre, string Valor)> campos, out long? declarado)
    {
        declarado = null;
        Dictionary<string, string> pseudo = [];
        var normal = false;
        List<string> largos = [];
        var hosts = 0;
        foreach (var (nombre, valor) in campos)
        {
            if (valor.Any(c => c is < ' ' and not '\t' or '\x7f') || valor.StartsWith(' ') || valor.EndsWith(' ') || valor.StartsWith('\t') || valor.EndsWith('\t'))
                return false;
            if (nombre.StartsWith(':'))
            {
                if (normal || pseudo.ContainsKey(nombre) || !Pseudo.Contains(nombre))
                    return false;
                pseudo[nombre] = valor;
                continue;
            }
            normal = true;
            if (!EsNombreH2(nombre) || DeConexion.Contains(nombre))
                return false;
            if (nombre == "te" && valor.Trim(' ', '\t') != "trailers")
                return false;
            if (nombre == "content-length")
                largos.Add(valor);
            if (nombre == "host")
                hosts++;
        }
        if (!pseudo.ContainsKey(":method") || !pseudo.ContainsKey(":scheme") || !pseudo.TryGetValue(":path", out var path) || path.Length == 0 || hosts > 1)
            return false;
        if (largos.Count == 0)
            return true;
        long? primero = null;
        foreach (var l in largos)
        {
            if (l.Length == 0 || !l.All(c => c is >= '0' and <= '9') || !long.TryParse(l, out var n))
                return false;
            if (primero is null)
                primero = n;
            else if (primero != n)
                return false;
        }
        declarado = primero;
        return true;
    }

    static (Peticion? Peticion, Rechazo? Rechazo) PeticionDe(List<(string Nombre, string Valor)> campos, string cliente)
    {
        Dictionary<string, string> pseudo = [];
        List<(string Nombre, string Valor)> cabeceras = [];
        List<string> galletas = [];
        foreach (var (nombre, valor) in campos)
        {
            if (nombre.StartsWith(':'))
                pseudo[nombre] = valor;
            else if (nombre == "cookie")
                galletas.Add(valor);
            else
                cabeceras.Add((nombre, valor));
        }
        if (galletas.Count > 0)
            cabeceras.Add(("cookie", string.Join("; ", galletas)));
        if (pseudo.TryGetValue(":authority", out var auth))
        {
            cabeceras.RemoveAll(c => c.Nombre == "host");
            cabeceras.Add(("host", auth));
        }
        var verbo = pseudo[":method"];
        var destino = pseudo[":path"];
        try
        {
            if (!Http1.EsToken(verbo))
                return (null, new Rechazo(400, "método mal formado"));
            if (!Http1.Metodos.Contains(verbo))
                return (null, new Rechazo(501, "método no implementado"));
            var (origen, autoridad) = Http1.Destino(verbo, destino);
            if (autoridad is not null && !pseudo.ContainsKey(":authority"))
            {
                cabeceras.RemoveAll(c => c.Nombre == "host");
                cabeceras.Add(("host", autoridad));
            }
            return (new Peticion(verbo, origen, cabeceras, [], "HTTP/2") { Cliente = cliente }, null);
        }
        catch (Rechazo r)
        {
            return (null, r);
        }
    }
}
