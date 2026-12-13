package cero.http;

import java.io.IOException;
import java.net.InetAddress;
import java.net.ServerSocket;
import java.net.Socket;
import java.nio.charset.StandardCharsets;
import java.nio.file.Path;
import java.util.concurrent.TimeUnit;

final class ParadaTests {

    private ParadaTests() {
    }

    static void run() throws Exception {
        Check.group("Parada con SIGTERM");
        terminaLoEmpezado("con el cuerpo a medias", "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 10\r\n\r\nhola,", "adios");
        terminaLoEmpezado("con las cabeceras a medias", "POST /eco HTTP/1.1\r\nHost: x\r\n", "Content-Length: 10\r\n\r\nhola,adios");
    }

    private static void terminaLoEmpezado(String caso, String primera, String segunda) throws Exception {
        int puerto;
        try (var libre = new ServerSocket(0, 1, InetAddress.getLoopbackAddress())) {
            puerto = libre.getLocalPort();
        }
        Process servidor = new ProcessBuilder(Path.of(System.getProperty("java.home"), "bin", "java").toString(),
                "-cp", System.getProperty("java.class.path"), "cero.http.Conforme", String.valueOf(puerto))
                .redirectErrorStream(true).redirectOutput(ProcessBuilder.Redirect.DISCARD).start();
        try (Socket s = conectar(puerto); Socket ociosa = conectar(puerto)) {
            s.setSoTimeout(15_000);
            s.getOutputStream().write(primera.getBytes(StandardCharsets.ISO_8859_1));
            Thread.sleep(500);
            servidor.destroy();
            Check.equal("HTTP-032: " + caso + ", la conexión ociosa se cierra", ociosa.getInputStream().read(), -1);
            Check.that("HTTP-032: " + caso + ", deja de aceptar", !acepta(puerto));
            s.getOutputStream().write(segunda.getBytes(StandardCharsets.ISO_8859_1));
            String respuesta = new String(s.getInputStream().readAllBytes(), StandardCharsets.ISO_8859_1);
            Check.that("HTTP-032: " + caso + ", la termina", respuesta.endsWith("hola,adios"));
            Check.that("HTTP-032: " + caso + ", el proceso acaba", servidor.waitFor(15, TimeUnit.SECONDS));
            Check.equal("HTTP-032: " + caso + ", sale con 0", servidor.exitValue(), 0);
        } finally {
            servidor.destroyForcibly();
        }
    }

    private static boolean acepta(int puerto) {
        try (var s = new Socket("127.0.0.1", puerto)) {
            return s.isConnected();
        } catch (IOException rechazada) {
            return false;
        }
    }

    private static Socket conectar(int puerto) throws Exception {
        for (int intento = 0; ; intento++) {
            try {
                return new Socket("127.0.0.1", puerto);
            } catch (IOException todavia) {
                if (intento == 300) {
                    throw todavia;
                }
                Thread.sleep(100);
            }
        }
    }
}
