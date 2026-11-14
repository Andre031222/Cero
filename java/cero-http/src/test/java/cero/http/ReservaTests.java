package cero.http;

import java.io.ByteArrayInputStream;
import java.util.concurrent.atomic.AtomicInteger;
import java.util.concurrent.atomic.AtomicReferenceArray;

final class ReservaTests {

    private ReservaTests() {
    }

    static void run() throws Exception {
        Check.group("reserva de búferes");

        soltarALaVezDevuelveUnaSolaVez();
        loQueQuedaSinLeerNoSeSuelta();
    }

    private static void soltarALaVezDevuelveUnaSolaVez() throws Exception {
        int vueltas = 20_000;
        var turno = new AtomicInteger(-1);
        var hechos = new AtomicInteger();
        var lectores = new AtomicReferenceArray<ByteReader>(vueltas);
        Runnable soltador = () -> {
            for (int i = 0; i < vueltas; i++) {
                while (turno.get() < i) {
                    Thread.yield();
                }
                lectores.get(i).soltarSiVacio();
                hechos.incrementAndGet();
            }
        };
        Thread uno = Thread.ofPlatform().start(soltador);
        Thread otro = Thread.ofPlatform().start(soltador);

        int repetidos = 0;
        int descuadres = 0;
        for (int i = 0; i < vueltas; i++) {
            var reserva = new Reserva(64, 4);
            var reader = new ByteReader(new ByteArrayInputStream(new byte[] { 7 }), reserva);
            reader.read();
            lectores.set(i, reader);
            turno.set(i);
            while (hechos.get() < 2 * (i + 1)) {
                Thread.yield();
            }
            if (reserva.prestados() != 0) {
                descuadres++;
            }
            if (reserva.tomar() == reserva.tomar()) {
                repetidos++;
            }
        }
        uno.join();
        otro.join();
        Check.equal("dos hilos que sueltan el mismo búfer a la vez lo devuelven una sola vez", repetidos, 0);
        Check.equal("y la cuenta de prestados no se descuadra", descuadres, 0);
    }

    private static void loQueQuedaSinLeerNoSeSuelta() throws Exception {
        var reserva = new Reserva(512, 4);
        var reader = new ByteReader(new ByteArrayInputStream("ab".getBytes()), reserva);
        Check.equal("se lee el primer octeto", reader.read(), (int) 'a');
        reader.soltarSiVacio();
        Check.equal("con un octeto pendiente el búfer sigue prestado", reserva.prestados(), 1L);
        Check.equal("y el octeto pendiente se lee", reader.read(), (int) 'b');
        reader.soltarSiVacio();
        Check.equal("vacío, el búfer vuelve a la reserva", reserva.prestados(), 0L);
    }
}
