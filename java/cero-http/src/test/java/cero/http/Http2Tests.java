package cero.http;

import java.io.ByteArrayOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.Socket;
import java.nio.charset.StandardCharsets;
import java.nio.file.Path;
import java.util.ArrayList;
import java.util.Arrays;
import java.util.List;
import java.util.Random;
import java.util.concurrent.atomic.AtomicInteger;
import javax.net.ssl.SSLContext;
import javax.net.ssl.SSLParameters;
import javax.net.ssl.SSLSocket;
import javax.net.ssl.SSLSocketFactory;

final class Http2Tests {

    private Http2Tests() {
    }

    private static Server servidor;
    private static int puerto;

    static void run() throws Exception {
        Check.group("HTTP/2 · h2c");

        ServerOptions opciones = ServerOptions.builder().host("127.0.0.1").port(0).idleTimeoutMillis(10_000).build();
        servidor = Server.start(opciones, Http2Tests::rutas, ErrorReporter.silent());
        puerto = servidor.port();
        try {
            loBasico();
            multiplexacion();
            cuerpos();
            ventanas();
            senales();
            cuerpoTrasResponder();
            streaming();
            trailers();
        } finally {
            servidor.stop();
        }

        Check.group("HTTP/2 · lo que un cliente correcto no mandaría");
        servidor = Server.start(opciones, Http2Tests::rutas, ErrorReporter.silent());
        puerto = servidor.port();
        try {
            hostiles();
        } finally {
            servidor.stop();
        }

        rechazadoSinDescolocar();

        caminosMalFormados();

        Check.group("HTTP/2 · las tres puertas");
        porUpgrade();
        upgradeEnUnaEscritura();
        sinCambio();
        ajustesInvalidos();
        porAlpn();
        apagado();
    }

    private static void rechazadoSinDescolocar() throws Exception {
        Check.group("HTTP/2 · un flujo rechazado no descoloca HPACK");
        ServerOptions opciones = ServerOptions.builder().host("127.0.0.1").port(0).http2MaxFlujos(1).build();
        Handler rutas = (peticion, respuesta) -> {
            if (peticion.path().equals("/lento")) {
                Thread.sleep(300);
            }
            respuesta.text(String.valueOf(peticion.header("x-secreto")));
        };
        try (Server tope = Server.start(opciones, rutas, ErrorReporter.silent());
             var c = new Http2Cliente(tope.port()).saludar()) {
            int lento = c.pedir("GET", "/lento");
            byte[] nombre = "x-secreto".getBytes(StandardCharsets.US_ASCII);
            byte[] valor = "valor".getBytes(StandardCharsets.US_ASCII);
            var rechazado = new ByteArrayOutputStream();
            rechazado.write(new byte[] { (byte) 0x82, (byte) 0x86, (byte) 0x84, 0x40, (byte) nombre.length });
            rechazado.write(nombre);
            rechazado.write(valor.length);
            rechazado.write(valor);
            c.trama(Http2Cliente.HEADERS, Http2Cliente.FIN_CABECERAS | Http2Cliente.FIN_FLUJO, 3,
                    rechazado.toByteArray());
            Check.equal("con el tope lleno, el flujo 3 se rechaza",
                    c.esperar(Http2Cliente.RST_STREAM).codigoDeError(), 0x7);
            c.respuestaDe(lento);
            c.trama(Http2Cliente.HEADERS, Http2Cliente.FIN_CABECERAS | Http2Cliente.FIN_FLUJO, 5,
                    new byte[] { (byte) 0x82, (byte) 0x86, (byte) 0x84, (byte) (0x80 | 62) });
            Check.equal("H2-035: el bloque rechazado se decodificó, y su entrada de la tabla sirve al siguiente",
                    c.respuestaDe(5).texto(), "valor");
        }
    }

    private static void apagado() throws Exception {
        ServerOptions enClaro = ServerOptions.builder().host("127.0.0.1").port(0).http2(false).build();
        try (Server s = Server.start(enClaro, Http2Tests::rutas, ErrorReporter.silent())) {
            String respuesta = Fixture.raw(s.port(),
                    new String(Http2.PREAMBULO, StandardCharsets.US_ASCII));
            Check.that("con HTTP/2 apagado el preámbulo h2c se rechaza en vez de negociar",
                    respuesta.startsWith("HTTP/1.1 501"));
        }

        ServerOptions conTls = ServerOptions.builder().host("127.0.0.1").port(0).http2(false)
                .tls(Tls.fromKeystore(Fixture.keystore(), "cerotest".toCharArray())).build();
        try (Server s = Server.start(conTls, Http2Tests::rutas, ErrorReporter.silent())) {
            SSLSocketFactory fabrica = Fixture.trustEverything().getSocketFactory();
            try (var socket = (SSLSocket) fabrica.createSocket("127.0.0.1", s.port())) {
                SSLParameters p = socket.getSSLParameters();
                p.setApplicationProtocols(new String[] { "h2", "http/1.1" });
                socket.setSSLParameters(p);
                socket.startHandshake();

                Check.equal("y ALPN ya no ofrece h2, aunque el cliente lo pida primero",
                        socket.getApplicationProtocol(), "http/1.1");
            }
        }
    }

