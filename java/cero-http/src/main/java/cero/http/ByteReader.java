package cero.http;

import java.io.ByteArrayInputStream;
import java.io.IOException;
import java.io.InputStream;
import java.io.SequenceInputStream;
import java.util.Arrays;

final class ByteReader {

    private final InputStream source;
    private final Reserva reserva;
    private byte[] buffer;
    private int position;
    private int limit;
    private byte[] linea;
    private int inicio;
    private int largo;

    ByteReader(InputStream source, Reserva reserva) {
        this.source = source;
        this.reserva = reserva;
    }

    synchronized void soltarSiVacio() {
        if (position == limit && buffer != null && linea != buffer) {
            reserva.devolver(buffer);
            buffer = null;
            position = 0;
            limit = 0;
        }
    }

    synchronized void soltarTrasCabeceras() {
        linea = null;
        soltarSiVacio();
    }

    synchronized boolean hayDatos() throws IOException {
        return position < limit || source.available() > 0;
    }

    synchronized boolean esperar() throws IOException {
        if (position < limit) {
            return true;
        }
        linea = null;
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

    synchronized InputStream soltarResto() {
        byte[] resto = buffer == null ? new byte[0] : Arrays.copyOfRange(buffer, position, limit);
        position = limit;
        linea = null;
        soltarSiVacio();
        return new SequenceInputStream(new ByteArrayInputStream(resto), source);
    }

    InputStream asInputStream() {
        return new InputStream() {

            @Override
            public int read() throws IOException {
                return leerEsperando();
            }

            @Override
            public int read(byte[] target, int offset, int length) throws IOException {
                return ByteReader.this.read(target, offset, length);
            }
        };
    }

    private synchronized int leerEsperando() throws IOException {
        return esperar() ? buffer[position++] & 0xFF : -1;
    }

    synchronized int read() throws IOException {
        if (position == limit && !fill()) {
            return -1;
        }
        return buffer[position++] & 0xFF;
    }

    synchronized int read(byte[] target, int offset, int length) throws IOException {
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

    synchronized byte[] linea() {
        return linea;
    }

    synchronized int inicio() {
        return inicio;
    }

    synchronized int largo() {
        return largo;
    }

    synchronized boolean leerLinea(int maxBytes) throws IOException {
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
        for (int i = position; i < limit; i++) {
            if (buffer[i] == '\n') {
                return i;
            }
        }
        return -1;
    }

    private boolean fill() throws IOException {
        if (buffer == null) {
            buffer = reserva.tomar();
        }
        position = 0;
        limit = 0;
        int leidos = source.read(buffer, 0, buffer.length);
        limit = Math.max(0, leidos);
        return leidos > 0;
    }
}
