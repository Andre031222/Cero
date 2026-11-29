package cero.http;

import com.sun.management.ThreadMXBean;
import java.lang.management.ManagementFactory;
import java.net.Socket;
import java.nio.charset.StandardCharsets;
import java.util.concurrent.atomic.AtomicLong;

final class CuerpoTests {

    private static final ThreadMXBean HILOS = (ThreadMXBean) ManagementFactory.getThreadMXBean();

    private CuerpoTests() {
    }

    static void run() throws Exception {
        Check.group("el cuerpo ocupa lo que llega");

        var gasto = new AtomicLong();
        var leidos = new AtomicLong();
        Handler medir = (req, res) -> {
            Thread lector = Thread.ofPlatform().start(() -> {
                long antes = HILOS.getCurrentThreadAllocatedBytes();
                try {
                    leidos.set(req.bodyBytes().length);
                } catch (HttpException truncado) {
                    leidos.set(-1);
                }
                gasto.set(HILOS.getCurrentThreadAllocatedBytes() - antes);
            });
            lector.join();
            res.text("ok");
        };
        try (Server server = Server.start(ServerOptions.builder().host("127.0.0.1").port(0).build(),
                medir, ErrorReporter.silent())) {
            gasto.set(-1);
            colgar(server.port(), "Content-Length: 10485760\r\n\r\n0123456789");
            Check.that("HTTP-027: un Content-Length de 10 MiB con 10 octetos detrás no reserva los 10 MiB ("
                    + gasto.get() + " octetos)", gasto.get() >= 0 && gasto.get() < 1 << 20);

            gasto.set(-1);
            colgar(server.port(), "Transfer-Encoding: chunked\r\n\r\na00000\r\n0123456789");
            Check.that("HTTP-027: un trozo anunciado de 10 MiB con 10 octetos detrás no lo reserva ("
                    + gasto.get() + " octetos)", gasto.get() >= 0 && gasto.get() < 1 << 20);

            int datos = 1 << 20;
            gasto.set(-1);
            colgar(server.port(), "Transfer-Encoding: chunked\r\n\r\n" + "1\r\na\r\n".repeat(datos) + "0\r\n\r\n");
            Check.equal("HTTP-027: 1 MiB en trozos de un octeto llega entero", leidos.get(), (long) datos);
            Check.that("HTTP-027: y leerlo no cuesta más de cuatro veces sus datos ("
                    + (gasto.get() >> 10) + " KiB)", gasto.get() >= 0 && gasto.get() < 4L * datos);
        }

        trozosMenudosEnHttp2();
    }

    private static void colgar(int puerto, String resto) throws Exception {
        try (Socket socket = Fixture.connect(puerto)) {
            socket.getOutputStream().write(("POST / HTTP/1.1\r\nHost: x\r\n" + resto)
                    .getBytes(StandardCharsets.ISO_8859_1));
            socket.getOutputStream().flush();
            socket.shutdownOutput();
            Fixture.readHead(socket.getInputStream());
        }
    }

    private static void trozosMenudosEnHttp2() throws Exception {
        int datos = 1 << 21;
        var tuberia = new Http2.Tuberia(10 << 20);
        byte[] uno = { 'a' };
        long antes = HILOS.getCurrentThreadAllocatedBytes();
        for (int i = 0; i < datos; i++) {
            tuberia.aportar(uno, 0, 1);
        }
        long gastado = HILOS.getCurrentThreadAllocatedBytes() - antes;
        tuberia.cerrar();
        Check.that("HTTP-027: 2 MiB en tramas DATA de un octeto no ocupan más de cuatro veces sus datos ("
                + (gastado >> 10) + " KiB)", gastado < 4L * datos);
        Check.equal("HTTP-027: y se leen enteros", tuberia.readAllBytes().length, datos);
    }
}