    private static void porUpgrade() throws Exception {
        ServerOptions opciones = ServerOptions.builder().host("127.0.0.1").port(0).build();
        try (Server s = Server.start(opciones, Http2Tests::rutas, ErrorReporter.silent())) {
            try (var socket = new Socket("127.0.0.1", s.port())) {
                socket.setSoTimeout(10_000);
                socket.getOutputStream().write(("GET / HTTP/1.1\r\n"
                        + "Host: 127.0.0.1\r\n"
                        + "Connection: Upgrade, HTTP2-Settings\r\n"
                        + "Upgrade: h2c\r\n"
                        + "HTTP2-Settings: AAMAAABkAAQAoAAAAAIAAAAA\r\n\r\n")
                        .getBytes(StandardCharsets.US_ASCII));
                socket.getOutputStream().flush();

                String cabecera = Fixture.readHead(socket.getInputStream());
                Check.that("el servidor acepta el cambio con un 101",
                        cabecera.startsWith("HTTP/1.1 101 Switching Protocols"));
                Check.that("y lo dice en Upgrade", cabecera.contains("Upgrade: h2c"));

                socket.getOutputStream().write(Http2.PREAMBULO);
                socket.getOutputStream().flush();
                Check.that("la petición que pidió el cambio se responde como flujo 1",
                        respuestaDelFlujoUno(socket).contains("hola por HTTP/2.0"));
            }
        }
    }

    private static void upgradeEnUnaEscritura() throws Exception {
        ServerOptions opciones = ServerOptions.builder().host("127.0.0.1").port(0).idleTimeoutMillis(2_000).build();
        try (Server s = Server.start(opciones, Http2Tests::rutas, ErrorReporter.silent())) {
            ascenderJunto(s.port(), "GET / HTTP/1.1\r\n", "", "hola por HTTP/2.0",
                    "H2-056: el preámbulo y las tramas que llegan con la petición del cambio no se pierden");
            ascenderJunto(s.port(), "POST /eco HTTP/1.1\r\nContent-Length: 5\r\n", "hola!", "hola!",
                    "H2-056: el cuerpo de la petición del cambio llega entero al flujo 1");
            ascenderJunto(s.port(), "POST /eco HTTP/1.1\r\nTransfer-Encoding: chunked\r\n",
                    "3\r\nabc\r\n2\r\nde\r\n0\r\n\r\n", "abcde",
                    "H2-056: y también si llega troceado");
            String justo = "x".repeat(65_535);
            ascenderJunto(s.port(), "POST /eco HTTP/1.1\r\nContent-Length: 65535\r\n", justo, justo,
                    "H2-060: un cuerpo de 65 535 octetos todavía cambia");
        }
    }

