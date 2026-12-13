package cero.http;

import java.io.InputStream;
import java.io.OutputStream;
import java.net.Socket;
import java.net.URI;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;
import java.nio.charset.StandardCharsets;
import java.util.concurrent.CompletableFuture;
import java.util.concurrent.CountDownLatch;
import java.util.concurrent.TimeUnit;

final class ProtocolTests {

    private ProtocolTests() {
    }

    static void run() throws Exception {
        Check.group("protocolo HTTP/1.1");

        ServerOptions options = ServerOptions.builder()
                .host("127.0.0.1").port(0)
                .maxBodyBytes(4_096)
                .idleTimeoutMillis(2_000)
                .build();

        try (Server server = Server.start(options, ProtocolTests::route, ErrorReporter.silent())) {
            int port = server.port();
            String base = "http://127.0.0.1:" + port;

            basics(base);
            queryParameters(base);
            bodyWithContentLength(base);
            bodyChunked(port);
            headResponse(base);
            streamedResponse(base);
            redirectResponse(base);
            handlerErrors(base);
            headerInjection(port);
            percentDecodedPath(base);
            separadorCodificado(port);
            keepAliveReuse(port);
            connectionClose(port);
            pipelinedBodyIsDrained(port);
            malformedRequests(port);
            limits(port);
        }

        apagadoConKeepAliveOcioso();
        apagadoEsperaLoQueEstaEnVuelo();
    }

    private static void apagadoConKeepAliveOcioso() throws Exception {
        ServerOptions options = ServerOptions.builder()
                .host("127.0.0.1").port(0).shutdownGraceMillis(10_000).build();
        Server server = Server.start(options, ProtocolTests::route, ErrorReporter.silent());
        long millis;
        try (var socket = new Socket("127.0.0.1", server.port())) {
            socket.getOutputStream().write("GET / HTTP/1.1\r\nHost: x\r\n\r\n"
                    .getBytes(StandardCharsets.ISO_8859_1));
            socket.getOutputStream().flush();
            Fixture.readHead(socket.getInputStream());

            long comienzo = System.nanoTime();
            server.stop();
            millis = (System.nanoTime() - comienzo) / 1_000_000;
        }
        Check.that("el apagado no espera por una conexión ociosa (" + millis + " ms)", millis < 1_000);
    }

    private static void apagadoEsperaLoQueEstaEnVuelo() throws Exception {
        var dentro = new CountDownLatch(1);
        ServerOptions options = ServerOptions.builder()
                .host("127.0.0.1").port(0).shutdownGraceMillis(5_000).build();
        Server server = Server.start(options, (peticion, respuesta) -> {
            dentro.countDown();
            try {
                Thread.sleep(400);
            } catch (InterruptedException cortado) {
                Thread.currentThread().interrupt();
            }
            respuesta.text("terminada");
        }, ErrorReporter.silent());

        String base = "http://127.0.0.1:" + server.port();
        var respuesta = CompletableFuture.supplyAsync(() -> {
            try {
                return Fixture.get(base + "/").body();
            } catch (Exception fallo) {
                return "cortada: " + fallo.getClass().getSimpleName();
            }
        });

        if (!dentro.await(10, TimeUnit.SECONDS)) {
            server.stop();
            Check.that("el apagado sí espera a la petición en vuelo (no llegó a entrar: "
                    + respuesta.getNow("sin respuesta") + ")", false);
            return;
        }
        server.stop();
        Check.equal("el apagado sí espera a la petición en vuelo",
                respuesta.get(15, TimeUnit.SECONDS), "terminada");
    }

