package cero.core;

import cero.http.HttpException;

import javax.crypto.Mac;
import javax.crypto.spec.SecretKeySpec;
import java.nio.charset.StandardCharsets;
import java.security.GeneralSecurityException;
import java.security.MessageDigest;
import java.util.ArrayList;
import java.util.HexFormat;
import java.util.List;
import java.util.concurrent.ConcurrentHashMap;

final class Aviso implements Endpoint {

    static final int TOPE = 1 << 20;
    private static final long EN_CURSO = Long.MAX_VALUE;

    private final Firma firma;
    private final Endpoint accion;
    private final ConcurrentHashMap<String, Long> vistos = new ConcurrentHashMap<>();
    private volatile long limpieza;

    Aviso(Firma firma, Endpoint accion) {
        if (firma == null || accion == null) {
            throw new IllegalArgumentException("un aviso necesita firma y acción");
        }
        this.firma = firma;
        this.accion = accion;
    }

    @Override
    public Object handle(Context contexto) throws Exception {
        String largo = contexto.header("Content-Length");
        if (largo != null && excede(largo)) {
            throw new HttpException(413, "el aviso pasa de 1 MiB");
        }
        byte[] cuerpo = contexto.request().body().readNBytes(TOPE + 1);
        if (cuerpo.length > TOPE) {
            throw new HttpException(413, "el aviso pasa de 1 MiB");
        }
        contexto.cuerpo(cuerpo);

        List<String> valores = contexto.request().headers().all(firma.cabecera());
        if (valores.size() != 1) {
            throw new HttpException(400, "el aviso necesita una cabecera de firma");
        }
        String t = null;
        List<byte[]> firmas = new ArrayList<>();
        for (String parte : valores.getFirst().split(",", -1)) {
            int igual = parte.indexOf('=');
            String nombre = igual < 0 ? "" : parte.substring(0, igual).strip();
            String valor = igual < 0 ? "" : parte.substring(igual + 1).strip();
            if (nombre.equals("t")) {
                if (t != null) {
                    throw new HttpException(400, "la cabecera de firma repite t");
                }
                t = valor;
            } else if (nombre.equals("v1")) {
                firmas.add(hex(valor));
            }
        }
        if (t == null || firmas.isEmpty() || !cifras(t)) {
            throw new HttpException(400, "la cabecera de firma no se puede leer");
        }

        long marca = Long.parseLong(t);
        long ahora = System.currentTimeMillis() / 1000;
        byte[] esperada = hmac(firma.secreto(), (t + ".").getBytes(StandardCharsets.US_ASCII), cuerpo);
        boolean coincide = false;
        for (byte[] presentada : firmas) {
            coincide |= MessageDigest.isEqual(esperada, presentada);
        }
        if (Math.abs(ahora - marca) > firma.toleranciaSegundos() || !coincide) {
            contexto.response().header("WWW-Authenticate", "Firma");
            throw new HttpException(401, "firma no válida");
        }

        String visto = t + ":" + HexFormat.of().formatHex(esperada);
        olvidarViejos(ahora);
        Long previo = vistos.putIfAbsent(visto, EN_CURSO);
        if (previo != null) {
            if (previo == EN_CURSO) {
                throw new HttpException(409, "este aviso se está atendiendo");
            }
            return null;
        }
        boolean atendido = false;
        try {
            try {
                Json.read(new String(cuerpo, StandardCharsets.UTF_8));
            } catch (IllegalArgumentException malFormado) {
                throw new HttpException(400, "el aviso no es JSON");
            }
            Object salida = accion.handle(contexto);
            int estado = contexto.response().committed() ? contexto.response().status()
                    : salida == null ? 204 : salida instanceof Result resultado ? resultado.statusCode() : 200;
            atendido = estado >= 200 && estado < 300;
            return salida;
        } finally {
            if (atendido) {
                vistos.put(visto, marca + firma.toleranciaSegundos());
            } else {
                vistos.remove(visto);
            }
        }
    }

    int recordados(long ahora) {
        limpieza = 0;
        olvidarViejos(ahora);
        return vistos.size();
    }

    private void olvidarViejos(long ahora) {
        if (ahora < limpieza) {
            return;
        }
        limpieza = ahora + 10;
        vistos.values().removeIf(vence -> vence < ahora);
    }

    private static boolean excede(String largo) {
        if (largo.isEmpty() || largo.length() > 18 || !cifras(largo)) {
            return false;
        }
        return Long.parseLong(largo) > TOPE;
    }

    private static boolean cifras(String texto) {
        if (texto.isEmpty() || texto.length() > 18) {
            return false;
        }
        for (int i = 0; i < texto.length(); i++) {
            char c = texto.charAt(i);
            if (c < '0' || c > '9') {
                return false;
            }
        }
        return true;
    }

    private static byte[] hex(String valor) {
        try {
            return HexFormat.of().parseHex(valor);
        } catch (IllegalArgumentException noEsHex) {
            return new byte[0];
        }
    }

    private static byte[] hmac(byte[] secreto, byte[] marca, byte[] cuerpo) {
        try {
            Mac mac = Mac.getInstance("HmacSHA256");
            mac.init(new SecretKeySpec(secreto, "HmacSHA256"));
            mac.update(marca);
            return mac.doFinal(cuerpo);
        } catch (GeneralSecurityException imposible) {
            throw new IllegalStateException("la JVM no trae HmacSHA256", imposible);
        }
    }
}