    private static void sinCambio() throws Exception {
        ServerOptions opciones = ServerOptions.builder().host("127.0.0.1").port(0).build();
        try (Server s = Server.start(opciones, Http2Tests::rutas, ErrorReporter.silent())) {
            int puerto = s.port();
            Check.that("H2-057: una petición HTTP/1.0 con Upgrade: h2c se atiende por HTTP/1.0",
                    atendida(puerto, pedirCambio("HTTP/1.0", "AAMAAABk")).endsWith("hola por HTTP/1.0"));
            Check.that("H2-057: dos líneas de Upgrade cuentan como una lista, y h2c, websocket no es h2c",
                    atendida(puerto, pedirCambio("HTTP/1.1", "AAMAAABk", "Upgrade: websocket\r\n"))
                            .endsWith("hola por HTTP/1.1"));
            Check.that("H2-057: h2c, websocket en una sola línea tampoco",
                    atendida(puerto, pedirCambio("HTTP/1.1", "AAMAAABk").replace("Upgrade: h2c", "Upgrade: h2c, websocket"))
                            .endsWith("hola por HTTP/1.1"));
            Check.that("H2-057: sin HTTP2-Settings en Connection no hay cambio",
                    atendida(puerto, pedirCambio("HTTP/1.1", "AAMAAABk").replace("Upgrade, HTTP2-Settings,", "Upgrade,"))
                            .endsWith("hola por HTTP/1.1"));
            Check.that("H2-057: ni sin Upgrade en Connection",
                    atendida(puerto, pedirCambio("HTTP/1.1", "AAMAAABk").replace("Upgrade, HTTP2-Settings,", "HTTP2-Settings,"))
                            .endsWith("hola por HTTP/1.1"));
            try (var c = new Http2Cliente(puerto)) {
                Check.that("H2-057: H2C en mayúsculas sí cambia",
                        c.ascender(pedirCambio("HTTP/1.1", "AAMAAABk").replace("Upgrade: h2c", "Upgrade: H2C")
                                .getBytes(StandardCharsets.US_ASCII)).startsWith("HTTP/1.1 101"));
            }
            Check.that("H2-058: con un HTTP2-Settings que no es base64url se atiende por HTTP/1.1",
                    atendida(puerto, pedirCambio("HTTP/1.1", "AA*AAABk")).endsWith("hola por HTTP/1.1"));
            Check.that("H2-058: ni con un último grupo de un solo carácter",
                    atendida(puerto, pedirCambio("HTTP/1.1", "AAMAAABkA")).endsWith("hola por HTTP/1.1"));
            Check.that("H2-058: ni con relleno",
                    atendida(puerto, pedirCambio("HTTP/1.1", "AAMAAABk=")).endsWith("hola por HTTP/1.1"));
            Check.that("H2-058: ni con una carga que no mide un múltiplo de seis",
                    atendida(puerto, pedirCambio("HTTP/1.1", "AAMAAA")).endsWith("hola por HTTP/1.1"));
            Check.that("H2-058: ni con dos HTTP2-Settings, aunque los dos valgan",
                    atendida(puerto, pedirCambio("HTTP/1.1", "AAMAAABk", "HTTP2-Settings: AAMAAABk\r\n"))
                            .endsWith("hola por HTTP/1.1"));
            Check.that("H2-058: ni vacío",
                    atendida(puerto, pedirCambio("HTTP/1.1", "")).endsWith("hola por HTTP/1.1"));
            Check.that("H2-058: ni sin HTTP2-Settings",
                    atendida(puerto, pedirCambio("HTTP/1.1", "AAMAAABk").replace("HTTP2-Settings: AAMAAABk\r\n", ""))
                            .endsWith("hola por HTTP/1.1"));

            String grande = "x".repeat(65_536);
            String declarado = atendida(puerto, "POST /eco HTTP/1.1\r\nContent-Length: 65536\r\n"
                    + cambio("AAMAAABk") + grande);
            Check.that("H2-060: un cuerpo declarado de más de 65 535 octetos no cambia y llega entero",
                    declarado.startsWith("HTTP/1.1 200") && declarado.endsWith(grande));
            String troceado = atendida(puerto, "POST /eco HTTP/1.1\r\nTransfer-Encoding: chunked\r\n"
                    + cambio("AAMAAABk") + "10000\r\n" + grande + "\r\n0\r\n\r\n");
            Check.that("H2-060: troceado tampoco, y el manejador recibe también lo que se leyó al medirlo",
                    troceado.startsWith("HTTP/1.1 200") && troceado.endsWith(grande));
        }

        ServerOptions conTls = ServerOptions.builder().host("127.0.0.1").port(0)
                .tls(Tls.fromKeystore(Fixture.keystore(), "cerotest".toCharArray())).build();
        try (Server s = Server.start(conTls, Http2Tests::rutas, ErrorReporter.silent());
             var socket = (SSLSocket) Fixture.trustEverything().getSocketFactory()
                     .createSocket("127.0.0.1", s.port())) {
            socket.setSoTimeout(5_000);
            SSLParameters p = socket.getSSLParameters();
            p.setApplicationProtocols(new String[] { "http/1.1" });
            socket.setSSLParameters(p);
            socket.getOutputStream().write(pedirCambio("HTTP/1.1", "AAMAAABk").getBytes(StandardCharsets.US_ASCII));
            socket.getOutputStream().flush();
            String respuesta = new String(socket.getInputStream().readAllBytes(), StandardCharsets.US_ASCII);
            Check.that("H2-059: sobre TLS, Upgrade: h2c se ignora y se atiende por HTTP/1.1",
                    respuesta.startsWith("HTTP/1.1 200") && respuesta.endsWith("hola por HTTP/1.1"));
        }
    }

    private static void ajustesInvalidos() throws Exception {
        ServerOptions opciones = ServerOptions.builder().host("127.0.0.1").port(0).build();
        var sueltas = new AtomicInteger();
        Thread.UncaughtExceptionHandler antes = Thread.getDefaultUncaughtExceptionHandler();
        Thread.setDefaultUncaughtExceptionHandler((hilo, fallo) -> sueltas.incrementAndGet());
        try (Server s = Server.start(opciones, Http2Tests::rutas, ErrorReporter.silent())) {
            for (String ajustes : new String[] { "AAIAAAAC", "AASAAAAA" }) {
                String nombre = "H2-061: " + ajustes + " recibe 101, SETTINGS y GOAWAY PROTOCOL_ERROR";
                try (var c = new Http2Cliente(s.port())) {
                    String cabecera = c.ascender(pedirCambio("HTTP/1.1", ajustes).getBytes(StandardCharsets.US_ASCII));
                    c.preambulo();
                    var primera = c.leerTrama();
                    var adios = c.esperar(Http2Cliente.GOAWAY);
                    Check.that(nombre, cabecera.startsWith("HTTP/1.1 101")
                            && primera.tipo() == Http2Cliente.SETTINGS && adios.codigoDeError() == 0x1);
                } catch (IOException roto) {
                    Check.fail(nombre, roto);
                }
            }
        } finally {
            Thread.setDefaultUncaughtExceptionHandler(antes);
        }
        Check.equal("H2-061: y ningún hilo de conexión termina con una excepción sin atrapar", sueltas.get(), 0);
    }

    private static String atendida(int puerto, String peticion) {
        try {
            return Fixture.raw(puerto, peticion);
        } catch (IOException sinRespuesta) {
            return sinRespuesta.toString();
        }
    }

    private static String pedirCambio(String version, String ajustes, String... mas) {
        return "GET / " + version + "\r\n" + cambio(ajustes, mas);
    }

    private static String cambio(String ajustes, String... mas) {
        return "Host: 127.0.0.1\r\n"
                + "Connection: Upgrade, HTTP2-Settings, close\r\n"
                + "Upgrade: h2c\r\n"
                + "HTTP2-Settings: " + ajustes + "\r\n"
                + String.join("", mas) + "\r\n";
    }

