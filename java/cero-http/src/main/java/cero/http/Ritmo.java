package cero.http;

import java.io.IOException;
import java.io.OutputStream;

final class Ritmo extends OutputStream {

    private static final int MINIMO = 1 << 20;

    private final OutputStream destino;
    private final long plazo;
    private long gastado;
    private int avanzado;
    private volatile long hasta;

    Ritmo(OutputStream destino, int plazoMillis) {
        this.destino = destino;
        this.plazo = plazoMillis * 1_000_000L;
    }

    long hasta() {
        return hasta;
    }

    void empezar() {
        gastado = 0;
        avanzado = 0;
    }

    @Override
    public void write(int octeto) throws IOException {
        write(new byte[] { (byte) octeto }, 0, 1);
    }

    @Override
    public void write(byte[] datos, int desde, int largo) throws IOException {
        for (int fin = desde + largo; desde < fin; ) {
            int trozo = Math.min(fin - desde, MINIMO - avanzado);
            long inicio = System.nanoTime();
            long limite = inicio + plazo - gastado;
            hasta = limite == 0 ? 1 : limite;
            try {
                destino.write(datos, desde, trozo);
            } finally {
                hasta = 0;
            }
            gastado += System.nanoTime() - inicio;
            avanzado += trozo;
            desde += trozo;
            if (avanzado == MINIMO) {
                empezar();
            }
        }
    }

    @Override
    public void flush() throws IOException {
        destino.flush();
    }

    @Override
    public void close() throws IOException {
        destino.close();
    }
}
