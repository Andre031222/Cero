package cero.core;

import cero.http.HttpException;
import cero.http.HttpMethod;

import java.nio.charset.StandardCharsets;
import java.security.MessageDigest;
import java.security.NoSuchAlgorithmException;
import java.util.HexFormat;
import java.util.List;
import java.util.function.BiFunction;

final class Idempotente {

    static final String CABECERA = "Idempotency-Key";
    static final int TOPE_RESPUESTA = 1 << 20;

    private static final Log LOG = Log.of(Idempotente.class);

    private final Idempotencia almacen;
    private final long plazoMillis;
    private final BiFunction<Throwable, Context, Result> recuperar;

    Idempotente(Idempotencia almacen, long plazoMillis, BiFunction<Throwable, Context, Result> recuperar) {
        if (almacen == null) {
            throw new IllegalArgumentException("idempotente() necesita un almacén");
        }
        this.almacen = almacen;
        this.plazoMillis = plazoMillis;
        this.recuperar = recuperar;
    }

    Object atender(Context contexto, Endpoint accion) throws Exception {
        HttpMethod metodo = contexto.method();
        if (metodo != HttpMethod.POST && metodo != HttpMethod.PATCH
                || contexto.route().endpoint() instanceof Aviso) {
            return accion.handle(contexto);
        }
        List<String> valores = contexto.request().headers().all(CABECERA);
        if (valores.isEmpty()) {
            return accion.handle(contexto);
        }
        String clave = valores.size() == 1 ? clave(valores.getFirst()) : null;
        if (clave == null) {
            throw new HttpException(400, "Idempotency-Key no válida");
        }
        String cola = contexto.request().rawQuery();
        String huella = metodo + " " + sha256(contexto.path()) + " " + sha256(cola == null ? "" : cola)
                + " " + sha256(contexto.bodyBytes());
        Principal principal = contexto.principal();
        String id = sha256(sha256(texto(contexto.header("Authorization"))) + sha256(texto(contexto.cookie("CEROSESSION")))
                + sha256(principal == null ? "" : texto(principal.id())) + clave);

        Idempotencia.Guardada previa;
        try {
            previa = almacen.reservar(id, huella, plazoMillis);
        } catch (HttpException lleno) {
            if (lleno.status() == 503) {
                contexto.response().header("Retry-After", "60");
            }
            throw lleno;
        }
        if (previa != null) {
            return repetir(previa, huella);
        }

        Object salida;
        try {
            salida = accion.handle(contexto);
        } catch (Throwable fallo) {
            Result recuperado = recuperar.apply(fallo, contexto);
            if (recuperado != null) {
                return terminar(id, huella, contexto, recuperado);
            }
            if (fallo instanceof HttpException rechazo && rechazo.status() < 500) {
                byte[] cuerpo = Dispatcher.error(rechazo, rechazo.status(), contexto.path()).getBytes(StandardCharsets.UTF_8);
                guardar(id, huella, rechazo.status(), "application/json", cuerpo);
            } else {
                almacen.liberar(id);
            }
            throw fallo;
        }
        return terminar(id, huella, contexto, salida);
    }

    private Object terminar(String id, String huella, Context contexto, Object salida) {
        if (contexto.response().committed()) {
            usada(id, huella);
            return salida;
        }
        Result resultado;
        byte[] cuerpo;
        try {
            resultado = Dispatcher.asResult(salida);
            cuerpo = cuerpo(resultado);
        } catch (Throwable sinForma) {
            usada(id, huella);
            throw new HttpException(500, "no se pudo formar la respuesta", sinForma);
        }
        if (resultado.statusCode() >= 500) {
            almacen.liberar(id);
        } else if (cuerpo == null) {
            usada(id, huella);
        } else {
            guardar(id, huella, resultado.statusCode(), tipo(resultado), cuerpo);
        }
        return resultado;
    }

    private void usada(String id, String huella) {
        almacen.guardar(id, new Idempotencia.Guardada(huella, Idempotencia.Guardada.NO_CUPO, null, null));
    }

    private void guardar(String id, String huella, int estado, String tipo, byte[] cuerpo) {
        if (cuerpo.length > TOPE_RESPUESTA) {
            LOG.warn("respuesta de idempotente() de más de 1 MiB: se entrega sin guardar y la clave queda usada");
            usada(id, huella);
        } else {
            almacen.guardar(id, new Idempotencia.Guardada(huella, estado, tipo, cuerpo));
        }
    }

    private static Result repetir(Idempotencia.Guardada previa, String huella) {
        if (!previa.huella().equals(huella)) {
            throw new HttpException(422, "esta Idempotency-Key ya se usó con otra petición");
        }
        if (previa.estado() == Idempotencia.Guardada.EN_CURSO) {
            throw new HttpException(409, "la petición con esta Idempotency-Key sigue en curso");
        }
        if (previa.estado() == Idempotencia.Guardada.NO_CUPO) {
            throw new HttpException(409, "la primera respuesta no se pudo guardar");
        }
        Result repetida = previa.tipo() == null ? Result.noContent() : Result.bytes(previa.cuerpo(), previa.tipo());
        return repetida.status(previa.estado()).header("Idempotent-Replayed", "true");
    }

    static String clave(String valor) {
        String clave = valor.length() >= 2 && valor.startsWith("\"") && valor.endsWith("\"")
                ? valor.substring(1, valor.length() - 1) : valor;
        if (clave.isEmpty() || clave.length() > 255) {
            return null;
        }
        for (int i = 0; i < clave.length(); i++) {
            char c = clave.charAt(i);
            boolean vale = c >= 'A' && c <= 'Z' || c >= 'a' && c <= 'z' || c >= '0' && c <= '9'
                    || c == '-' || c == '_' || c == '.' || c == ':';
            if (!vale) {
                return null;
            }
        }
        return clave;
    }

    private static byte[] cuerpo(Result resultado) {
        return switch (resultado.kind()) {
            case TEXT, HTML, JSON -> resultado.payload().getBytes(StandardCharsets.UTF_8);
            case BINARY -> resultado.bytes();
            case EMPTY -> new byte[0];
            case REDIRECT, REDIRECT_EXTERNAL -> null;
        };
    }

    private static String tipo(Result resultado) {
        return switch (resultado.kind()) {
            case TEXT -> "text/plain; charset=utf-8";
            case HTML -> "text/html; charset=utf-8";
            case JSON -> "application/json";
            case BINARY -> resultado.extraHeaders().get("Content-Type");
            default -> null;
        };
    }

    private static String texto(String valor) {
        return valor == null ? "" : valor;
    }

    private static String sha256(String texto) {
        return sha256(texto.getBytes(StandardCharsets.UTF_8));
    }

    private static String sha256(byte[] datos) {
        try {
            return HexFormat.of().formatHex(MessageDigest.getInstance("SHA-256").digest(datos));
        } catch (NoSuchAlgorithmException imposible) {
            throw new IllegalStateException("la JVM no trae SHA-256", imposible);
        }
    }
}
