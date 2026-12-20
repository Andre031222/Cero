package cero.core;

import cero.http.Request;
import cero.http.Response;
import cero.http.Server;
import cero.http.ServerOptions;

import java.util.ArrayList;
import java.util.Map;
import java.util.concurrent.atomic.AtomicInteger;

class Conforme {

    static final String SECRETO = "cero-conformidad-pagos-no-es-un-secreto";

    void main(String[] args) throws InterruptedException {
        var opciones = ServerOptions.builder().host("127.0.0.1")
                .port(args.length > 0 ? Integer.parseInt(args[0]) : ServerOptions.portFrom(System.getenv("PUERTO")));
        if (args.length > 1) {
            int plazo = Integer.parseInt(args[1]);
            opciones.idleTimeoutMillis(2 * plazo).writeTimeoutMillis(plazo);
        }
        aplicacion().options(opciones.build()).quiet().start().awaitSigterm();
    }

    static Cero aplicacion() {
        var avisos = new AtomicInteger();
        var cobros = new AtomicInteger();
        var csrf = Csrf.enabled().exempt("/pagos/cobro");
        return Cero.app()
                .use((c, siguiente) -> {
                    if (c.path().equals("/pagos/protegido")) {
                        Csrf.token(c);
                    }
                    return c.path().startsWith("/pagos/") ? csrf.handle(c, siguiente) : siguiente.proceed(c);
                })
                .idempotente()
                .aviso("/pagos/aviso", SECRETO, c -> {
                    var evento = (Map<?, ?>) c.json();
                    if ("falla".equals(evento.get("tipo"))) {
                        throw new IllegalStateException("la acción del aviso falló");
                    }
                    if (evento.get("espera") instanceof Number espera) {
                        Thread.sleep(espera.longValue());
                    }
                    avisos.incrementAndGet();
                    return Map.of("id", evento.get("id"));
                })
                .post("/pagos/cobro", c -> {
                    var cobro = (Map<?, ?>) c.json();
                    int numero = cobros.incrementAndGet();
                    if (cobro.get("espera") instanceof Number espera) {
                        Thread.sleep(espera.longValue());
                    }
                    if (Boolean.TRUE.equals(cobro.get("falla"))) {
                        throw new IllegalStateException("el cobro falló");
                    }
                    if (Boolean.TRUE.equals(cobro.get("irrepresentable"))) {
                        var ciclo = new ArrayList<Object>();
                        ciclo.add(ciclo);
                        return ciclo;
                    }
                    if (cobro.get("relleno") instanceof Number relleno) {
                        return Map.of("cobro", numero, "monto", cobro.get("monto"), "relleno", "a".repeat(relleno.intValue()));
                    }
                    return Map.of("cobro", numero, "monto", cobro.get("monto"));
                })
                .post("/pagos/protegido", c -> "protegido")
                .get("/pagos/cuenta", c -> Map.of("avisos", avisos.get(), "cobros", cobros.get()))
                .fallback(Conforme::rutas);
    }

    private static void rutas(Request peticion, Response respuesta) {
        switch (peticion.path()) {
            case "/eco" -> respuesta.send(peticion.bodyBytes());
            case "/cabecera" -> respuesta.header("X-Valor", peticion.bodyText()).text("ok");
            case "/grande" -> respuesta.text("x".repeat(1 << 20));
            case "/descarga" -> respuesta.text("x".repeat(32 << 20));
            default -> respuesta.text("cero, conforme\n");
        }
    }
}
