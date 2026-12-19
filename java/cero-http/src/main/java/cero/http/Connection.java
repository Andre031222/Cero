package cero.http;

import java.io.IOException;
import java.io.OutputStream;
import java.io.PushbackInputStream;
import java.net.InetSocketAddress;
import java.net.Socket;
import java.net.SocketTimeoutException;
import java.nio.charset.StandardCharsets;
import java.util.function.Consumer;
import javax.net.ssl.SSLSocket;

final class Connection implements Runnable, Watchdog.Vigilada {

    private static final byte[] CONTINUE = "HTTP/1.1 100 Continue\r\n\r\n".getBytes(StandardCharsets.ISO_8859_1);

    private final Socket socket;
    private final ServerContext context;
    private final Consumer<Connection> release;

    private volatile long limiteNanos;

    private volatile OutgoingResponse enCurso;

    private volatile boolean ociosa = true;

    private AsciiBuffer head;

    private Ritmo ritmo;

    Connection(Socket socket, ServerContext context, Consumer<Connection> release) {
        this.socket = socket;
        this.context = context;
        this.release = release;
    }

    @Override
    public long limiteNanos() {
        OutgoingResponse respuesta = enCurso;
        if (respuesta == null) {
            return limiteNanos;
        }
        if (respuesta.upgraded()) {
            return respuesta.escrituraHasta();
        }
        long manejador = limiteNanos;
        long escritura = ritmo.hasta();
        return escritura != 0 && (manejador == 0 || escritura - manejador < 0) ? escritura : manejador;
    }

    @Override
    public void run() {
        ServerOptions options = context.options();
        try (Socket open = socket) {
            open.setTcpNoDelay(true);
            open.setSoTimeout(options.idleTimeoutMillis());

            ritmo = new Ritmo(open.getOutputStream(), options.writeTimeoutMillis());
            OutputStream out = new Salida(ritmo, context.escritura());

            if (options.http2() && open instanceof SSLSocket cifrado
                    && "h2".equals(cifrado.getApplicationProtocol())) {
                ociosa = false;
                Http2.servir(open, open.getInputStream(), out, context, remoteAddress(open));
                return;
            }

            var entrada = new PushbackInputStream(open.getInputStream(), Http2.PREAMBULO.length);
            if (options.http2() && Http2.pareceHttp2(entrada)) {
                ociosa = false;
                Http2.servir(open, entrada, out, context, remoteAddress(open));
                return;
            }

            var reader = new ByteReader(entrada, context.lectura());
            var requests = new RequestReader(reader, context);
            head = new AsciiBuffer(512);

            context.watchdog().vigilar(this);
            try {
                serve(requests, reader, out, remoteAddress(open));
            } finally {
                context.watchdog().soltar(this);
            }
        } catch (IOException cause) {
            context.reporter().transport(cause);
        } finally {
            release.accept(this);
        }
    }

    private void serve(RequestReader requests, ByteReader reader, OutputStream out, String remote)
            throws IOException {
        ServerOptions options = context.options();

        for (int served = 0; served < options.maxKeepAliveRequests(); served++) {
            IncomingRequest request;
            try {
                if (!reader.esperar()) {
                    return;
                }
                ociosa = false;
                request = requests.read(remote);
            } catch (SocketTimeoutException timeout) {
                return;
            } catch (HttpException rejected) {
                writeError(out, rejected.status(), rejected.getMessage());
                return;
            }
            if (request == null) {
                return;
            }
            reader.soltarTrasCabeceras();

            if (request.headers().contains("Expect", "100-continue")) {
                out.write(CONTINUE);
                out.flush();
            }

            byte[] ajustes = served == 0 && options.http2() && !(socket instanceof SSLSocket)
                    ? Http2.ajustesDelCambio(request) : null;
            if (ajustes != null && ascender(request, ajustes, reader, out, remote)) {
                return;
            }

            boolean last = served + 1 == options.maxKeepAliveRequests();
            boolean keepAlive = wantsKeepAlive(request) && !last && context.accepting().getAsBoolean();

            var response = new OutgoingResponse(out, request, options, head);
            ritmo.empezar();
            enCurso = response;
            response.source(reader);
            response.keepAlive(keepAlive);

            if (!guarded(request, response, out) || response.upgraded()) {
                return;
            }
            if (response.rechazaCuerpo()) {
                despedir();
                return;
            }
            if (!keepAlive || !drain(request)) {
                return;
            }
            ociosa = !reader.hayDatos();
            if (ociosa && !context.accepting().getAsBoolean()) {
                return;
            }
        }
    }

