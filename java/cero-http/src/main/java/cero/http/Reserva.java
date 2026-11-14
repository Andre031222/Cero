package cero.http;

import java.util.concurrent.ArrayBlockingQueue;
import java.util.concurrent.atomic.AtomicInteger;

final class Reserva {

    private final int tamano;
    private final ArrayBlockingQueue<byte[]> libres;
    private final AtomicInteger prestados = new AtomicInteger();

    Reserva(int tamano, int cupo) {
        this.tamano = tamano;
        this.libres = new ArrayBlockingQueue<>(cupo);
    }

    int tamano() {
        return tamano;
    }

    int prestados() {
        return prestados.get();
    }

    byte[] tomar() {
        prestados.incrementAndGet();
        byte[] libre = libres.poll();
        return libre != null ? libre : new byte[tamano];
    }

    void devolver(byte[] bufer) {
        prestados.decrementAndGet();
        libres.offer(bufer);
    }
}
