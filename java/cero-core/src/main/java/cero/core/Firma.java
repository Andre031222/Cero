package cero.core;

import java.nio.charset.StandardCharsets;
import java.time.Duration;

public final class Firma {

    private final byte[] secreto;
    private final String cabecera;
    private final Duration tolerancia;

    private Firma(byte[] secreto, String cabecera, Duration tolerancia) {
        this.secreto = secreto;
        this.cabecera = cabecera;
        this.tolerancia = tolerancia;
    }

    public static Firma de(String secreto) {
        byte[] octetos = secreto == null ? new byte[0] : secreto.getBytes(StandardCharsets.UTF_8);
        if (octetos.length < 16) {
            throw new IllegalArgumentException("el secreto de un aviso necesita al menos 16 octetos");
        }
        return new Firma(octetos, "Firma", Duration.ofSeconds(300));
    }

    public Firma cabecera(String nombre) {
        if (nombre == null || nombre.isBlank()) {
            throw new IllegalArgumentException("la cabecera de firma necesita un nombre");
        }
        return new Firma(secreto, nombre, tolerancia);
    }

    public Firma tolerancia(Duration valor) {
        if (valor == null || valor.isNegative() || valor.isZero()) {
            throw new IllegalArgumentException("la tolerancia de un aviso tiene que ser positiva");
        }
        return new Firma(secreto, cabecera, valor);
    }

    byte[] secreto() {
        return secreto;
    }

    String cabecera() {
        return cabecera;
    }

    long toleranciaSegundos() {
        return tolerancia.toSeconds();
    }

    @Override
    public String toString() {
        return "Firma[" + cabecera + "]";
    }
}
