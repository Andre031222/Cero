package cero.core;

public interface Idempotencia {

    long RETENCION_MILLIS = 24L * 60 * 60 * 1000;

    Guardada reservar(String clave, String huella, String ficha);

    void renovar(String clave, String ficha);

    void guardar(String clave, String ficha, Guardada respuesta);

    void liberar(String clave, String ficha);

    default long concesionMillis() {
        return 30_000;
    }

    static Idempotencia enMemoria() {
        return enMemoria(100_000, 256L << 20);
    }

    static Idempotencia enMemoria(int entradas, long octetos) {
        return new IdempotenciaEnMemoria(entradas, octetos, RETENCION_MILLIS);
    }

    record Guardada(String huella, int estado, String tipo, byte[] cuerpo) {

        public static final int EN_CURSO = 0;
        public static final int NO_CUPO = -1;

        public long octetos() {
            return huella.length() + (tipo == null ? 0 : "Content-Type".length() + tipo.length()) + (cuerpo == null ? 0 : cuerpo.length);
        }
    }
}
