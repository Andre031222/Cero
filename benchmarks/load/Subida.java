import cero.http.ErrorReporter;
import cero.http.Server;
import cero.http.ServerOptions;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.Socket;
import java.nio.charset.StandardCharsets;

public class Subida {

    public static void main(String[] args) throws Exception {
        int megas = args.length > 0 ? Integer.parseInt(args[0]) : 2048;
        int rondas = args.length > 1 ? Integer.parseInt(args[1]) : 6;
        long total = (long) megas << 20;
        var opciones = ServerOptions.builder().host("127.0.0.1").port(0).maxBodyBytes(total).build();

        try (Server servidor = Server.start(opciones, (peticion, respuesta) -> {
            InputStream cuerpo = peticion.body();
            byte[] trozo = new byte[8_192];
            long leidos = 0;
            int n;
            while ((n = cuerpo.read(trozo)) > 0) {
                leidos += n;
            }
            respuesta.text(Long.toString(leidos));
        }, ErrorReporter.silent())) {
            byte[] envio = new byte[65_536];
            for (int ronda = 0; ronda < rondas; ronda++) {
                try (Socket cliente = new Socket("127.0.0.1", servidor.port())) {
                    cliente.setTcpNoDelay(true);
                    long desde = System.nanoTime();
                    OutputStream salida = cliente.getOutputStream();
                    salida.write(("POST / HTTP/1.1\r\nHost: x\r\nConnection: close\r\nContent-Length: " + total
                            + "\r\n\r\n").getBytes(StandardCharsets.ISO_8859_1));
                    for (long enviados = 0; enviados < total; enviados += envio.length) {
                        salida.write(envio, 0, (int) Math.min(envio.length, total - enviados));
                    }
                    salida.flush();
                    String respuesta = new String(cliente.getInputStream().readAllBytes(), StandardCharsets.ISO_8859_1);
                    long ms = Math.max(1, (System.nanoTime() - desde) / 1_000_000);
                    if (ronda > 0) {
                        System.out.printf("%d MB en %d ms · %d MB/s · %s%n", megas, ms, megas * 1000L / ms,
                                respuesta.endsWith(Long.toString(total)) ? "completo" : "INCOMPLETO");
                    }
                }
            }
        }
    }
}