    private static void ascenderJunto(int puerto, String inicio, String cuerpo, String esperado,
                                      String nombre) throws Exception {
        try (var c = new Http2Cliente(puerto)) {
            var todo = new ByteArrayOutputStream();
            todo.write((inicio
                    + "Host: 127.0.0.1\r\n"
                    + "Connection: Upgrade, HTTP2-Settings\r\n"
                    + "Upgrade: h2c\r\n"
                    + "HTTP2-Settings: AAMAAABkAAQAoAAAAAIAAAAA\r\n\r\n"
                    + cuerpo).getBytes(StandardCharsets.US_ASCII));
            todo.write(Http2.PREAMBULO);
            todo.write(Http2Cliente.marco(Http2Cliente.SETTINGS, 0, 0, new byte[0]));
            todo.write(Http2Cliente.marco(Http2Cliente.HEADERS,
                    Http2Cliente.FIN_CABECERAS | Http2Cliente.FIN_FLUJO, 3, c.cabeceras(
                            ":method", "GET", ":scheme", "http", ":path", "/", ":authority", "127.0.0.1")));
            Check.that(nombre + " · 101", c.ascender(todo.toByteArray()).startsWith("HTTP/1.1 101"));
            Check.equal(nombre + " · flujo 1", c.respuestaDe(1).texto(), esperado);
            Check.equal(nombre + " · flujo 3", c.respuestaDe(3).texto(), "hola por HTTP/2.0");
        } catch (IOException roto) {
            Check.fail(nombre, roto);
        }
    }

    private static String respuestaDelFlujoUno(Socket socket) throws IOException {
        InputStream in = socket.getInputStream();
        var cuerpo = new ByteArrayOutputStream();
        for (int i = 0; i < 64; i++) {
            byte[] cab = new byte[9];
            int leidos = 0;
            while (leidos < 9) {
                int n = in.read(cab, leidos, 9 - leidos);
                if (n < 0) {
                    return cuerpo.toString(StandardCharsets.UTF_8);
                }
                leidos += n;
            }
            int largo = ((cab[0] & 0xFF) << 16) | ((cab[1] & 0xFF) << 8) | (cab[2] & 0xFF);
            byte[] carga = new byte[largo];
            leidos = 0;
            while (leidos < largo) {
                leidos += in.read(carga, leidos, largo - leidos);
            }
            if ((cab[3] & 0xFF) == Http2Cliente.DATA) {
                cuerpo.write(carga);
            }
            if ((cab[3] & 0xFF) == Http2Cliente.DATA && (cab[4] & Http2Cliente.FIN_FLUJO) != 0) {
                break;
            }
        }
        return cuerpo.toString(StandardCharsets.UTF_8);
    }

    private static void porAlpn() throws Exception {
        Path almacen = Fixture.keystore();
        ServerOptions opciones = ServerOptions.builder().host("127.0.0.1").port(0)
                .tls(Tls.fromKeystore(almacen, "cerotest".toCharArray())).build();
        try (Server s = Server.start(opciones, Http2Tests::rutas, ErrorReporter.silent())) {
            SSLContext confiado = Fixture.trustEverything();
            SSLSocketFactory fabrica = confiado.getSocketFactory();
            try (var socket = (SSLSocket) fabrica.createSocket("127.0.0.1", s.port())) {
                SSLParameters p = socket.getSSLParameters();
                p.setApplicationProtocols(new String[] { "h2" });
                socket.setSSLParameters(p);
                socket.startHandshake();

                Check.equal("el servidor acuerda h2 por ALPN", socket.getApplicationProtocol(), "h2");

                socket.getOutputStream().write(Http2.PREAMBULO);
                socket.getOutputStream().flush();
                escribirTramaCruda(socket, Http2Cliente.SETTINGS, 0, 0, new byte[0]);
                escribirTramaCruda(socket, Http2Cliente.HEADERS,
                        Http2Cliente.FIN_CABECERAS | Http2Cliente.FIN_FLUJO, 1,
                        new Hpack.Codificador().codificar(List.of(
                                new Hpack.Campo(":method", "GET"),
                                new Hpack.Campo(":scheme", "https"),
                                new Hpack.Campo(":path", "/"),
                                new Hpack.Campo(":authority", "127.0.0.1"))));
                Check.that("y responde por h2 sobre TLS",
                        respuestaDelFlujoUno(socket).contains("hola por HTTP/2.0"));
            }
        }
    }

    private static void escribirTramaCruda(Socket socket, int tipo, int banderas,
                                           int flujo, byte[] carga) throws IOException {
        socket.getOutputStream().write(new byte[] {
                (byte) (carga.length >>> 16), (byte) (carga.length >>> 8), (byte) carga.length,
                (byte) tipo, (byte) banderas,
                (byte) (flujo >>> 24), (byte) (flujo >>> 16), (byte) (flujo >>> 8), (byte) flujo });
        socket.getOutputStream().write(carga);
        socket.getOutputStream().flush();
    }

