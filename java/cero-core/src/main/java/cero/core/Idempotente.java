package cero.core;

import cero.http.Headers;
import cero.http.HttpException;
import cero.http.HttpMethod;
import cero.http.Response;

import java.nio.charset.StandardCharsets;
import java.security.MessageDigest;
import java.security.NoSuchAlgorithmException;
import java.util.HexFormat;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;
import java.util.UUID;
import java.util.function.BiFunction;

final class Idempotente {

    static final String CABECERA = "Idempotency-Key";
    static final int TOPE_RESPUESTA = 64 << 10;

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
            repetir(previa, huella, contexto.response());
            return null;
        }

        Response respuesta = contexto.response();
        var antes = new Headers();
        for (int i = 0; i < respuesta.headers().size(); i++) {
            antes.add(respuesta.headers().name(i), respuesta.headers().value(i));
        }
        var primera = new Idempotencia.Guardada(huella, Idempotencia.Guardada.NO_CUPO);
        Object salida = null;
        Throwable fallo = null;
        Thread latido = Thread.startVirtualThread(() -> latir(id, ficha));
        try {
            try {
                salida = accion.handle(contexto);
            } catch (Throwable lanzado) {
                fallo = lanzado;
            }
            if (!respuesta.committed()) {
                try {
                    Result resultado = fallo == null ? Dispatcher.asResult(salida) : recuperar.apply(fallo, contexto);
                    primera = formar(resultado, respuesta, antes, huella);
                } catch (Throwable sinForma) {
                    fallo = new HttpException(500, "no se pudo formar la respuesta", sinForma);
                    primera = formar(Dispatcher.deError(fallo, contexto.path()), respuesta, antes, huella);
                }
            }
        } finally {
            latido.interrupt();
            guardar(id, ficha, primera);
        }
        if (!respuesta.committed()) {
            respuesta.send(primera.cuerpo());
        }
        if (fallo instanceof Error error) {
            throw error;
        }
        if (fallo instanceof Exception excepcion) {
            throw excepcion;
        }
        return salida;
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

    private void guardar(String id, String ficha, Idempotencia.Guardada primera) {
        if (primera.octetos() > TOPE_RESPUESTA) {
            LOG.warn("respuesta de idempotente() de más de 64 KiB: se entrega sin guardar y la clave queda usada");
            primera = new Idempotencia.Guardada(primera.huella(), Idempotencia.Guardada.NO_CUPO);
        }
        try {
            almacen.guardar(id, ficha, primera);
        } catch (RuntimeException fallo) {
            LOG.error("el almacén de idempotencia no pudo guardar una respuesta: se entrega igual", fallo);
        }
    }

    private static Idempotencia.Guardada formar(Result resultado, Response respuesta, Headers antes, String huella) {
        int estado = resultado.statusCode();
        if (estado < 100 || estado > 599) {
            throw new IllegalArgumentException("estado " + estado + " fuera de 100 a 599");
        }
        resultado.extraHeaders().forEach(respuesta::header);
        String tipo = null;
        byte[] cuerpo = new byte[0];
        switch (resultado.kind()) {
            case TEXT -> tipo = "text/plain; charset=utf-8";
            case HTML -> tipo = "text/html; charset=utf-8";
            case JSON -> tipo = "application/json";
            case BINARY -> cuerpo = resultado.bytes();
            case REDIRECT, REDIRECT_EXTERNAL -> {
                if (resultado.kind() == Result.Kind.REDIRECT) {
                    Response.exigirInterna(resultado.payload());
                }
                respuesta.header("Location", resultado.payload());
            }
            case EMPTY -> {
            }
        }
        if (tipo != null) {
            cuerpo = resultado.payload().getBytes(StandardCharsets.UTF_8);
            if (!respuesta.headers().has("Content-Type")) {
                respuesta.type(tipo);
            }
        }
        respuesta.status(estado);

        Map<String, String> cabeceras = new LinkedHashMap<>();
        Headers todas = respuesta.headers();
        for (int i = 0; i < todas.size(); i++) {
            String nombre = todas.name(i);
            if (!nombre.equalsIgnoreCase("Set-Cookie") && !antes.all(nombre).contains(todas.value(i))) {
                cabeceras.merge(nombre, todas.value(i), (uno, otro) -> uno + ", " + otro);
            }
        }
        return new Idempotencia.Guardada(huella, estado, cabeceras, cuerpo);
    }

    private static void repetir(Idempotencia.Guardada previa, String huella, Response respuesta) {
        if (!previa.huella().equals(huella)) {
            throw new HttpException(422, "esta Idempotency-Key ya se usó con otra petición");
        }
        if (previa.estado() == Idempotencia.Guardada.EN_CURSO) {
            throw new HttpException(409, "la petición con esta Idempotency-Key sigue en curso");
        }
        if (previa.estado() == Idempotencia.Guardada.NO_CUPO) {
            throw new HttpException(409, "la primera respuesta no se pudo guardar");
        }
        previa.cabeceras().forEach(respuesta::header);
        respuesta.status(previa.estado()).header("Idempotent-Replayed", "true").send(previa.cuerpo());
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
