package cero.core;

import cero.http.HttpException;
import cero.http.HttpMethod;

import java.nio.charset.StandardCharsets;
import java.security.MessageDigest;
import java.security.NoSuchAlgorithmException;
import java.util.HexFormat;
import java.util.List;
import java.util.UUID;
import java.util.function.BiFunction;

final class Idempotente {

    static final String CABECERA = "Idempotency-Key";
    static final int TOPE_RESPUESTA = 1 << 20;

    private static final Log LOG = Log.of(Idempotente.class);

    private final Idempotencia almacen;
    private final BiFunction<Throwable, Context, Result> recuperar;

    Idempotente(Idempotencia almacen, BiFunction<Throwable, Context, Result> recuperar) {
        if (almacen == null) {
            throw new IllegalArgumentException("idempotente() necesita un almacén");
        }
        this.almacen = almacen;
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

        String ficha = UUID.randomUUID().toString();
        Idempotencia.Guardada previa;
        try {
            previa = almacen.reservar(id, huella, ficha);
        } catch (RuntimeException fallo) {
            contexto.response().header("Retry-After", "60");
            if (fallo instanceof HttpException lleno && lleno.status() == 503) {
                throw lleno;
            }
            LOG.error("el almacén de idempotencia no pudo reservar una clave", fallo);
            throw new HttpException(503, "el almacén de idempotencia no responde", fallo);
        }
        if (previa != null) {
            return repetir(previa, huella);
        }

        Thread latido = Thread.startVirtualThread(() -> latir(id, ficha));
        Idempotencia.Guardada cierre = usada(huella);
        try {
            Object salida;
            try {
                salida = accion.handle(contexto);
            } catch (Throwable fallo) {
                boolean escrita = contexto.response().committed();
                salida = escrita ? null : recuperar.apply(fallo, contexto);
                if (salida == null) {
                    if (!escrita) {
                        cierre = fallo instanceof HttpException rechazo
                                ? formar(rechazo(rechazo, contexto), huella).guardada() : null;
                    } else if (falla(contexto.response().status())) {
                        cierre = null;
                    }
                    throw fallo;
                }
            }
            if (contexto.response().committed()) {
                if (falla(contexto.response().status())) {
                    cierre = null;
                }
                return salida;
            }
            Formada formada = formar(salida, huella);
            cierre = formada.guardada();
            return formada.resultado();
        } finally {
            latido.interrupt();
            cerrar(id, ficha, cierre);
        }
    }

    private void latir(String id, String ficha) {
        while (true) {
            try {
                Thread.sleep(almacen.concesionMillis() / 2);
                almacen.renovar(id, ficha);
            } catch (InterruptedException terminada) {
                return;
            } catch (RuntimeException fallo) {
                LOG.error("el almacén de idempotencia no pudo renovar una clave en curso", fallo);
            }
        }
    }

    private void cerrar(String id, String ficha, Idempotencia.Guardada cierre) {
        try {
            if (cierre == null) {
                almacen.liberar(id, ficha);
            } else {
                almacen.guardar(id, ficha, cierre);
            }
        } catch (RuntimeException fallo) {
            LOG.error("el almacén de idempotencia no pudo cerrar una clave: la respuesta se entrega igual", fallo);
        }
    }

    private record Formada(Result resultado, Idempotencia.Guardada guardada) {
    }

    private static Formada formar(Object salida, String huella) {
        try {
            Result resultado = Dispatcher.asResult(salida);
            int estado = resultado.statusCode();
            if (estado < 100 || estado > 599) {
                throw new IllegalArgumentException("estado " + estado + " fuera de 100 a 599");
            }
            byte[] cuerpo = cuerpo(resultado);
            if (falla(estado)) {
                return new Formada(resultado, null);
            }
            if (cuerpo != null && cuerpo.length > TOPE_RESPUESTA) {
                LOG.warn("respuesta de idempotente() de más de 1 MiB: se entrega sin guardar y la clave queda usada");
                cuerpo = null;
            }
            return new Formada(resultado, cuerpo == null ? usada(huella)
                    : new Idempotencia.Guardada(huella, estado, tipo(resultado), cuerpo));
        } catch (Throwable sinForma) {
            throw new HttpException(500, "no se pudo formar la respuesta", sinForma);
        }
    }

    private static Result rechazo(HttpException rechazo, Context contexto) {
        String cuerpo = Dispatcher.error(rechazo, rechazo.status(), contexto.path());
        return Result.bytes(cuerpo.getBytes(StandardCharsets.UTF_8), "application/json").status(rechazo.status());
    }

    private static boolean falla(int estado) {
        return estado >= 500 && estado <= 599;
    }

    private static Idempotencia.Guardada usada(String huella) {
        return new Idempotencia.Guardada(huella, Idempotencia.Guardada.NO_CUPO, null, null);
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
