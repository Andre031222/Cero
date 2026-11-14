package cero.http;

import java.io.IOException;
import java.io.InputStream;
import java.net.Socket;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
import java.util.List;
import java.util.concurrent.CountDownLatch;
import java.util.concurrent.TimeUnit;
import java.util.concurrent.atomic.AtomicBoolean;

final class LimitsTests {

    private LimitsTests() {
    }

    static void run() throws Exception {
        Check.group("límites y ciclo de vida");

        hostRequired();
        connectionCeiling();
        handlerTimeout();
        handlerTimeoutNoCortaLoRapido();
        gracefulShutdown();
        keepAliveCeiling();
        ociosasSinBuferes();
    }

    private static void handlerTimeoutNoCortaLoRapido() throws Exception {
        ServerOptions options = ServerOptions.builder()
                .host("127.0.0.1").port(0)
                .handlerTimeoutMillis(150)
                .idleTimeoutMillis(5_000)
                .build();

        try (Server server = Server.start(options, (req, res) -> res.text("ok"), ErrorReporter.silent());
             Socket socket = Fixture.connect(server.port())) {

            int atendidas = 0;
            for (int i = 0; i < 50; i++) {
                socket.getOutputStream().write(
                        "GET / HTTP/1.1\r\nHost: x\r\n\r\n".getBytes(StandardCharsets.ISO_8859_1));
                socket.getOutputStream().flush();
                String head = Fixture.readHead(socket.getInputStream());
                if (!head.startsWith("HTTP/1.1 200")) {
                    break;
                }
                Fixture.readExactly(socket.getInputStream(), Fixture.contentLength(head));
                atendidas++;
            }
            Check.equal("50 peticiones seguidas bajo un plazo corto, ninguna cortada", atendidas, 50);
        }
    }

    private static void hostRequired() throws Exception {
        try (Server server = Server.start(ServerOptions.builder().host("127.0.0.1").port(0).build(),
                (req, res) -> res.text("ok"), ErrorReporter.silent())) {
            int port = server.port();
            Check.that("HTTP/1.1 sin Host da 400",
                    Fixture.raw(port, "GET / HTTP/1.1\r\n\r\n").startsWith("HTTP/1.1 400"));
            Check.that("Host duplicado da 400",
                    Fixture.raw(port, "GET / HTTP/1.1\r\nHost: a\r\nHost: b\r\n\r\n")
                            .startsWith("HTTP/1.1 400"));
            Check.that("HTTP/1.0 sin Host se acepta",
                    Fixture.raw(port, "GET / HTTP/1.0\r\n\r\n").startsWith("HTTP/1.1 200"));
        }

        try (Server server = Server.start(ServerOptions.builder().host("127.0.0.1").port(0).requireHost(false).build(),
                (req, res) -> res.text("ok"), ErrorReporter.silent())) {
            Check.that("requireHost(false) permite omitirlo",
                    Fixture.raw(server.port(), "GET / HTTP/1.1\r\nConnection: close\r\n\r\n")
                            .startsWith("HTTP/1.1 200"));
        }
    }

    private static void connectionCeiling() throws Exception {
        ServerOptions options = ServerOptions.builder()
                .host("127.0.0.1").port(0)
                .maxConnections(2)
                .idleTimeoutMillis(5_000)
                .build();

        try (Server server = Server.start(options, (req, res) -> res.text("ok"), ErrorReporter.silent())) {
            List<Socket> held = new ArrayList<>();
            try {
                for (int i = 0; i < 2; i++) {
                    Socket socket = Fixture.connect(server.port());
                    socket.getOutputStream().write("GET / HTTP/1.1\r\nHost: x\r\n\r\n"
                            .getBytes(StandardCharsets.ISO_8859_1));
                    socket.getOutputStream().flush();
                    Fixture.readHead(socket.getInputStream());
                    held.add(socket);
                }
                Check.equal("se contabilizan las conexiones activas", server.activeConnections(), 2);

                Check.that("la conexión por encima del techo se cierra", closedImmediately(server.port()));
            } finally {
                for (Socket socket : held) {
                    socket.close();
                }
            }
        }
    }

    private static boolean closedImmediately(int port) {
        try (Socket extra = Fixture.connect(port)) {
            extra.getOutputStream().write("GET / HTTP/1.1\r\nHost: x\r\n\r\n"
                    .getBytes(StandardCharsets.ISO_8859_1));
            extra.getOutputStream().flush();
            return extra.getInputStream().read() == -1;
        } catch (IOException reset) {
            return true;
        }
    }

