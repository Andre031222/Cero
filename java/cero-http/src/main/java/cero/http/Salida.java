package cero.http;

import java.io.IOException;
import java.io.OutputStream;

final class Salida extends OutputStream {

    private final OutputStream destino;
    private final Reserva reserva;
    private byte[] bufer;
    private int cuenta;

    Salida(OutputStream destino, Reserva reserva) {
        this.destino = destino;
        this.reserva = reserva;
    }

    @Override
    public synchronized void write(int octeto) throws IOException {
        if (bufer == null) {
            bufer = reserva.tomar();
        } else if (cuenta == bufer.length) {
            vaciar();
        }
        bufer[cuenta++] = (byte) octeto;
    }

    @Override
    public synchronized void write(byte[] datos, int desde, int largo) throws IOException {
        if (largo >= reserva.tamano()) {
            vaciar();
            destino.write(datos, desde, largo);
            return;
        }
        if (bufer == null) {
            bufer = reserva.tomar();
        } else if (largo > bufer.length - cuenta) {
            vaciar();
        }
        System.arraycopy(datos, desde, bufer, cuenta, largo);
        cuenta += largo;
    }

    @Override
    public synchronized void flush() throws IOException {
        vaciar();
        if (bufer != null) {
            reserva.devolver(bufer);
            bufer = null;
        }
        destino.flush();
    }

    @Override
    public void close() throws IOException {
        try (OutputStream cerrar = destino) {
            flush();
        }
    }

    private void vaciar() throws IOException {
        if (cuenta > 0) {
            destino.write(bufer, 0, cuenta);
            cuenta = 0;
        }
    }
}
