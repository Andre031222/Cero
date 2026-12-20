package cero.core;

import java.util.Map;

public interface Idempotencia {

    long RETENCION_MILLIS = 24L * 60 * 60 * 1000;

    Guardada reservar(String clave, String huella, String ficha);

    void renovar(String clave, String ficha);

    void guardar(String clave, String ficha, Guardada respuesta);

    default long concesionMillis() {
        return 30_000;
    }

    static Idempotencia enMemoria() {
        return enMemoria(100_000, IdempotenciaEnMemoria.tope(Runtime.getRuntime().maxMemory()));
    }

    static Idempotencia enMemoria(int entradas, long octetos) {
        return new IdempotenciaEnMemoria(entradas, octetos, RETENCION_MILLIS);
    }

    record Guardada(String huella, int estado, Map<String, String> cabeceras, byte[] cuerpo) {

        public static final int EN_CURSO = 0;
        public static final int NO_CUPO = -1;

        public Guardada(String huella, int estado) {
            this(huella, estado, Map.of(), new byte[0]);
        }

        public long octetos() {
            long suma = cuerpo.length;
            for (var cabecera : cabeceras.entrySet()) {
                suma += cabecera.getKey().length() + cabecera.getValue().length();
            }
            return suma;
        }
    }
}
