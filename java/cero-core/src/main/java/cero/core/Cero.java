package cero.core;

import cero.http.ErrorReporter;
import cero.http.Handler;
import cero.http.Server;
import cero.http.ServerOptions;

import java.util.ArrayList;
import java.util.List;
import java.util.Map;
import java.util.function.Consumer;

public final class Cero {

    private final Router router = new Router();
    private final Registry registry = new Registry();
    private final List<Middleware> middleware = new ArrayList<>();

    private Config config = Config.empty();
    private Authenticator authenticator;
    private ErrorReporter reporter = ErrorReporter.standardError();
    private ServerOptions options = ServerOptions.defaults();
    private boolean portSet;
    private boolean hostSet;
    private Handler fallback;
    private boolean banner = true;
    private Idempotencia idempotencia;

    private Cero() {
    }

    public static Cero app() {
        return new Cero();
    }

    @Deprecated(since = "0.9.0")
    public static Server run(int port, Class<?>... controllers) {
        return app().port(port).controllers(controllers).start();
    }

    private Messages messages;

    public Cero config(Config value) {
        config = value;
        options = applyConfig(options, value);
        registry.add(Config.class, value);
        return this;
    }

    public Cero loadConfig() {
        return config(Config.load());
    }

    public Cero options(ServerOptions value) {
        options = value;
        portSet = true;
        hostSet = true;
        return this;
    }

    public Cero port(int value) {
        options = options.toBuilder().port(value).build();
        portSet = true;
        return this;
    }

    public Cero host(String value) {
        options = options.toBuilder().host(value).build();
        hostSet = true;
        return this;
    }

    public Cero controllers(Class<?>... types) {
        for (Class<?> type : types) {
            router.register(type);
        }
        return this;
    }

    public Cero get(String pattern, Endpoint endpoint) {
        router.get(pattern, endpoint);
        return this;
    }

    public Cero post(String pattern, Endpoint endpoint) {
        router.post(pattern, endpoint);
        return this;
    }

    public Cero put(String pattern, Endpoint endpoint) {
        router.put(pattern, endpoint);
        return this;
    }

    public Cero patch(String pattern, Endpoint endpoint) {
        router.patch(pattern, endpoint);
        return this;
    }

    public Cero delete(String pattern, Endpoint endpoint) {
        router.delete(pattern, endpoint);
        return this;
    }

    public Cero aviso(String camino, String secreto, Endpoint accion) {
        return aviso(camino, Firma.de(secreto), accion);
    }

    public Cero aviso(String camino, Firma firma, Endpoint accion) {
        router.post(camino, new Aviso(firma, accion));
        return this;
    }

    public Cero idempotente() {
        return idempotente(Idempotencia.enMemoria());
    }

    public Cero idempotente(Idempotencia almacen) {
        idempotencia = almacen;
        return this;
    }

    @Deprecated(since = "0.9.0")
    public Cero routes(Consumer<Router> definition) {
        definition.accept(router);
        return this;
    }

    public Cero service(Object instance) {
        registry.add(instance);
        return this;
    }

    public <T> Cero service(Class<?> contract, T instance) {
        registry.add(contract, instance);
        return this;
    }

    public Cero use(Middleware step) {
        middleware.add(step);
        return this;
    }

    public Cero authenticator(Authenticator value) {
        authenticator = value;
        return this;
    }

    public Cero reporter(ErrorReporter value) {
        reporter = value;
        return this;
    }

    public Cero fallback(Handler value) {
        fallback = value;
        return this;
    }

    public Cero health(Health checks) {
        router.get("/cero/vivo", checks.liveEndpoint());
        router.get("/cero/listo", checks.readyEndpoint());
        return this;
    }

    public Cero messages(Messages value) {
        messages = value;
        return this;
    }

    public Cero quiet() {
        banner = false;
        return this;
    }

    public Router router() {
        return router;
    }

    public Registry registry() {
        return registry;
    }

    public Config configuration() {
        return config;
    }

    public Handler handler() {
        return new Dispatcher(router, registry, middleware, authenticator, messages, fallback, idempotencia,
                options.handlerTimeoutMillis());
    }

    public void listen() {
        Server server = escuchando(System.getenv());
        try {
            server.awaitSigterm();
        } catch (InterruptedException interrupted) {
            server.stop();
            Thread.currentThread().interrupt();
        }
    }

    Server escuchando(Map<String, String> entorno) {
        ServerOptions.Builder corto = options.toBuilder();
        if (!hostSet) {
            corto.host("127.0.0.1");
        }
        if (!portSet) {
            corto.port(ServerOptions.portFrom(entorno.get("PUERTO")));
        }
        options = corto.build();
        return start();
    }

    public Server start() {
        long began = System.nanoTime();
        Handler handler = handler();
        config.revisarEntorno();

        Server server = Server.start(options, handler, reporter);
        if (banner) {
            long millis = (System.nanoTime() - began) / 1_000_000;
            System.out.printf("cero · %s://%s:%d · %d rutas · %d ms%n",
                    options.secure() ? "https" : "http", options.host(), server.port(),
                    router.size(), millis);
        }
        return server;
    }

    private ServerOptions applyConfig(ServerOptions current, Config config) {
        ServerOptions.Builder builder = current.toBuilder();
        if (config.has("server.port")) {
            builder.port(config.getInt("server.port", current.port()));
            portSet = true;
        }
        if (config.has("server.host")) {
            builder.host(config.get("server.host"));
            hostSet = true;
        }
        if (config.has("server.maxConnections")) {
            builder.maxConnections(config.getInt("server.maxConnections", current.maxConnections()));
        }
        if (config.has("server.maxBodyBytes")) {
            builder.maxBodyBytes(config.getLong("server.maxBodyBytes", current.maxBodyBytes()));
        }
        if (config.has("server.idleTimeoutMillis")) {
            builder.idleTimeoutMillis(config.getInt("server.idleTimeoutMillis", current.idleTimeoutMillis()));
        }
        if (config.has("server.behindProxy")) {
            builder.behindProxy(config.getBoolean("server.behindProxy", false));
        }
        if (config.has("server.handlerTimeoutMillis")) {
            builder.handlerTimeoutMillis(config.getInt("server.handlerTimeoutMillis",
                    current.handlerTimeoutMillis()));
        }
        if (config.has("server.gzipMinBytes")) {
            builder.gzipMinBytes(config.getInt("server.gzipMinBytes", current.gzipMinBytes()));
        }
        if (config.has("server.sessionTimeoutMillis")) {
            builder.sessionTimeoutMillis(config.getInt("server.sessionTimeoutMillis",
                    current.sessionTimeoutMillis()));
        }
        return builder.build();
    }
}
