import java.io.IOException;
import java.io.InputStream;
import java.net.InetSocketAddress;
import java.net.Socket;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;

public class Ociosas {

    public static void main(String[] args) throws Exception {
        if (args.length < 2) {
            System.err.println("uso: java Ociosas <puerto> <conexiones>");
            System.exit(2);
        }
        int puerto = Integer.parseInt(args[0]);
        int cuantas = Integer.parseInt(args[1]);
        byte[] peticion = "GET /plaintext HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n".getBytes(StandardCharsets.ISO_8859_1);

        var abiertas = new ArrayList<Socket>(cuantas);
        int fallos = 0;
        for (int i = 0; i < cuantas; i++) {
            try {
                var socket = new Socket();
                socket.connect(new InetSocketAddress("127.0.0.1", puerto), 5_000);
                socket.setSoTimeout(5_000);
                socket.getOutputStream().write(peticion);
                socket.getOutputStream().flush();
                if (respuestaCompleta(socket.getInputStream())) {
                    abiertas.add(socket);
                } else {
                    fallos++;
                    socket.close();
                }
            } catch (IOException fallo) {
                fallos++;
            }
        }
        System.out.println("listas " + abiertas.size() + " fallos " + fallos);
        System.out.flush();
        Thread.sleep(Long.MAX_VALUE);
    }

    static boolean respuestaCompleta(InputStream in) throws IOException {
        var cabecera = new StringBuilder();
        while (!cabecera.toString().endsWith("\r\n\r\n")) {
            int leido = in.read();
            if (leido < 0) {
                return false;
            }
            cabecera.append((char) leido);
        }
        int largo = 0;
        for (String linea : cabecera.toString().split("\r\n")) {
            if (linea.regionMatches(true, 0, "content-length:", 0, 15)) {
                largo = Integer.parseInt(linea.substring(15).trim());
            }
        }
        return cabecera.toString().startsWith("HTTP/1.1 200") && in.readNBytes(largo).length == largo
                && !cabecera.toString().toLowerCase().contains("connection: close");
    }
}