    private static void route(Request request, Response response) throws Exception {
        switch (request.path()) {
            case "/" -> response.text("cero");
            case "/eco" -> response.text(request.bodyText());
            case "/consulta" -> response.text(request.query("a") + "|" + request.query("b"));
            case "/flujo" -> {
                try (OutputStream out = response.stream()) {
                    out.write("uno".getBytes(StandardCharsets.UTF_8));
                    out.write("dos".getBytes(StandardCharsets.UTF_8));
                }
            }
            case "/redir" -> response.redirect("/destino");
            case "/fuera" -> response.redirect("https://otro.sitio/robar");
            case "/js" -> response.redirect("javascript:alert(1)");
            case "/doblebarra" -> response.redirect("//otro.sitio/robar");
            case "/barrainversa" -> response.redirect("/\\otro.sitio/robar");
            case "/dosinversas" -> response.redirect("\\\\otro.sitio/robar");
            case "/tabulador" -> response.redirect("/\t/otro.sitio/robar");
            case "/oauth" -> response.redirectExternal("https://accounts.example/authorize");
            case "/no-existe" -> throw new HttpException(404, "no encontrado");
            case "/revienta" -> throw new IllegalStateException("fallo del handler");
            case "/ruta con espacio" -> response.text("decodificado");
            case "/metodo" -> response.text(request.method().name());
            case "/ignora-cuerpo" -> response.text("ok");
            case "/inyeccion" -> {
                response.header("X-Eco", "valor\r\nX-Colado: si");
                response.text("no debería llegar");
            }
            default -> response.status(404).text("404");
        }
    }

    private static void basics(String base) throws Exception {
        HttpResponse<String> response = Fixture.get(base + "/");
        Check.equal("GET devuelve 200", response.statusCode(), 200);
        Check.equal("GET devuelve el cuerpo", response.body(), "cero");
        Check.equal("Content-Length correcto",
                response.headers().firstValue("content-length").orElse(null), "4");
        Check.that("Date presente", response.headers().firstValue("date").isPresent());
    }

    private static void queryParameters(String base) throws Exception {
        Check.equal("query decodifica valores",
                Fixture.get(base + "/consulta?a=uno&b=dos%20tres").body(), "uno|dos tres");
        Check.equal("query con + como espacio",
                Fixture.get(base + "/consulta?a=uno+dos&b=x").body(), "uno dos|x");
        Check.equal("query ausente devuelve null",
                Fixture.get(base + "/consulta?a=solo").body(), "solo|null");
    }

    private static void bodyWithContentLength(String base) throws Exception {
        HttpResponse<String> response = Fixture.send(
                HttpRequest.newBuilder(URI.create(base + "/eco"))
                        .version(HttpClient.Version.HTTP_1_1)
                        .POST(HttpRequest.BodyPublishers.ofString("hola mundo"))
                        .build());
        Check.equal("POST con Content-Length", response.body(), "hola mundo");
    }

    private static void bodyChunked(int port) throws Exception {
        String response = Fixture.raw(port,
                "POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n"
                        + "4\r\nhola\r\n2\r\n s\r\n0\r\n\r\n");
        Check.that("POST chunked se reensambla", response.endsWith("hola s"));

        String conExtension = Fixture.raw(port,
                "POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n"
                        + "4;algo=1\r\nhola\r\n0\r\n\r\n");
        Check.that("chunk con extensión se acepta", conExtension.endsWith("hola"));

        String invalido = Fixture.raw(port,
                "POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n"
                        + "zz\r\nhola\r\n0\r\n\r\n");
        Check.that("tamaño de chunk inválido da 400", invalido.startsWith("HTTP/1.1 400"));

        String trozo = "POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n";
        Check.that("un tamaño con signo + da 400", Fixture.raw(port, trozo + "+4\r\nhola\r\n0\r\n\r\n").startsWith("HTTP/1.1 400"));
        Check.that("el último trozo -0 da 400", Fixture.raw(port, trozo + "4\r\nhola\r\n-0\r\n\r\n").startsWith("HTTP/1.1 400"));
        Check.that("dos trailers se aceptan",
                Fixture.raw(port, trozo + "4\r\nhola\r\n0\r\nX-A: 1\r\nX-B: 2\r\n\r\n").endsWith("hola"));
        Check.that("101 trailers dan 431",
                Fixture.raw(port, trozo + "4\r\nhola\r\n0\r\n" + "X-A: 1\r\n".repeat(101) + "\r\n").startsWith("HTTP/1.1 431"));
        Check.that("un cuerpo que acaba sin el CRLF final da 400",
                cerrandoEscritura(port, trozo + "4\r\nhola\r\n0\r\nX-A: 1\r\n").startsWith("HTTP/1.1 400"));
        String unoCero = cerrandoEscritura(port, "POST /eco HTTP/1.0\r\nConnection: keep-alive\r\n"
                + "Transfer-Encoding: chunked\r\n\r\n4\r\nhola\r\n0\r\n\r\n");
        Check.that("HTTP-029: HTTP/1.0 con Transfer-Encoding responde y cierra, RFC 9112 §6.1",
                unoCero.endsWith("hola") && !unoCero.toLowerCase().contains("connection: keep-alive"));
    }

