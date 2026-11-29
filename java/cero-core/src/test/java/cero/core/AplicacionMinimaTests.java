package cero.core;

import cero.http.ErrorReporter;
import cero.http.Server;

import java.io.IOException;
import java.util.Map;

final class AplicacionMinimaTests {

    private static final int PUERTO = 32417;

    private AplicacionMinimaTests() {
    }

    record Libro(String titulo, int paginas) {
    }

    static void run() throws Exception {
        puerto();
        porDefecto();
        escuchar();
    }

    private static void puerto() {
        Check.group("Aplicación mínima · el puerto de PUERTO");
        Check.equal("sin PUERTO es 8080", Cero.puerto(Map.of()), 8080);
        Check.equal("vacío también", Cero.puerto(Map.of("PUERTO", " ")), 8080);
        Check.equal("con PUERTO, ese", Cero.puerto(Map.of("PUERTO", "32418")), 32418);
        Check.equal("sin espacios alrededor", Cero.puerto(Map.of("PUERTO", " 32419\n")), 32419);
        Check.raises("un PUERTO que no es número no arranca", IllegalArgumentException.class,
                () -> Cero.puerto(Map.of("PUERTO", "ochenta")));
    }

    private static void porDefecto() {
        Check.group("Aplicación mínima · lo que no hace falta escribir");
        Server server = Cero.app().port(0).quiet().start();
        try {
            Check.equal("escucha en 127.0.0.1 si no se dice otra cosa", server.host(), "127.0.0.1");
        } finally {
            server.stop();
        }
    }

    private static void escuchar() throws Exception {
        Check.group("Aplicación mínima · rutas encadenadas y listen()");
        Cero app = Cero.app().port(PUERTO).quiet().reporter(ErrorReporter.silent())
                .get("/", c -> Map.of("hola", "mundo"))
                .get("/saludo/{nombre}", c -> Map.of("saludo", "hola, " + c.variable("nombre")))
                .post("/eco", c -> Result.json(c.json()))
                .post("/libro", c -> c.body(Libro.class))
                .put("/libro/{id}", c -> c.variables())
                .patch("/libro/{id}", c -> "parcheado " + c.variable("id"))
                .delete("/libro/{id}", c -> null);

        Thread hilo = Thread.ofVirtual().start(app::listen);
        String base = "http://127.0.0.1:" + PUERTO;
        esperar(base);
        try {
            Check.equal("GET con un mapa es JSON", Cliente.get(base + "/").body(), "{\"hola\":\"mundo\"}");
            Check.equal("variable() lee la ruta", Cliente.get(base + "/saludo/ana").body(),
                    "{\"saludo\":\"hola, ana\"}");
            Check.equal("json() devuelve el cuerpo leído", Cliente.post(base + "/eco", "{\"a\":[1,2]}").body(),
                    "{\"a\":[1,2]}");
            Check.equal("y una cadena JSON sigue siendo JSON", Cliente.post(base + "/eco", "\"x\"").body(),
                    "\"x\"");

            var mala = Cliente.post(base + "/eco", "no es json");
            Check.equal("un cuerpo que no es JSON da 400 sin try", mala.statusCode(), 400);
            Check.that("con el motivo", mala.body().contains("no es JSON"));
            Check.equal("vacío también da 400", Cliente.post(base + "/eco", "").statusCode(), 400);

            Check.equal("body(tipo) liga el JSON", Cliente.post(base + "/libro",
                    "{\"titulo\":\"Cero\",\"paginas\":3}").body(), "{\"titulo\":\"Cero\",\"paginas\":3}");
            Check.equal("body(tipo) con JSON roto da 400",
                    Cliente.post(base + "/libro", "{\"titulo\"").statusCode(), 400);
            Check.equal("body(tipo) con un JSON que no encaja da 400",
                    Cliente.post(base + "/libro", "{\"paginas\":\"muchas\"}").statusCode(), 400);

            Check.equal("PUT y variables()", Cliente.method(base + "/libro/7", "PUT").body(), "{\"id\":\"7\"}");
            Check.equal("PATCH", Cliente.method(base + "/libro/7", "PATCH").body(), "parcheado 7");
            Check.equal("DELETE que devuelve null es 204",
                    Cliente.method(base + "/libro/7", "DELETE").statusCode(), 204);
        } finally {
            hilo.interrupt();
            hilo.join(5_000);
        }
        Check.that("interrumpir listen() lo devuelve", !hilo.isAlive());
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
