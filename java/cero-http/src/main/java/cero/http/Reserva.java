package cero.http;

import java.util.concurrent.ArrayBlockingQueue;
import java.util.concurrent.atomic.LongAdder;

final class Reserva {

    private final int tamano;
    private final ArrayBlockingQueue<byte[]> libres;
    private final LongAdder prestados = new LongAdder();

    Reserva(int tamano, int cupo) {
        this.tamano = tamano;
        this.libres = new ArrayBlockingQueue<>(cupo);
    }

    int tamano() {
        return tamano;
    }

    long prestados() {
        return prestados.sum();
    }

    byte[] tomar() {
        prestados.increment();
        byte[] libre = libres.poll();
        return libre != null ? libre : new byte[tamano];
    }

    void devolver(byte[] bufer) {
        prestados.decrement();
        libres.offer(bufer);
    }
}
