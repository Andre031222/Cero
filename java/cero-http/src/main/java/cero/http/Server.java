package cero.http;

import sun.misc.Signal;

import javax.net.ssl.SSLParameters;
import javax.net.ssl.SSLServerSocket;
import java.io.IOException;
import java.io.UncheckedIOException;
import java.net.InetSocketAddress;
import java.net.ServerSocket;
import java.net.Socket;
import java.util.Set;
import java.util.concurrent.ConcurrentHashMap;
import java.util.concurrent.CountDownLatch;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.concurrent.RejectedExecutionException;
import java.util.concurrent.TimeUnit;
import java.util.concurrent.atomic.AtomicInteger;

public final class Server implements AutoCloseable {

    private static final int BUFER_ESCRITURA = 16_384;
    private static final int BUFERES_LIBRES = 64;

    private final ServerOptions options;
    private final ServerSocket socket;
    private final ExecutorService connections;
    private final Watchdog watchdog;
    private final Sessions sessions;
    private final Thread acceptor;
    private final ServerContext context;
    private final AtomicInteger active = new AtomicInteger();
    private final CountDownLatch stopped = new CountDownLatch(1);

    private final Set<Connection> abiertas = ConcurrentHashMap.newKeySet();

    private volatile boolean running = true;

    public static Server start(int port, Handler handler) {
        return start(ServerOptions.builder().port(port).build(), handler, ErrorReporter.standardError());
    }

    public static Server start(ServerOptions options, Handler handler) {
        return start(options, handler, ErrorReporter.standardError());
    }

    public static Server start(ServerOptions options, Handler handler, ErrorReporter reporter) {
        return new Server(options, handler, reporter);
    }

    private Server(ServerOptions options, Handler handler, ErrorReporter reporter) {
        this.options = options;
        this.socket = open(options);
        this.watchdog = new Watchdog(options.handlerTimeoutMillis());
        this.connections = Executors.newVirtualThreadPerTaskExecutor();
        this.sessions = new Sessions(options.sessionTimeoutMillis(), options.sessionStore(),
                options.sessionMaxLifetimeMillis());
        this.context = new ServerContext(options, validado(handler), reporter, watchdog, sessions, () -> running,
                new Reserva(options.readBufferBytes(), BUFERES_LIBRES),
                new Reserva(BUFER_ESCRITURA, BUFERES_LIBRES));
        this.acceptor = Thread.ofPlatform().name("cero-accept").daemon(false).start(this::acceptLoop);
    }

    private static Handler validado(Handler handler) {
        return (request, response) -> {
            if (!Url.caminoValido(request.path())) {
                throw new HttpException(400, "camino mal formado");
            }
            handler.handle(request, response);
        };
    }

    public int port() {
        return socket.getLocalPort();
    }

    public String host() {
        return options.host();
    }

    public boolean secure() {
        return options.secure();
    }

    public int activeConnections() {
        return active.get();
    }

    long buferesPrestados() {
        return context.lectura().prestados() + context.escritura().prestados();
    }

    public boolean running() {
        return running;
    }

    public void await() throws InterruptedException {
        stopped.await();
    }

    public void awaitSigterm() throws InterruptedException {
        Signal.handle(new Signal("TERM"), senal -> Thread.ofPlatform().name("cero-sigterm").daemon(false).start(() -> {
            stop();
            System.exit(0);
        }));
        await();
        connections.awaitTermination(options.shutdownGraceMillis(), TimeUnit.MILLISECONDS);
    }

    public void stop() {
        if (!running) {
            return;
        }
        running = false;
        closeQuietly(socket);
        for (Connection conexion : abiertas) {
            conexion.cerrarSiOciosa();
        }
        connections.shutdown();
        try {
            if (!connections.awaitTermination(options.shutdownGraceMillis(), TimeUnit.MILLISECONDS)) {
                connections.shutdownNow();
            }
            acceptor.join(1_000);
        } catch (InterruptedException interrupted) {
            Thread.currentThread().interrupt();
        } finally {
            watchdog.close();
        }
    }

    @Override
    public void close() {
        stop();
    }

    private static ServerSocket open(ServerOptions options) {
        try {
            ServerSocket opened = options.secure()
                    ? options.tls().getServerSocketFactory().createServerSocket()
                    : new ServerSocket();
            if (opened instanceof SSLServerSocket secure) {
                secure.setUseClientMode(false);
                SSLParameters parametros = secure.getSSLParameters();
                parametros.setApplicationProtocols(options.http2()
                        ? new String[] { "h2", "http/1.1" }
                        : new String[] { "http/1.1" });
                secure.setSSLParameters(parametros);
            }
            opened.setReuseAddress(true);
            opened.bind(new InetSocketAddress(options.host(), options.port()), options.backlog());
            return opened;
        } catch (IOException cause) {
            throw new UncheckedIOException("no se pudo abrir el puerto " + options.port(), cause);
        }
    }

    private void acceptLoop() {
        while (running) {
            Socket client;
            try {
                client = socket.accept();
            } catch (IOException cause) {
                if (!running || socket.isClosed()) {
                    break;
                }
                context.reporter().transport(cause);
                continue;
            }
            if (active.incrementAndGet() > options.maxConnections()) {
                active.decrementAndGet();
                closeQuietly(client);
                continue;
            }
            var conexion = new Connection(client, context, this::soltar);
            abiertas.add(conexion);
            try {
                connections.execute(conexion);
            } catch (RejectedExecutionException rejected) {
                soltar(conexion);
                closeQuietly(client);
            }
        }
        stopped.countDown();
    }

    private void soltar(Connection conexion) {
        abiertas.remove(conexion);
        active.decrementAndGet();
    }

    private static void closeQuietly(AutoCloseable target) {
        try {
            target.close();
        } catch (Exception ignored) {
        }
    }
}