    private static void caminosMalFormados() throws Exception {
        Check.group("RUT-038 · camino mal formado en HTTP/1.1 y HTTP/2");
        ServerOptions opciones = ServerOptions.builder().host("127.0.0.1").port(0).build();
        Handler guardia = (peticion, respuesta) -> {
            if (peticion.path().startsWith("/admin")) {
                respuesta.status(403).text("prohibido");
            } else {
                respuesta.text(peticion.path() + "?" + peticion.rawQuery());
            }
        };
        String[][] casos = { { "GET", "/admin", "403" }, { "GET", "/admin/", "403" },
                             { "GET", "//admin", "400" }, { "GET", "admin", "400" },
                             { "GET", "/x//admin", "400" }, { "GET", "http://x//admin", "400" },
                             { "GET", "/libre?x=//y", "200" }, { "OPTIONS", "*", "200" } };
        try (Server s = Server.start(opciones, guardia, ErrorReporter.silent())) {
            for (String[] caso : casos) {
                try (var socket = new Socket("127.0.0.1", s.port())) {
                    socket.getOutputStream().write((caso[0] + " " + caso[1]
                            + " HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
                            .getBytes(StandardCharsets.ISO_8859_1));
                    String linea = new String(socket.getInputStream().readNBytes(12), StandardCharsets.ISO_8859_1);
                    Check.equal("RUT-038 HTTP/1.1 " + caso[0] + " " + caso[1], linea, "HTTP/1.1 " + caso[2]);
                }
                if (caso[1].startsWith("http:")) {
                    continue;
                }
                try (var c = new Http2Cliente(s.port()).saludar()) {
                    Check.equal("RUT-038 HTTP/2 " + caso[0] + " " + caso[1],
                            c.respuestaDe(c.pedir(caso[0], caso[1])).estado(), Integer.parseInt(caso[2]));
                }
            }
        }
    }

    private static void rutas(Request peticion, Response respuesta) throws Exception {
        switch (peticion.path()) {
            case "/" -> respuesta.text("hola por " + peticion.protocol());
            case "/fuera" -> respuesta.redirect("/\\otro.sitio/robar");
            case "/mudado" -> respuesta.status(301).redirect("/destino");
            case "/eco" -> respuesta.send(peticion.bodyBytes());
            case "/lento" -> {
                Thread.sleep(120);
                respuesta.text("tarde: " + peticion.query("n"));
            }
            case "/grande" -> respuesta.text("x".repeat(300_000));
            case "/cabecera-partida" -> respuesta.header("x-mala", "a\r\nb").text("no");
            case "/cabeceras" -> {
                respuesta.header("X-Una", "primera").header("X-Otra", "segunda");
                respuesta.text("con cabeceras");
            }
            case "/muchas" -> {
                for (int i = 0; i < 400; i++) {
                    respuesta.header("x-relleno-" + i, "valor bastante largo número " + i);
                }
                respuesta.text("con muchas cabeceras");
            }
            case "/vacio" -> respuesta.status(204).send(new byte[0]);
            case "/chorro" -> {
                try (OutputStream salida = respuesta.stream()) {
                    for (int i = 0; i < 40; i++) {
                        salida.write(("trozo " + i + "\n").getBytes(StandardCharsets.UTF_8));
                        salida.flush();
                    }
                }
            }
            case "/chorro-grande" -> {
                try (OutputStream salida = respuesta.stream()) {
                    byte[] bloque = new byte[64 * 1024];
                    Arrays.fill(bloque, (byte) 'z');
                    for (int i = 0; i < 6; i++) {
                        salida.write(bloque);
                    }
                }
            }
            default -> {
                respuesta.status(404);
                respuesta.text("no está");
            }
        }
    }

    private static void loBasico() throws Exception {
        try (var c = new Http2Cliente(puerto)) {
            c.saludar();
            Http2Cliente.Trama ajustes = c.esperar(Http2Cliente.SETTINGS);
            Check.that("el servidor manda sus SETTINGS antes que nada",
                    ajustes.flujo() == 0 && (ajustes.banderas() & Http2Cliente.RECONOCE) == 0);

            Http2Cliente.Respuesta r = c.respuestaDe(c.pedir("GET", "/"));
            Check.equal("una petición devuelve 200", r.estado(), 200);
            Check.equal("y el cuerpo dice que fue por HTTP/2", r.texto(), "hola por HTTP/2.0");

            Http2Cliente.Respuesta noExiste = c.respuestaDe(c.pedir("GET", "/noexiste"));
            Check.equal("un 404 es un 404", noExiste.estado(), 404);

            Check.equal("una redirección a /\\host da 400, como en HTTP/1.1",
                    c.respuestaDe(c.pedir("GET", "/fuera")).estado(), 400);
            Check.equal("y una redirección conserva el 301 puesto antes",
                    c.respuestaDe(c.pedir("GET", "/mudado")).estado(), 301);

            Http2Cliente.Respuesta partida = c.respuestaDe(c.pedir("GET", "/cabecera-partida"));
            Check.equal("HTTP-033: una cabecera de respuesta con caracteres de control es 500",
                    partida.cabeceras().get(":status") + " " + partida.cabeceras().get("x-mala"), "500 null");
            Http2Cliente.Respuesta conCab = c.respuestaDe(c.pedir("GET", "/cabeceras"));
            Check.equal("las cabeceras salen en minúscula",
                    conCab.cabeceras().get("x-una"), "primera");
            Check.that("y no viajan las de conexión, que en h2 no existen",
                    !conCab.cabeceras().containsKey("connection")
                            && !conCab.cabeceras().containsKey("transfer-encoding"));

            Http2Cliente.Respuesta vacia = c.respuestaDe(c.pedir("GET", "/vacio"));
            Check.equal("un 204 llega sin cuerpo", vacia.cuerpo().length, 0);
            Check.equal("y con su código", vacia.estado(), 204);
        }
    }

    private static void multiplexacion() throws Exception {
        try (var c = new Http2Cliente(puerto)) {
            c.saludar();
            c.abrirVentanas(1 << 22);
            long comienzo = System.nanoTime();
            List<Integer> flujos = new ArrayList<>();
            for (int i = 0; i < 24; i++) {
                flujos.add(c.pedir("GET", "/lento?n=" + i));
            }
            List<String> cuerpos = new ArrayList<>();
            for (int flujo : flujos) {
                cuerpos.add(c.respuestaDe(flujo).texto());
            }
            long millis = (System.nanoTime() - comienzo) / 1_000_000;

            Check.equal("las 24 peticiones responden", cuerpos.size(), 24);
            boolean todas = true;
            for (int i = 0; i < 24; i++) {
                todas &= cuerpos.contains("tarde: " + i);
            }
            Check.that("y cada una devuelve lo suyo, sin mezclarse", todas);
            Check.that("van en paralelo, no en fila (" + millis + " ms para 24 × 120 ms)",
                    millis < 1_200);
        }
    }

    private static void cuerpos() throws Exception {
        try (var c = new Http2Cliente(puerto)) {
            c.saludar();
            c.abrirVentanas(1 << 22);
            byte[] pequeno = "cuerpo con eñes y acentós".getBytes(StandardCharsets.UTF_8);
            Check.equal("un cuerpo pequeño vuelve igual",
                    new String(c.respuestaDe(c.pedirCon("POST", "/eco", pequeno)).cuerpo(),
                            StandardCharsets.UTF_8),
                    "cuerpo con eñes y acentós");

            byte[] grande = new byte[100_000];
            new Random(7).nextBytes(grande);
            byte[] vuelta = c.respuestaDe(c.pedirCon("POST", "/eco", grande)).cuerpo();
            Check.that("y uno de 100 KB, partido en tramas, también",
                    Arrays.equals(grande, vuelta));
        }
    }

    private static void ventanas() throws Exception {
        try (var c = new Http2Cliente(puerto)) {
            c.saludar();
            c.abrirVentanas(1 << 22);
            Http2Cliente.Respuesta r = c.respuestaDe(c.pedir("GET", "/grande"));
            Check.equal("300 KB llegan enteros, no se paran en la ventana inicial",
                    r.cuerpo().length, 300_000);

            Http2Cliente.Respuesta muchas = c.respuestaDe(c.pedir("GET", "/muchas"));
            Check.equal("un bloque de cabeceras que no cabe en una trama se parte y se rearma",
                    muchas.cabeceras().get("x-relleno-399"),
                    "valor bastante largo número 399");
            Check.equal("y el cuerpo llega detrás", muchas.texto(), "con muchas cabeceras");
        }
    }

    private static void senales() throws Exception {
        try (var c = new Http2Cliente(puerto)) {
            c.saludar();
            byte[] marca = "12345678".getBytes(StandardCharsets.US_ASCII);
            c.trama(Http2Cliente.PING, 0, 0, marca);
            Http2Cliente.Trama pong = c.esperar(Http2Cliente.PING);
            Check.that("un PING vuelve con la misma marca y el ACK puesto",
                    (pong.banderas() & Http2Cliente.RECONOCE) != 0
                            && Arrays.equals(pong.carga(), marca));

            int flujo = c.pedir("GET", "/grande");
            c.trama(Http2Cliente.RST_STREAM, 0, flujo, Http2Cliente.entero(0x8));
            c.trama(Http2Cliente.PING, 0, 0, marca);
            Check.that("tras anular un flujo, la conexión sigue viva",
                    (c.esperar(Http2Cliente.PING).banderas() & Http2Cliente.RECONOCE) != 0);
        }
    }

    private static void cuerpoTrasResponder() throws Exception {
        try (var c = new Http2Cliente(puerto)) {
            c.saludar();
            int flujo = c.pedirSinCerrar("GET", "/", "content-length", "1");
            Check.that("la respuesta llega antes de mandar el cuerpo",
                    c.respuestaDe(flujo).estado() == 200);

            c.trama(Http2Cliente.DATA, Http2Cliente.FIN_FLUJO, flujo,
                    "test".getBytes(StandardCharsets.US_ASCII));
            Http2Cliente.Trama corte = c.esperar(Http2Cliente.RST_STREAM);
            Check.that("un cuerpo que no cuadra con content-length se corta con PROTOCOL_ERROR,"
                            + " aunque la respuesta ya haya salido",
                    corte.codigoDeError() == 0x1);
        }
    }

    private static void streaming() throws Exception {
        try (var c = new Http2Cliente(puerto)) {
            c.saludar();
            c.abrirVentanas(1 << 22);

            Http2Cliente.Respuesta r = c.respuestaDe(c.pedir("GET", "/chorro"));
            Check.equal("un chorro responde 200", r.estado(), 200);
            var esperado = new StringBuilder();
            for (int i = 0; i < 40; i++) {
                esperado.append("trozo ").append(i).append('\n');
            }
            Check.equal("y llega entero y en orden", r.texto(), esperado.toString());
            Check.that("sin declarar content-length, que en streaming no se sabe",
                    !r.cabeceras().containsKey("content-length"));

            Http2Cliente.Respuesta grande = c.respuestaDe(c.pedir("GET", "/chorro-grande"));
            Check.equal("un chorro de 384 KB pasa la ventana inicial sin pararse",
                    grande.cuerpo().length, 6 * 64 * 1024);
        }
    }

    private static void trailers() throws Exception {
        try (var c = new Http2Cliente(puerto)) {
            c.saludar();
            c.abrirVentanas(1 << 22);

            int flujo = c.pedirSinCerrar("POST", "/eco");
            c.trama(Http2Cliente.DATA, 0, flujo, "con trailers".getBytes(StandardCharsets.UTF_8));
            c.trama(Http2Cliente.HEADERS,
                    Http2Cliente.FIN_CABECERAS | Http2Cliente.FIN_FLUJO, flujo,
                    c.cabeceras("x-suma", "abc123"));
            Check.equal("una petición con trailers se atiende igual",
                    c.respuestaDe(flujo).texto(), "con trailers");

            Check.equal("y la conexión sigue leyendo bien HPACK después",
                    c.respuestaDe(c.pedir("GET", "/")).texto(), "hola por HTTP/2.0");
        }
    }

    private static void hostiles() throws Exception {
        preambuloRoto();
        rompeLaConexion("SETTINGS sobre un flujo, que no existe",
                c -> c.trama(Http2Cliente.SETTINGS, 0, 3, new byte[0]), 0x1);
        rompeLaConexion("SETTINGS con un tamaño que no es múltiplo de seis",
                c -> c.trama(Http2Cliente.SETTINGS, 0, 0, new byte[5]), 0x6);
        rompeLaConexion("DATA sobre el flujo 0",
                c -> c.trama(Http2Cliente.DATA, 0, 0, new byte[] { 1 }), 0x1);
        rompeLaConexion("HEADERS sobre el flujo 0",
                c -> c.trama(Http2Cliente.HEADERS, Http2Cliente.FIN_CABECERAS, 0,
                        c.cabeceras(":method", "GET", ":scheme", "http", ":path", "/")), 0x1);
        rompeLaConexion("HEADERS sobre un flujo par, que es de los que empuja el servidor",
                c -> c.trama(Http2Cliente.HEADERS, Http2Cliente.FIN_CABECERAS, 2,
                        c.cabeceras(":method", "GET", ":scheme", "http", ":path", "/")), 0x1);
        rompeLaConexion("un identificador de flujo hacia atrás", c -> {
            c.pedir("GET", "/");
            c.trama(Http2Cliente.HEADERS, Http2Cliente.FIN_CABECERAS | Http2Cliente.FIN_FLUJO, 1,
                    c.cabeceras(":method", "GET", ":scheme", "http", ":path", "/"));
        }, 0x1);
        rompeLaConexion("CONTINUATION sin un HEADERS delante",
                c -> c.trama(Http2Cliente.CONTINUATION, Http2Cliente.FIN_CABECERAS, 1,
                        new byte[] { (byte) 0x82 }), 0x1);
        rompeLaConexion("un cliente que intenta empujar",
                c -> c.trama(Http2Cliente.PUSH_PROMISE, 0, 1, new byte[8]), 0x1);
        rompeLaConexion("PING que no mide ocho octetos",
                c -> c.trama(Http2Cliente.PING, 0, 0, new byte[4]), 0x1);
        rompeLaConexion("PING sobre un flujo",
                c -> c.trama(Http2Cliente.PING, 0, 1, new byte[8]), 0x1);
        rompeLaConexion("WINDOW_UPDATE de tamaño imposible",
                c -> c.trama(Http2Cliente.WINDOW_UPDATE, 0, 0, new byte[3]), 0x6);
        rompeLaConexion("WINDOW_UPDATE con incremento cero sobre la conexión",
                c -> c.trama(Http2Cliente.WINDOW_UPDATE, 0, 0, Http2Cliente.entero(0)), 0x1);
        rompeLaConexion("una trama mayor que el máximo declarado",
                c -> c.tramaConLargoFalso(Http2Cliente.DATA, 0, 1, 0xFFFFFF, new byte[0]), 0x6);
        rompeLaConexion("un índice de HPACK que no existe",
                c -> c.trama(Http2Cliente.HEADERS, Http2Cliente.FIN_CABECERAS, 1,
                        new byte[] { (byte) 0xFF, 0x00 }), 0x9);
        rompeLaConexion("EOS dentro de una cadena de Huffman",
                c -> c.trama(Http2Cliente.HEADERS, Http2Cliente.FIN_CABECERAS, 1,
                        new byte[] { 0x00, 0x00, (byte) 0x84,
                                     (byte) 0xFF, (byte) 0xFF, (byte) 0xFF, (byte) 0xFF }), 0x9);

        inundaciones();

        cortaElFlujoNoLaConexion("un método que no existe",
                c -> c.cabeceras(":method", "INVENTADO", ":scheme", "http", ":path", "/"));
        cortaElFlujoNoLaConexion("una cabecera en mayúsculas, que en h2 es malformada",
                c -> c.cabecerasCrudas(":method", "GET", ":scheme", "http", ":path", "/",
                        "Content-Type", "text/plain"));
        cortaElFlujoNoLaConexion("sin :scheme",
                c -> c.cabeceras(":method", "GET", ":path", "/"));
        cortaElFlujoNoLaConexion("sin :path",
                c -> c.cabeceras(":method", "GET", ":scheme", "http"));
        cortaElFlujoNoLaConexion("con :path vacío",
                c -> c.cabeceras(":method", "GET", ":scheme", "http", ":path", ""));
        cortaElFlujoNoLaConexion("un pseudo-campo repetido",
                c -> c.cabeceras(":method", "GET", ":method", "POST", ":scheme", "http",
                        ":path", "/"));
        cortaElFlujoNoLaConexion("un pseudo-campo detrás de uno normal",
                c -> c.cabeceras(":method", "GET", ":scheme", "http", "accept", "*/*",
                        ":path", "/"));
        cortaElFlujoNoLaConexion("un pseudo-campo que no existe",
                c -> c.cabeceras(":method", "GET", ":scheme", "http", ":path", "/",
                        ":inventado", "x"));
        cortaElFlujoNoLaConexion("la cabecera connection, que en h2 está prohibida",
                c -> c.cabeceras(":method", "GET", ":scheme", "http", ":path", "/",
                        "connection", "keep-alive"));
        cortaElFlujoNoLaConexion("un TE que no sea trailers",
                c -> c.cabeceras(":method", "GET", ":scheme", "http", ":path", "/",
                        "te", "gzip"));
    }

    private static void inundaciones() {
        rompeLaConexion("inundación de CONTINUATION · CVE-2024-27316", c -> {
            c.trama(Http2Cliente.HEADERS, 0, 1,
                    c.cabeceras(":method", "GET", ":scheme", "http", ":path", "/"));
            for (int i = 0; i < 80; i++) {
                c.trama(Http2Cliente.CONTINUATION, 0, 1, new byte[4]);
            }
        }, 0xb);

        rompeLaConexion("Rapid Reset · CVE-2023-44487", c -> {
            for (int i = 0; i < 200; i++) {
                int flujo = c.pedirSinCerrar("GET", "/lento");
                c.trama(Http2Cliente.RST_STREAM, 0, flujo, Http2Cliente.entero(0x8));
            }
        }, 0xb);

        rompeLaConexion("inundación de tramas de control", c -> {
            for (int i = 0; i < 1100; i++) {
                c.trama(Http2Cliente.WINDOW_UPDATE, 0, 0, Http2Cliente.entero(1));
            }
        }, 0xb);

        rompeLaConexion("bomba de expansión en HPACK", c ->
                c.trama(Http2Cliente.HEADERS,
                        Http2Cliente.FIN_CABECERAS | Http2Cliente.FIN_FLUJO, 1,
                        c.bombaHpack(3000, 100)), 0xb);
    }

    private static void preambuloRoto() {
        try (var c = new Http2Cliente(puerto)) {
            c.bytes("PRI * HTTP/2.0\r\n\r\nXX\r\n\r\n".getBytes(StandardCharsets.US_ASCII));
            try {
                c.leerTrama();
                Check.that("un preámbulo falso no se atiende", false);
            } catch (IOException esperado) {
                Check.that("un preámbulo falso no se atiende", true);
            }
        } catch (IOException fallo) {
            Check.that("un preámbulo falso no se atiende", true);
        }
    }

    private interface Gesto {
        void hacer(Http2Cliente cliente) throws IOException;
    }

    private interface Bloque {
        byte[] armar(Http2Cliente cliente);
    }

    private static void rompeLaConexion(String nombre, Gesto gesto, int codigoEsperado) {
        try (var c = new Http2Cliente(puerto)) {
            c.saludar();
            gesto.hacer(c);
            Http2Cliente.Trama adios = c.esperar(Http2Cliente.GOAWAY);
            Check.equal("rompe la conexión · " + nombre, adios.codigoDeError(), codigoEsperado);
        } catch (IOException fallo) {
            Check.that("rompe la conexión · " + nombre + " (se esperaba GOAWAY, cerró: "
                    + fallo.getMessage() + ")", false);
        }
    }

    private static void cortaElFlujoNoLaConexion(String nombre, Bloque bloque) {
        try (var c = new Http2Cliente(puerto)) {
            c.saludar();
            c.trama(Http2Cliente.HEADERS,
                    Http2Cliente.FIN_CABECERAS | Http2Cliente.FIN_FLUJO, 1, bloque.armar(c));
            Http2Cliente.Trama corte = c.esperar(Http2Cliente.RST_STREAM, Http2Cliente.GOAWAY);
            if (corte.tipo() == Http2Cliente.GOAWAY) {
                Check.that("corta el flujo y no la conexión · " + nombre
                        + " (cerró la conexión entera)", false);
                return;
            }
            Check.equal("corta el flujo y no la conexión · " + nombre, corte.flujo(), 1);

            c.trama(Http2Cliente.HEADERS,
                    Http2Cliente.FIN_CABECERAS | Http2Cliente.FIN_FLUJO, 3,
                    c.cabeceras(":method", "GET", ":scheme", "http", ":path", "/",
                            ":authority", "127.0.0.1"));
            Check.equal("y sigue atendiendo después · " + nombre,
                    c.respuestaDe(3).estado(), 200);
        } catch (IOException fallo) {
            Check.that("corta el flujo y no la conexión · " + nombre + " ("
                    + fallo.getMessage() + ")", false);
        }
    }
}
