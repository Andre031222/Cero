package cero.core;

import cero.http.ErrorReporter;
import cero.http.Server;
import cero.http.ServerOptions;

import java.io.IOException;
import java.net.URI;
import java.net.http.HttpResponse;
import java.time.Duration;
import java.time.LocalDate;
import java.time.LocalTime;
import java.util.List;
import java.util.Map;
import java.util.Optional;
import java.util.Set;
import java.util.concurrent.CompletableFuture;
import java.util.concurrent.CountDownLatch;
import java.util.concurrent.TimeUnit;
import java.util.concurrent.atomic.AtomicBoolean;

final class AplicacionMinimaTests {

    private static final int PUERTO = 32417;

    private AplicacionMinimaTests() {
    }

    record Libro(String titulo, int paginas) {
    }

    record Etiquetado(Set<String> etiquetas, List<Integer> notas) {
    }

    record Fechado(LocalDate dia) {
    }

    record ConOpcional(Optional<String> nombre) {
    }

    record ConDuracion(Duration plazo) {
    }

    record ConUri(URI sitio) {
    }

    record ConHora(LocalTime hora) {
    }

    static void run() throws Exception {
        puerto();
        formaCorta();
        escuchar();
    }

    private static void puerto() {
        Check.group("Aplicación mínima · el puerto de PUERTO");
        Check.equal("HTTP-031: sin PUERTO es 8080", ServerOptions.portFrom(null), 8080);
        Check.equal("con PUERTO, ese", ServerOptions.portFrom("32418"), 32418);
        Check.equal("el último puerto vale", ServerOptions.portFrom("65535"), 65535);
        for (String malo : List.of("", "0", "65536", "99999999999", "+80", "-1", " 80", "80 ", "8o", "ochenta", "٨٠")) {
            Check.raises("HTTP-031: PUERTO=\"" + malo + "\" no arranca", IllegalArgumentException.class,
                    () -> ServerOptions.portFrom(malo));
        }
        try {
            ServerOptions.portFrom("x");
        } catch (IllegalArgumentException rechazo) {
            Check.that("HTTP-031: y el error nombra PUERTO", rechazo.getMessage().startsWith("PUERTO=\"x\""));
        }
    }

    private static void formaCorta() {
        Check.group("Aplicación mínima · listen() pone 127.0.0.1 y PUERTO");
        Server corto = Cero.app().quiet().escuchando(Map.of("PUERTO", "32418"));
        try {
            Check.equal("escucha en 127.0.0.1", corto.host(), "127.0.0.1");
            Check.equal("en el puerto de PUERTO", corto.port(), 32418);
        } finally {
            corto.stop();
        }
        Server dado = Cero.app().quiet().port(32419).escuchando(Map.of("PUERTO", "32418"));
        try {
            Check.equal("el puerto dado manda sobre PUERTO", dado.port(), 32419);
        } finally {
            dado.stop();
        }
    }