    private static String cerrandoEscritura(int port, String request) throws Exception {
        try (Socket socket = Fixture.connect(port)) {
            socket.getOutputStream().write(request.getBytes(StandardCharsets.ISO_8859_1));
            socket.getOutputStream().flush();
            socket.shutdownOutput();
            return new String(socket.getInputStream().readAllBytes(), StandardCharsets.ISO_8859_1);
        }
    }

    private static void headResponse(String base) throws Exception {
        HttpResponse<String> response = Fixture.send(
                HttpRequest.newBuilder(URI.create(base + "/"))
                        .version(HttpClient.Version.HTTP_1_1)
                        .method("HEAD", HttpRequest.BodyPublishers.noBody())
                        .build());
        Check.that("HEAD sin cuerpo", response.body().isEmpty());
        Check.equal("HEAD conserva Content-Length",
                response.headers().firstValue("content-length").orElse(null), "4");
    }

    private static void streamedResponse(String base) throws Exception {
        HttpResponse<String> response = Fixture.get(base + "/flujo");
        Check.equal("stream() responde 200", response.statusCode(), 200);
        Check.equal("stream() concatena chunks", response.body(), "unodos");
        Check.equal("stream() usa chunked",
                response.headers().firstValue("transfer-encoding").orElse(null), "chunked");
    }

    private static void redirectResponse(String base) throws Exception {
        HttpResponse<String> response = HttpClient.newBuilder()
                .followRedirects(HttpClient.Redirect.NEVER)
                .version(HttpClient.Version.HTTP_1_1)
                .build()
                .send(HttpRequest.newBuilder(URI.create(base + "/redir")).build(),
                        HttpResponse.BodyHandlers.ofString());
        Check.equal("redirect devuelve 302", response.statusCode(), 302);
        Check.equal("redirect fija Location",
                response.headers().firstValue("location").orElse(null), "/destino");
    }

    private static void handlerErrors(String base) throws Exception {
        Check.equal("HttpException fija el estado", Fixture.get(base + "/no-existe").statusCode(), 404);
        Check.equal("excepción no controlada da 500", Fixture.get(base + "/revienta").statusCode(), 500);
        Check.equal("ruta desconocida da 404", Fixture.get(base + "/ninguna").statusCode(), 404);
    }

