package cero.http;

import java.io.IOException;
import java.io.InputStream;
import java.nio.charset.StandardCharsets;

final class ChunkedBody extends InputStream {

    private final ByteReader reader;
    private final long maxBytes;
    private final int maxLineBytes;
    private final int maxTrailers;
    private long consumed;
    private long chunkRemaining;
    private boolean started;
    private boolean finished;

    ChunkedBody(ByteReader reader, long maxBytes, int maxLineBytes, int maxTrailers) {
        this.reader = reader;
        this.maxBytes = maxBytes;
        this.maxLineBytes = maxLineBytes;
        this.maxTrailers = maxTrailers;
    }

    @Override
    public int read() throws IOException {
        if (!advance()) {
            return -1;
        }
        int value = reader.read();
        if (value < 0) {
            throw new HttpException(400, "cuerpo chunked truncado");
        }
        chunkRemaining--;
        return value;
    }

    @Override
    public int read(byte[] target, int offset, int length) throws IOException {
        if (length == 0) {
            return 0;
        }
        if (!advance()) {
            return -1;
        }
        int wanted = (int) Math.min(length, chunkRemaining);
        int read = reader.read(target, offset, wanted);
        if (read < 0) {
            throw new HttpException(400, "cuerpo chunked truncado");
        }
        chunkRemaining -= read;
        return read;
    }

    boolean drained() {
        return finished;
    }

    private boolean advance() throws IOException {
        if (finished) {
            return false;
        }
        if (chunkRemaining > 0) {
            return true;
        }
        if (started) {
            expectEmptyLine();
        }
        started = true;

        long size = readChunkSize();
        if (size == 0) {
            skipTrailer();
            finished = true;
            return false;
        }
        consumed += size;
        if (consumed > maxBytes) {
            throw new HttpException(413, "cuerpo demasiado grande");
        }
        chunkRemaining = size;
        return true;
    }

    private long readChunkSize() throws IOException {
        if (!reader.leerLinea(maxLineBytes)) {
            throw new HttpException(400, "cuerpo chunked truncado");
        }
        byte[] linea = reader.linea();
        int desde = reader.inicio();
        int hasta = desde + reader.largo();
        for (int i = desde; i < hasta; i++) {
            if (linea[i] == ';') {
                hasta = i;
            }
        }
        while (desde < hasta && (linea[desde] & 0xFF) <= ' ') {
            desde++;
        }
        while (hasta > desde && (linea[hasta - 1] & 0xFF) <= ' ') {
            hasta--;
        }
        if (desde == hasta) {
            throw new HttpException(400, "tamaño de chunk vacío");
        }
        long size = 0;
        for (int i = desde; i < hasta; i++) {
            int cifra = Character.digit(linea[i], 16);
            if (cifra < 0 || size > Long.MAX_VALUE >> 4) {
                throw new HttpException(400, "tamaño de chunk inválido: "
                        + new String(linea, desde, hasta - desde, StandardCharsets.ISO_8859_1));
            }
            size = size << 4 | cifra;
        }
        return size;
    }

    private void expectEmptyLine() throws IOException {
        if (!reader.leerLinea(maxLineBytes) || reader.largo() != 0) {
            throw new HttpException(400, "separador de chunk inválido");
        }
    }

    private void skipTrailer() throws IOException {
        for (int vistos = 0; ; vistos++) {
            if (!reader.leerLinea(maxLineBytes)) {
                throw new HttpException(400, "cuerpo chunked truncado");
            }
            if (reader.largo() == 0) {
                return;
            }
            if (vistos == maxTrailers) {
                throw new HttpException(431, "demasiados trailers");
            }
        }
    }
}
