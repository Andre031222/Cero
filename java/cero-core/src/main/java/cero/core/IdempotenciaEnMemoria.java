package cero.core;

import cero.http.HttpException;

import java.util.HashMap;
import java.util.Map;

final class IdempotenciaEnMemoria implements Idempotencia {

    private record Entrada(Guardada guardada, String ficha, long vence) {
    }

    private final int maxEntradas;
    private final long maxOctetos;
    private final Map<String, Entrada> entradas = new HashMap<>();
    private final long retencionMillis;
    private long octetos;
    private long purga;

    IdempotenciaEnMemoria(int maxEntradas, long maxOctetos, long retencionMillis) {
        if (maxEntradas <= 0 || maxOctetos <= 0) {
            throw new IllegalArgumentException("el almacén de idempotencia necesita topes positivos");
        }
        this.maxEntradas = maxEntradas;
        this.maxOctetos = maxOctetos;
        this.retencionMillis = retencionMillis;
    }

    @Override
    public synchronized Guardada reservar(String clave, String huella, String ficha) {
        long ahora = System.currentTimeMillis();
        Entrada previa = entradas.get(clave);
        if (previa != null && previa.vence() > ahora) {
            return previa.guardada();
        }
        quitar(clave);
        var enCurso = new Guardada(huella, Guardada.EN_CURSO, null, null);
        if (ahora >= purga && (entradas.size() >= maxEntradas || octetos + peso(clave, enCurso) > maxOctetos)) {
            purga = ahora + 5_000;
            entradas.values().removeIf(entrada -> entrada.vence() <= ahora);
            recontar();
        }
        if (entradas.size() >= maxEntradas || octetos + peso(clave, enCurso) > maxOctetos) {
            throw new HttpException(503, "el almacén de idempotencia está lleno");
        }
        poner(clave, new Entrada(enCurso, ficha, Long.MAX_VALUE));
        return null;
    }

    @Override
    public void renovar(String clave, String ficha) {
    }

    @Override
    public synchronized void guardar(String clave, String ficha, Guardada respuesta) {
        if (!enCurso(clave, ficha)) {
            return;
        }
        quitar(clave);
        if (octetos + peso(clave, respuesta) > maxOctetos) {
            respuesta = new Guardada(respuesta.huella(), Guardada.NO_CUPO, null, null);
        }
        poner(clave, new Entrada(respuesta, ficha, System.currentTimeMillis() + retencionMillis));
    }

    @Override
    public synchronized void liberar(String clave, String ficha) {
        if (enCurso(clave, ficha)) {
            quitar(clave);
        }
    }

    private boolean enCurso(String clave, String ficha) {
        Entrada actual = entradas.get(clave);
        return actual != null && actual.guardada().estado() == Guardada.EN_CURSO && actual.ficha().equals(ficha);
    }

    private void poner(String clave, Entrada entrada) {
        entradas.put(clave, entrada);
        octetos += peso(clave, entrada.guardada());
    }

    private void quitar(String clave) {
        Entrada fuera = entradas.remove(clave);
        if (fuera != null) {
            octetos -= peso(clave, fuera.guardada());
        }
    }

    private void recontar() {
        octetos = 0;
        entradas.forEach((clave, entrada) -> octetos += peso(clave, entrada.guardada()));
    }

    private static long peso(String clave, Guardada guardada) {
        long reserva = guardada.estado() == Guardada.EN_CURSO ? Idempotente.TOPE_RESPUESTA : 0;
        return clave.length() + guardada.octetos() + reserva;
    }
}