    private static void headerInjection(int port) throws Exception {
        String response = Fixture.raw(port,
                "GET /inyeccion HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        Check.that("CRLF en cabecera no se cuela", !response.contains("X-Colado"));
        Check.that("CRLF en cabecera da 500", response.startsWith("HTTP/1.1 500"));
    }

    private static void percentDecodedPath(String base) throws Exception {
        Check.equal("el path se decodifica",
                Fixture.get(base + "/ruta%20con%20espacio").body(), "decodificado");
    }

    private static void separadorCodificado(int port) throws Exception {
        String[] rechazables = {
                "/a%2Fb", "/a%2fb", "/%2F", "/a%5Cb", "/a%5cb",
                "/..%2f..%2fetc%2fpasswd", "/estaticos%2F..%2Fsecreto",
        };
        for (String ruta : rechazables) {
            String respuesta = Fixture.raw(port, "GET " + ruta + " HTTP/1.1\r\nHost: x\r\n\r\n");
            Check.that("se rechaza " + ruta, respuesta.startsWith("HTTP/1.1 400"));
        }

        String[] admisibles = {
                "/ruta%20con%20espacio", "/a%2Bb", "/a%3Fb", "/normal/de/toda/la/vida",
        };
        for (String ruta : admisibles) {
            String respuesta = Fixture.raw(port, "GET " + ruta + " HTTP/1.1\r\nHost: x\r\n\r\n");
            Check.that("sigue pasando " + ruta, !respuesta.startsWith("HTTP/1.1 400"));
        }

        Check.that("en la consulta el %2F sigue valiendo",
                Fixture.raw(port, "GET /eco?a=x%2Fy HTTP/1.1\r\nHost: x\r\n\r\n")
                        .startsWith("HTTP/1.1 200"));
    }

    private static void keepAliveReuse(int port) throws Exception {
        try (Socket socket = Fixture.connect(port)) {
            OutputStream out = socket.getOutputStream();
            InputStream in = socket.getInputStream();

            out.write("GET /metodo HTTP/1.1\r\nHost: x\r\n\r\n".getBytes(StandardCharsets.ISO_8859_1));
            out.flush();
            String first = Fixture.readHead(in);
            Check.that("keep-alive: primera respuesta", first.contains("200 OK"));
            Check.that("keep-alive: anunciado", first.toLowerCase().contains("connection: keep-alive"));
            Fixture.readExactly(in, Fixture.contentLength(first));

            out.write("GET / HTTP/1.1\r\nHost: x\r\n\r\n".getBytes(StandardCharsets.ISO_8859_1));
            out.flush();
            String second = Fixture.readHead(in);
            Check.that("keep-alive: segunda respuesta reusa la conexión", second.contains("200 OK"));
            Check.equal("keep-alive: cuerpo correcto",
                    Fixture.readExactly(in, Fixture.contentLength(second)), "cero");
        }
    }

    private static void connectionClose(int port) throws Exception {
        String response = Fixture.raw(port, "GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        Check.that("Connection: close se anuncia", response.toLowerCase().contains("connection: close"));
        Check.that("Connection: close cierra el socket", response.endsWith("cero"));
    }

    private static void pipelinedBodyIsDrained(int port) throws Exception {
        try (Socket socket = Fixture.connect(port)) {
            OutputStream out = socket.getOutputStream();
            InputStream in = socket.getInputStream();

            out.write(("POST /ignora-cuerpo HTTP/1.1\r\nHost: x\r\nContent-Length: 5\r\n\r\nhola!")
                    .getBytes(StandardCharsets.ISO_8859_1));
            out.flush();
            String first = Fixture.readHead(in);
            Fixture.readExactly(in, Fixture.contentLength(first));

            out.write("GET / HTTP/1.1\r\nHost: x\r\n\r\n".getBytes(StandardCharsets.ISO_8859_1));
            out.flush();
            String second = Fixture.readHead(in);
            Check.that("cuerpo no leído se drena antes de la siguiente petición",
                    second.startsWith("HTTP/1.1 200"));
            Check.equal("la conexión sigue sincronizada",
                    Fixture.readExactly(in, Fixture.contentLength(second)), "cero");
        }
    }

    private static void malformedRequests(int port) throws Exception {
        Check.that("línea de petición sin espacios da 400",
                Fixture.raw(port, "GET\r\n\r\n").startsWith("HTTP/1.1 400"));
        Check.that("línea de petición sin versión da 400",
                Fixture.raw(port, "GET /\r\n\r\n").startsWith("HTTP/1.1 400"));
        Check.that("versión no soportada da 505",
                Fixture.raw(port, "GET / HTTP/2.0\r\nHost: x\r\n\r\n").startsWith("HTTP/1.1 505"));
        Check.that("método desconocido da 501",
                Fixture.raw(port, "VOLAR / HTTP/1.1\r\nHost: x\r\n\r\n").startsWith("HTTP/1.1 501"));
        Check.that("un destino que no es ninguna de las formas del RFC da 400",
                Fixture.raw(port, "GET sinbarra HTTP/1.1\r\nHost: x\r\n\r\n").startsWith("HTTP/1.1 400"));
        Check.that("absolute-form se acepta, como exige RFC 9112 §3.2.2",
                Fixture.raw(port, "GET http://x/ HTTP/1.1\r\nHost: x\r\n\r\n").startsWith("HTTP/1.1 200"));
        Check.that("una redirección a otro sitio se rechaza",
                Fixture.raw(port, "GET /fuera HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
                        .startsWith("HTTP/1.1 400"));
        Check.that("y también el esquema javascript",
                Fixture.raw(port, "GET /js HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
                        .startsWith("HTTP/1.1 400"));
        Check.that("y la forma //host",
                Fixture.raw(port, "GET /doblebarra HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
                        .startsWith("HTTP/1.1 400"));
        for (String ruta : new String[] {"/barrainversa", "/dosinversas", "/tabulador"}) {
            Check.that("y la forma que el navegador lee como //host, " + ruta,
                    Fixture.raw(port, "GET " + ruta + " HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
                            .startsWith("HTTP/1.1 400"));
        }
        Check.that("una redirección declarada como externa sí sale",
                Fixture.raw(port, "GET /oauth HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
                        .contains("Location: https://accounts.example/authorize"));
        Check.that("cabecera plegada se rechaza",
                Fixture.raw(port, "GET / HTTP/1.1\r\nHost: x\r\nX-A: uno\r\n  dos\r\n\r\n")
                        .startsWith("HTTP/1.1 400"));
        Check.that("Content-Length duplicado se rechaza",
                Fixture.raw(port, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 1\r\nContent-Length: 2\r\n\r\na")
                        .startsWith("HTTP/1.1 400"));
        Check.that("Content-Length junto a Transfer-Encoding se rechaza",
                Fixture.raw(port, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 4\r\n"
                        + "Transfer-Encoding: chunked\r\n\r\n0\r\n\r\n").startsWith("HTTP/1.1 400"));
        Check.that("nombre de cabecera inválido se rechaza",
                Fixture.raw(port, "GET / HTTP/1.1\r\nHost: x\r\nX Mal: uno\r\n\r\n")
                        .startsWith("HTTP/1.1 400"));
    }

    private static void limits(int port) throws Exception {
        Check.that("cabecera enorme da 431",
                Fixture.raw(port, "GET / HTTP/1.1\r\nHost: x\r\nX-Grande: " + "x".repeat(40_000) + "\r\n\r\n")
                        .startsWith("HTTP/1.1 431"));
        Check.that("cuerpo mayor que el límite da 413",
                Fixture.raw(port, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 999999\r\n"
                        + "Connection: close\r\n\r\n").startsWith("HTTP/1.1 413"));
        Check.that("demasiadas cabeceras da 431",
                Fixture.raw(port, "GET / HTTP/1.1\r\nHost: x\r\n" + "X-A: 1\r\n".repeat(200) + "\r\n")
                        .startsWith("HTTP/1.1 431"));
    }

    static void trasProxy() throws Exception {
        Check.group("detrás de un proxy inverso");

        Handler handler = (peticion, respuesta) -> respuesta.text(String.valueOf(peticion.secure()));

        try (Server sinDeclarar = Server.start(ServerOptions.builder().host("127.0.0.1").port(0).build(),
                handler, ErrorReporter.silent())) {
            Check.equal("sin declarar el proxy, la cabecera se ignora",
                    conProto(sinDeclarar.port(), "https"), "false");
        }

        try (Server declarado = Server.start(
                ServerOptions.builder().host("127.0.0.1").port(0).behindProxy(true).build(),
                handler, ErrorReporter.silent())) {

            Check.equal("declarado, X-Forwarded-Proto: https cuenta como seguro",
                    conProto(declarado.port(), "https"), "true");
            Check.equal("y http no", conProto(declarado.port(), "http"), "false");
            Check.equal("una cadena de proxies toma el primero",
                    conProto(declarado.port(), "https, http"), "true");
            Check.equal("sin la cabecera sigue siendo inseguro",
                    Fixture.get("http://127.0.0.1:" + declarado.port() + "/").body(), "false");
        }
    }

    private static String conProto(int puerto, String protocolo) throws Exception {
        return Fixture.send(HttpRequest.newBuilder(URI.create("http://127.0.0.1:" + puerto + "/"))
                .version(HttpClient.Version.HTTP_1_1)
                .header("X-Forwarded-Proto", protocolo).build()).body();
    }
}