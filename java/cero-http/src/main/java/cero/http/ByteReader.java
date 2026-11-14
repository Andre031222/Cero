package cero.http;

import java.io.IOException;
import java.io.InputStream;
import java.nio.charset.StandardCharsets;
import java.util.Arrays;
import java.util.concurrent.atomic.AtomicReferenceFieldUpdater;

final class ByteReader {

    private static final AtomicReferenceFieldUpdater<ByteReader, byte[]> SUELTO =
            AtomicReferenceFieldUpdater.newUpdater(ByteReader.class, byte[].class, "buffer");

    private final InputStream source;
    private final Reserva reserva;
    private volatile byte[] buffer;
    private int position;
    private int limit;
    private byte[] linea;
    private int inicio;
    private int largo;

    ByteReader(InputStream source, Reserva reserva) {
        this.source = source;
        this.reserva = reserva;
    }

    void soltarSiVacio() {
        if (position == limit) {
            byte[] suelto = SUELTO.getAndSet(this, null);
            if (suelto != null) {
                position = 0;
                limit = 0;
                reserva.devolver(suelto);
            }
        }
    }

    boolean esperar() throws IOException {
        if (position < limit) {
            return true;
        }
        soltarSiVacio();
        int primero = source.read();
        if (primero < 0) {
            return false;
        }
        byte[] destino = reserva.tomar();
        destino[0] = (byte) primero;
        buffer = destino;
        position = 0;
        limit = 1;
        int listos = Math.min(source.available(), destino.length - 1);
        if (listos > 0) {
            limit += Math.max(0, source.read(destino, 1, listos));
        }
        return true;
    }

    InputStream asInputStream() {
        return new InputStream() {

            @Override
            public int read() throws IOException {
                return position == limit && !esperar() ? -1 : ByteReader.this.read();
            }

            @Override
            public int read(byte[] target, int offset, int length) throws IOException {
                return ByteReader.this.read(target, offset, length);
            }
        };
    }

    int read() throws IOException {
        if (position == limit && !fill()) {
            return -1;
        }
        return buffer[position++] & 0xFF;
    }

    int read(byte[] target, int offset, int length) throws IOException {
        if (length == 0) {
            return 0;
        }
        if (position == limit) {
            if (length >= reserva.tamano()) {
                soltarSiVacio();
                return source.read(target, offset, length);
            }
            if (!fill()) {
                return -1;
            }
        }
        int available = Math.min(length, limit - position);
        System.arraycopy(buffer, position, target, offset, available);
        position += available;
        return available;
    }

    String readLine(int maxBytes) throws IOException {
        return leerLinea(maxBytes) ? new String(linea, inicio, largo, StandardCharsets.ISO_8859_1) : null;
    }

    byte[] linea() {
        return linea;
    }

    int inicio() {
        return inicio;
    }

    int largo() {
        return largo;
    }

    boolean leerLinea(int maxBytes) throws IOException {
        byte[] overflow = null;
        int overflowLength = 0;

        while (true) {
            if (position == limit && !fill()) {
                if (overflowLength == 0) {
                    return false;
                }
                throw new HttpException(400, "línea incompleta");
            }

            int newline = indexOfNewline();
            int end = newline >= 0 ? newline : limit;
            int chunk = end - position;

            if (overflowLength + chunk > maxBytes) {
                throw new HttpException(431, "línea demasiado larga");
            }

            if (newline >= 0 && overflow == null) {
                return entregar(buffer, position, chunk, newline + 1);
            }

            if (overflow == null) {
                overflow = new byte[Math.max(128, chunk * 2)];
            } else if (overflowLength + chunk > overflow.length) {
                overflow = Arrays.copyOf(overflow, Math.max(overflow.length * 2, overflowLength + chunk));
            }
            System.arraycopy(buffer, position, overflow, overflowLength, chunk);
            overflowLength += chunk;
            position = end;

            if (newline >= 0) {
                return entregar(overflow, 0, overflowLength, newline + 1);
            }
        }
    }

    private boolean entregar(byte[] origen, int desde, int cuantos, int siguiente) {
        linea = origen;
        inicio = desde;
        largo = cuantos > 0 && origen[desde + cuantos - 1] == '\r' ? cuantos - 1 : cuantos;
        position = siguiente;
        return true;
    }

    private int indexOfNewline() {
        byte[] leidos = buffer;
        for (int i = position; i < limit; i++) {
            if (leidos[i] == '\n') {
                return i;
            }
        }
        return -1;
    }

    private boolean fill() throws IOException {
        byte[] destino = buffer;
        if (destino == null) {
            destino = reserva.tomar();
            buffer = destino;
        }
        position = 0;
        limit = 0;
        int leidos = source.read(destino, 0, destino.length);
        limit = Math.max(0, leidos);
        return leidos > 0;
    }
}