    private static void escuchar() throws Exception {
        Check.group("Aplicación mínima · rutas encadenadas y listen()");
        var dentro = new CountDownLatch(1);
        var terminado = new AtomicBoolean();
        var volvioTrasTerminar = new AtomicBoolean();
        Cero app = Cero.app().port(PUERTO).quiet().reporter(ErrorReporter.silent())
                .get("/", c -> Map.of("hola", "mundo"))
                .get("/saludo/{nombre}", c -> Map.of("saludo", "hola, " + c.variable("nombre")))
                .post("/eco", c -> Result.json(c.json()))
                .post("/libro", c -> c.body(Libro.class))
                .post("/etiquetas", c -> c.body(Etiquetado.class))
                .post("/fecha", c -> c.body(Fechado.class))
                .post("/opcional", c -> c.body(ConOpcional.class))
                .post("/duracion", c -> c.body(ConDuracion.class))
                .post("/uri", c -> c.body(ConUri.class))
                .post("/hora", c -> c.body(ConHora.class))
                .put("/libro/{id}", c -> c.variables())
                .patch("/libro/{id}", c -> "parcheado " + c.variable("id"))
                .delete("/libro/{id}", c -> null)
                .get("/lento", c -> {
                    dentro.countDown();
                    Thread.sleep(700);
                    terminado.set(true);
                    return "terminé";
                });

        Thread hilo = Thread.ofVirtual().start(() -> {
            app.listen();
            volvioTrasTerminar.set(terminado.get());
        });
        String base = "http://127.0.0.1:" + PUERTO;
        esperar(base);
        CompletableFuture<HttpResponse<String>> lenta = null;
        try {
            Check.equal("GET con un mapa es JSON", Cliente.get(base + "/").body(), "{\"hola\":\"mundo\"}");
            Check.equal("variable() lee la ruta", Cliente.get(base + "/saludo/ana").body(),
                    "{\"saludo\":\"hola, ana\"}");
            for (String eco : List.of("{\"a\":[1,2]}", "\"x\"", "null", "3", "-7", "2.5", "12345678901234567890",
                    "-98765432109876543210", "1e400", "[]")) {
                Check.equal("json() devuelve " + eco + " tal cual", Cliente.post(base + "/eco", eco).body(), eco);
            }

            var mala = Cliente.post(base + "/eco", "no es json");
            Check.equal("un cuerpo que no es JSON da 400 sin try", mala.statusCode(), 400);
            Check.that("con el motivo", mala.body().contains("no es JSON"));
            Check.equal("vacío también da 400", Cliente.post(base + "/eco", "").statusCode(), 400);

            Check.equal("body(tipo) liga el JSON", Cliente.post(base + "/libro",
                    "{\"titulo\":\"Cero\",\"paginas\":3}").body(), "{\"titulo\":\"Cero\",\"paginas\":3}");
            Check.equal("body(tipo) con JSON roto da 400",
                    Cliente.post(base + "/libro", "{\"titulo\"").statusCode(), 400);
            var noEncaja = Cliente.post(base + "/libro", "{\"paginas\":\"muchas\"}");
            Check.equal("body(tipo) con un JSON que no encaja da 400", noEncaja.statusCode(), 400);
            Check.that("sin nombres de tipos de Java en el 400", !noEncaja.body().contains("Libro")
                    && !noEncaja.body().contains("Integer") && !noEncaja.body().contains("String"));
            Check.equal("Set y List con su tipo", Cliente.post(base + "/etiquetas",
                    "{\"etiquetas\":[\"a\",\"b\",\"a\"],\"notas\":[1,2]}").body(),
                    "{\"etiquetas\":[\"a\",\"b\"],\"notas\":[1,2]}");
            Check.equal("una fecha mal escrita es del cliente: 400",
                    Cliente.post(base + "/fecha", "{\"dia\":\"31 de enero\"}").statusCode(), 400);
            Check.equal("una fecha bien escrita se liga",
                    Cliente.post(base + "/fecha", "{\"dia\":\"2026-01-31\"}").body(), "{\"dia\":\"2026-01-31\"}");
            for (String sinSoporte : List.of("/opcional", "/duracion", "/uri", "/hora")) {
                Check.equal("un tipo que Json no sabe ligar es fallo del servidor: 500 en " + sinSoporte,
                        Cliente.post(base + sinSoporte, "{\"nombre\":\"x\",\"plazo\":\"PT1S\",\"sitio\":\"x\","
                                + "\"hora\":\"10:00\"}").statusCode(), 500);
            }

            Check.equal("PUT y variables()", Cliente.method(base + "/libro/7", "PUT").body(), "{\"id\":\"7\"}");
            Check.equal("PATCH", Cliente.method(base + "/libro/7", "PATCH").body(), "parcheado 7");
            Check.equal("DELETE que devuelve null es 204",
                    Cliente.method(base + "/libro/7", "DELETE").statusCode(), 204);

            lenta = CompletableFuture.supplyAsync(() -> {
                try {
                    return Cliente.get(base + "/lento");
                } catch (Exception fallo) {
                    throw new IllegalStateException(fallo);
                }
            });
            Check.that("la petición lenta está dentro", dentro.await(5, TimeUnit.SECONDS));
        } finally {
            hilo.interrupt();
        }
        var terminada = lenta.get(10, TimeUnit.SECONDS);
        Check.equal("interrumpir listen() deja terminar la petición en curso", terminada.body(), "terminé");
        hilo.join(15_000);
        Check.that("y listen() vuelve", !hilo.isAlive());
        Check.that("después de la petición en curso, no antes", volvioTrasTerminar.get());
        Check.that("y deja de escuchar", !responde(base));
    }

    private static void esperar(String base) throws Exception {
        for (int intento = 0; intento < 100; intento++) {
            if (responde(base)) {
                return;
            }
            Thread.sleep(50);
        }
        throw new IllegalStateException("listen() no arrancó en " + base);
    }

    private static boolean responde(String base) throws Exception {
        try {
            Cliente.get(base + "/");
            return true;
        } catch (IOException cerrado) {
            return false;
        }
    }
}