    private boolean ascender(IncomingRequest request, byte[] ajustes, ByteReader reader, OutputStream out,
                             String remote) throws IOException {
        byte[] cuerpo;
        plazoDelManejador();
        try {
            cuerpo = request.body().readNBytes(Http2.VENTANA_INICIAL + 1);
        } catch (HttpException rechazado) {
            writeError(out, rechazado.status(), rechazado.getMessage());
            return true;
        } finally {
            limiteNanos = 0;
        }
        if (cuerpo.length > Http2.VENTANA_INICIAL) {
            request.anteponer(cuerpo);
            return false;
        }
        Http2.aceptarUpgrade(socket, reader.soltarResto(), out, context, remote, request, ajustes, cuerpo);
        return true;
    }

    private void plazoDelManejador() {
        long limite = System.nanoTime() + context.options().handlerTimeoutMillis() * 1_000_000L;
        limiteNanos = limite == 0 ? 1 : limite;
    }

    boolean cerrarSiOciosa() {
        if (!ociosa) {
            return false;
        }
        try {
            socket.close();
        } catch (IOException ignorado) {
        }
        return true;
    }

    private boolean guarded(IncomingRequest request, OutgoingResponse response, OutputStream out) {
        plazoDelManejador();
        try {
            return dispatch(request, response, out);
        } finally {
            limiteNanos = 0;
        }
    }

    private boolean dispatch(IncomingRequest request, OutgoingResponse response, OutputStream out) {
        try {
            context.handler().handle(request, response);
            response.finish();
            out.flush();
            return true;
        } catch (OutgoingResponse.UncheckedHttpException broken) {
            context.reporter().transport(broken);
            return false;
        } catch (HttpException failed) {
            return recover(response, out, failed.status(), failed.getMessage());
        } catch (Exception failed) {
            context.reporter().handler(request, failed);
            return recover(response, out, 500, "error interno");
        }
    }

    private boolean recover(OutgoingResponse response, OutputStream out, int status, String message) {
        if (response.committed()) {
            return false;
        }
        try {
            response.keepAlive(false);
            response.reset();
            response.status(status);
            response.type("text/plain; charset=utf-8");
            response.send(message == null ? HttpStatus.reason(status) : message);
            out.flush();
        } catch (RuntimeException | IOException ignored) {
            return false;
        }
        return false;
    }

    @Override
    public void abortar() {
        boolean lectorLento = ritmo.hasta() != 0;
        limiteNanos = 0;
        context.reporter().transport(new HttpException(504, lectorLento
                ? "el cliente lee demasiado despacio" : "handler excedió el tiempo límite"));
        try {
            if (lectorLento) {
                socket.setSoLinger(true, 0);
            }
            socket.close();
        } catch (IOException ignored) {
        }
    }

    private void despedir() {
        if (socket instanceof SSLSocket) {
            return;
        }
        try {
            socket.shutdownOutput();
            socket.setSoTimeout(500);
            var entrada = socket.getInputStream();
            byte[] descarte = new byte[8_192];
            long resto = context.options().maxBodyBytes();
            long fin = System.nanoTime() + 2_000_000_000L;
            int leidos;
            while (resto > 0 && System.nanoTime() < fin && (leidos = entrada.read(descarte)) >= 0) {
                resto -= leidos;
            }
        } catch (IOException ignored) {
        }
    }

    private boolean drain(IncomingRequest request) {
        if (request.bodyDrained()) {
            return true;
        }
        try {
            request.drainBody();
            return true;
        } catch (IOException | HttpException cause) {
            return false;
        }
    }

    private void writeError(OutputStream out, int status, String message) {
        try {
            var response = new OutgoingResponse(out, null, context.options(), head);
            response.keepAlive(false);
            response.status(status);
            response.type("text/plain; charset=utf-8");
            response.send(message == null ? HttpStatus.reason(status) : message);
            out.flush();
        } catch (RuntimeException | IOException failed) {
            context.reporter().transport(failed);
        }
    }

    private static boolean wantsKeepAlive(IncomingRequest request) {
        if (request.headers().contains("Connection", "close")) {
            return false;
        }
        if (request.protocol().equals("HTTP/1.0")) {
            return request.headers().contains("Connection", "keep-alive") && !request.headers().has("Transfer-Encoding");
        }
        return true;
    }

    private static String remoteAddress(Socket socket) {
        if (socket.getRemoteSocketAddress() instanceof InetSocketAddress address && address.getAddress() != null) {
            return address.getAddress().getHostAddress();
        }
        return "";
    }
}