    private static void handlerTimeout() throws Exception {
        ServerOptions options = ServerOptions.builder()
                .host("127.0.0.1").port(0)
                .handlerTimeoutMillis(300)
                .idleTimeoutMillis(5_000)
                .build();

        var lento = new AtomicBoolean();
        Handler handler = (req, res) -> {
            if (req.path().equals("/lento")) {
                lento.set(true);
                Thread.sleep(3_000);
            }
            res.text("ok");
        };

        try (Server server = Server.start(options, handler, ErrorReporter.silent())) {
            long start = System.nanoTime();
            String response = Fixture.raw(server.port(), "GET /lento HTTP/1.1\r\nHost: x\r\n\r\n");
            long elapsed = (System.nanoTime() - start) / 1_000_000;

            Check.that("el handler lento se ejecutó", lento.get());
            Check.that("el timeout corta antes de que termine el handler", elapsed < 2_000);
            Check.that("el timeout deja la respuesta vacía", response.isEmpty());
            Check.that("el servidor sigue atendiendo tras el corte",
                    Fixture.raw(server.port(), "GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
                            .startsWith("HTTP/1.1 200"));
        }
    }

    private static void gracefulShutdown() throws Exception {
        ServerOptions options = ServerOptions.builder()
                .host("127.0.0.1").port(0)
                .shutdownGraceMillis(5_000)
                .build();

        var entered = new CountDownLatch(1);
        Handler handler = (req, res) -> {
            entered.countDown();
            Thread.sleep(400);
            res.text("terminada");
        };

        Server server = Server.start(options, handler, ErrorReporter.silent());
        int port = server.port();

        var captured = new StringBuilder();
        Thread client = Thread.ofVirtual().start(() -> {
            try {
                captured.append(Fixture.raw(port, "GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n"));
            } catch (Exception ignored) {
            }
        });

        Check.that("el handler arrancó", entered.await(30, TimeUnit.SECONDS));
        server.stop();
        client.join(30_000);

        Check.that("la petición en vuelo termina durante el apagado",
                captured.toString().endsWith("terminada"));
        Check.that("el servidor queda parado", !server.running());
    }

    private static void keepAliveCeiling() throws Exception {
        ServerOptions options = ServerOptions.builder()
                .host("127.0.0.1").port(0)
                .maxKeepAliveRequests(2)
                .build();

        try (Server server = Server.start(options, (req, res) -> res.text("ok"), ErrorReporter.silent())) {
            try (Socket socket = Fixture.connect(server.port())) {
                InputStream in = socket.getInputStream();
                String last = "";
                for (int i = 0; i < 2; i++) {
                    socket.getOutputStream().write("GET / HTTP/1.1\r\nHost: x\r\n\r\n"
                            .getBytes(StandardCharsets.ISO_8859_1));
                    socket.getOutputStream().flush();
                    last = Fixture.readHead(in);
                    Fixture.readExactly(in, Fixture.contentLength(last));
                }
                Check.that("la última petición permitida anuncia cierre",
                        last.toLowerCase().contains("connection: close"));
                Check.equal("y la conexión se cierra", in.read(), -1);
            }
        }
    }

    private static void ociosasSinBuferes() throws Exception {
        ServerOptions options = ServerOptions.builder().host("127.0.0.1").port(0).build();
        byte[] peticion = "GET / HTTP/1.1\r\nHost: x\r\n\r\n".getBytes(StandardCharsets.ISO_8859_1);

        try (Server server = Server.start(options, (req, res) -> res.text("ok"), ErrorReporter.silent())) {
            List<Socket> abiertas = new ArrayList<>();
            try {
                int atendidas = 0;
                for (int i = 0; i < 200; i++) {
                    Socket socket = Fixture.connect(server.port());
                    abiertas.add(socket);
                    socket.getOutputStream().write(peticion);
                    socket.getOutputStream().flush();
                    String head = Fixture.readHead(socket.getInputStream());
                    if (head.startsWith("HTTP/1.1 200") && head.toLowerCase().contains("connection: keep-alive")
                            && Fixture.readExactly(socket.getInputStream(), Fixture.contentLength(head)).equals("ok")) {
                        atendidas++;
                    }
                }
                Check.equal("200 conexiones keep-alive atendidas una vez cada una", atendidas, 200);
                Check.equal("ociosas, no retienen búferes de lectura ni de escritura", prestadosAlQuedarse(server), 0L);

                Socket encadenada = abiertas.get(0);
                encadenada.getOutputStream().write((new String(peticion, StandardCharsets.ISO_8859_1).repeat(3))
                        .getBytes(StandardCharsets.ISO_8859_1));
                encadenada.getOutputStream().flush();
                int respuestas = 0;
                for (int i = 0; i < 3; i++) {
                    String head = Fixture.readHead(encadenada.getInputStream());
                    if (head.startsWith("HTTP/1.1 200")) {
                        Fixture.readExactly(encadenada.getInputStream(), Fixture.contentLength(head));
                        respuestas++;
                    }
                }
                Check.equal("tres peticiones encadenadas tras quedar ociosa, ninguna perdida", respuestas, 3);

                Socket goteo = abiertas.get(1);
                for (byte octeto : peticion) {
                    goteo.getOutputStream().write(octeto);
                    goteo.getOutputStream().flush();
                    Thread.sleep(2);
                }
                Check.that("una petición que llega octeto a octeto se atiende",
                        Fixture.readHead(goteo.getInputStream()).startsWith("HTTP/1.1 200"));
                Fixture.readExactly(goteo.getInputStream(), 2);
                Check.equal("y tampoco quedan búferes prestados después", prestadosAlQuedarse(server), 0L);
            } finally {
                for (Socket socket : abiertas) {
                    socket.close();
                }
            }
        }
    }

    private static long prestadosAlQuedarse(Server server) throws InterruptedException {
        long hasta = System.nanoTime() + TimeUnit.SECONDS.toNanos(2);
        while (server.buferesPrestados() > 0 && System.nanoTime() < hasta) {
            Thread.sleep(10);
        }
        return server.buferesPrestados();
    }
}
