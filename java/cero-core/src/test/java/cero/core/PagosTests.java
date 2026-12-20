package cero.core;

import cero.http.ErrorReporter;
import cero.http.HttpException;
import cero.http.Server;
import cero.http.ServerOptions;

import javax.crypto.Mac;
import javax.crypto.spec.SecretKeySpec;
import java.io.ByteArrayOutputStream;
import java.net.Socket;
import java.nio.charset.StandardCharsets;
import java.time.Duration;
import java.util.ArrayList;
import java.util.HashMap;
import java.util.HexFormat;
import java.util.List;
import java.util.Map;
import java.util.concurrent.CompletableFuture;
import java.util.concurrent.atomic.AtomicInteger;
import java.util.concurrent.atomic.AtomicReference;

final class PagosTests {

    private static final String SECRETO = "secreto-de-prueba-de-pagos";

    private static int puerto;

    private PagosTests() {
    }

    record Vuelta(int estado, String cabeza, String cuerpo) {
        String cabecera(String nombre) {
            for (String linea : cabeza.split("\r\n")) {
                int dos = linea.indexOf(':');
                if (dos > 0 && linea.substring(0, dos).equalsIgnoreCase(nombre)) {
                    return linea.substring(dos + 1).strip();
                }
            }
            return null;
        }
    }

    static void run() throws Exception {
        var avisos = new AtomicInteger();
        var cobros = new AtomicInteger();
        var lineas = new ArrayList<String>();
        Log.destino(lineas::add);
        var corto = new Aviso(Firma.de(SECRETO).tolerancia(Duration.ofSeconds(1)), c -> null);
        Cero app = Cero.app().port(0).quiet().reporter(ErrorReporter.silent())
                .use(Csrf.enabled().exempt("/cobro", "/enorme", "/galleta"))
                .idempotente()
                .aviso("/aviso", SECRETO, c -> {
                    var evento = (Map<?, ?>) c.json();
                    if ("falla".equals(evento.get("tipo"))) {
                        throw new IllegalStateException("falló");
                    }
                    if (evento.get("espera") instanceof Number espera) {
                        Thread.sleep(espera.longValue());
                    }
                    avisos.incrementAndGet();
                    return Map.of("id", evento.get("id"));
                })
                .aviso("/stripe", Firma.de(SECRETO).cabecera("Stripe-Signature").tolerancia(Duration.ofSeconds(30)),
                        c -> "recibido")
                .post("/cobro", c -> {
                    var cobro = (Map<?, ?>) c.json();
                    int numero = cobros.incrementAndGet();
                    if (cobro.get("espera") instanceof Number espera) {
                        Thread.sleep(espera.longValue());
                    }
                    if (Boolean.TRUE.equals(cobro.get("falla"))) {
                        throw new IllegalStateException("falló");
                    }
                    if (Boolean.TRUE.equals(cobro.get("irrepresentable"))) {
                        var ciclo = new ArrayList<Object>();
                        ciclo.add(ciclo);
                        return ciclo;
                    }
                    return Map.of("cobro", numero);
                })
                .post("/protegido", c -> "protegido")
                .post("/galleta", c -> {
                    c.session().set("visto", "si");
                    return "galleta";
                })
                .post("/enorme", c -> {
                    cobros.incrementAndGet();
                    return "x".repeat(64 << 10);
                });
        app.router().post("/corto", corto);
        Server servidor = app.start();
        puerto = servidor.port();
        try {
            avisos(avisos, lineas, corto);
            idempotencia(cobros, lineas);
        } finally {
            servidor.stop();
            Log.destino(System.out::println);
        }
        almacen();
        revision();
        reservasYRespuestas();
    }

    static final class Rechazo extends RuntimeException {
        Rechazo(String mensaje) {
            super(mensaje);
        }
    }

    static final AtomicInteger CONTROLADOS = new AtomicInteger();

    @Route("/ctl")
    static final class Cobros {

        @Post("/cobrar")
        public Object cobrar() {
            CONTROLADOS.incrementAndGet();
            throw new Rechazo("sin fondos");
        }

        @Post("/privado")
        @RequireAuth
        public Object privado() {
            return Map.of("n", CONTROLADOS.incrementAndGet());
        }

        @OnError(Rechazo.class)
        public Object rechazo(Rechazo r) {
            return Result.json(Map.of("motivo", r.getMessage())).status(402);
        }
    }

    private static void revision() throws Exception {
        Check.group("pagos · revisión");
        var cobros = new AtomicInteger();
        var avisos = new AtomicInteger();
        Server servidor = Cero.app().port(0).quiet().reporter(ErrorReporter.silent())
                .controllers(Cobros.class)
                .idempotente()
                .authenticator(c -> c.header("X-Api-Key") == null ? null : Principal.of(c.header("X-Api-Key")))
                .post("/cobro", c -> Map.of("n", cobros.incrementAndGet(), "quien", String.valueOf(c.header("X-Api-Key"))))
                .post("/cobro/{id}", c -> Map.of("n", cobros.incrementAndGet(), "id", c.variable("id")))
                .post("/crudo", c -> new String(c.request().body().readAllBytes(), StandardCharsets.UTF_8))
                .post("/profundo", c -> {
                    cobros.incrementAndGet();
                    List<Object> raiz = new ArrayList<>();
                    List<Object> hoja = raiz;
                    for (int i = 0; i < 200_000; i++) {
                        List<Object> hija = new ArrayList<>();
                        hoja.add(hija);
                        hoja = hija;
                    }
                    return raiz;
                })
                .post("/directo", c -> {
                    cobros.incrementAndGet();
                    c.response().status(201).text("hecho");
                    return null;
                })
                .aviso("/aviso-raro", SECRETO, c -> {
                    avisos.incrementAndGet();
                    return switch (c.json() instanceof Map<?, ?> evento ? String.valueOf(evento.get("id")) : "") {
                        case "cabecera" -> Result.text("x").header("X-Mala", "a\r\nb");
                        case "estado" -> Result.text("x").status(999);
                        default -> {
                            var ciclo = new ArrayList<Object>();
                            ciclo.add(ciclo);
                            yield ciclo;
                        }
                    };
                })
                .aviso("/aviso", SECRETO, c -> {
                    avisos.incrementAndGet();
                    c.response().status(500).text("falló");
                    return null;
                })
                .start();
        puerto = servidor.port();
        try {
            int antes = CONTROLADOS.get();
            var primera = pedir(con("/ctl/cobrar", "r-1", "", ""));
            var segunda = pedir(con("/ctl/cobrar", "r-1", "", ""));
            Check.equal("PAG-024: un @OnError que da 402 gasta la clave",
                    primera.estado() + " " + segunda.estado() + " " + segunda.cabecera("Idempotent-Replayed") + " "
                            + (CONTROLADOS.get() - antes), "402 402 true 1");

            var alicia = pedir(con("/cobro", "r-2", "X-Api-Key: alicia\r\n", ""));
            var bruno = pedir(con("/cobro", "r-2", "X-Api-Key: bruno\r\n", ""));
            Check.that("PAG-023: el principal resuelto es parte de la identidad",
                    alicia.cuerpo().contains("alicia") && bruno.cuerpo().contains("bruno")
                            && bruno.cabecera("Idempotent-Replayed") == null);

            pedir(con("/cobro/a%3Fb", "r-3", "", ""));
            Check.equal("PAG-021: el camino y la consulta no se confunden",
                    pedir(con("/cobro/a?b", "r-3", "", "")).estado(), 422);

            antes = cobros.get();
            var honda = pedir(con("/profundo", "r-4", "", ""));
            var otraHonda = pedir(con("/profundo", "r-4", "", ""));
            Check.equal("PAG-031: una respuesta demasiado honda es 500 y se repite sin otra acción",
                    honda.estado() + " " + otraHonda.estado() + " " + (cobros.get() - antes), "500 500 1");

            antes = cobros.get();
            var directa = pedir(con("/directo", "r-5", "", ""));
            var otraDirecta = pedir(con("/directo", "r-5", "", ""));
            Check.equal("PAG-024: la acción que escribe su respuesta gasta la clave",
                    directa.estado() + " " + otraDirecta.estado() + " " + (cobros.get() - antes), "201 409 1");

            antes = CONTROLADOS.get();
            var sinPermiso = pedir(con("/ctl/privado", "r-6", "", ""));
            var conPermiso = pedir(con("/ctl/privado", "r-6", "", ""));
            Check.equal("PAG-024: el 401 de @RequireAuth no gasta la clave",
                    sinPermiso.estado() + " " + conPermiso.estado() + " " + conPermiso.cabecera("Idempotent-Replayed"),
                    "401 401 null");

            Check.equal("la acción lee el cuerpo crudo después de la huella",
                    pedir(con("/crudo", "r-7", "", "hola")).cuerpo(), "hola");

            long t = ahora();
            String evento = "{\"id\":\"evt_r\"}";
            String valor = "t=" + t + ",v1=" + firma(t, evento);
            avisar("/aviso", "Firma", valor, evento);
            avisar("/aviso", "Firma", valor, evento);
            Check.equal("PAG-009: un 500 escrito por la acción no cuenta como visto", avisos.get(), 2);
            for (String raro : List.of("cabecera", "estado", "ciclo")) {
                antes = avisos.get();
                String cuerpo = "{\"id\":\"" + raro + "\"}";
                String firmado = "t=" + t + ",v1=" + firma(t, cuerpo);
                int uno = avisar("/aviso-raro", "Firma", firmado, cuerpo).estado();
                int dos = avisar("/aviso-raro", "Firma", firmado, cuerpo).estado();
                Check.equal("PAG-013: un aviso cuya respuesta no se puede mandar no cuenta como visto: " + raro,
                        uno + " " + dos + " " + (avisos.get() - antes), "500 500 2");
            }
        } finally {
            servidor.stop();
        }
    }

    private static void reservasYRespuestas() throws Exception {
        Check.group("pagos · reservas y respuestas");
        var cobros = new AtomicInteger();
        var avisos = new AtomicInteger();
        var lento = new Aviso(Firma.de(SECRETO), c -> {
            Thread.sleep(600);
            avisos.incrementAndGet();
            return null;
        });
        byte[] compartido = new byte[4];
        var opciones = ServerOptions.defaults().toBuilder().host("127.0.0.1").port(0)
                .handlerTimeoutMillis(300).build();
        Server servidor = Cero.app().options(opciones).quiet().reporter(ErrorReporter.silent())
                .idempotente()
                .post("/lento", c -> {
                    Thread.sleep(1_500);
                    return Map.of("n", cobros.incrementAndGet());
                })
                .post("/quien", c -> Map.of("n", cobros.incrementAndGet()))
                .aviso("/aviso", SECRETO, c -> "aviso")
                .patch("/aviso", c -> Map.of("n", cobros.incrementAndGet(), "largo", c.bodyBytes().length))
                .post("/raro", c -> {
                    cobros.incrementAndGet();
                    return Result.text("raro").status(Integer.parseInt(c.header("X-Estado")));
                })
                .post("/rechazo", c -> {
                    cobros.incrementAndGet();
                    throw new HttpException(Integer.parseInt(c.header("X-Estado")), "raro");
                })
                .post("/fallida", c -> {
                    cobros.incrementAndGet();
                    return Result.status(503, "sin banco").header("X-Motivo", "banco");
                })
                .post("/adonde", c -> {
                    cobros.incrementAndGet();
                    c.response().header("X-Cobro", "7");
                    return Result.redirect("/recibo/7").status(303).header("Set-Cookie", "a=1");
                })
                .post("/afuera", c -> {
                    cobros.incrementAndGet();
                    return Result.redirect("https://otro.example/");
                })
                .post("/cabecera", c -> {
                    cobros.incrementAndGet();
                    return Result.text("x").header("X-Mala", "a\r\nb");
                })
                .post("/compartido", c -> {
                    cobros.incrementAndGet();
                    System.arraycopy(c.bodyBytes(), 0, compartido, 0, compartido.length);
                    return Result.bytes(compartido, "text/plain");
                })
                .post("/borde", c -> {
                    cobros.incrementAndGet();
                    return Result.bytes(new byte[Integer.parseInt(c.header("X-Largo"))], "a/b");
                })
                .post("/escrita", c -> {
                    cobros.incrementAndGet();
                    c.response().status(201).text("cobrado");
                    throw new IllegalStateException("falló al final");
                })
                .post("/escrita-500", c -> {
                    cobros.incrementAndGet();
                    c.response().status(500).text("falló");
                    return null;
                })
                .start();
        puerto = servidor.port();
        try {
            int antes = cobros.get();
            var primera = CompletableFuture.supplyAsync(() -> pedirSinFallo(con("/lento", "a-1", "", "")));
            Thread.sleep(700);
            var mientras = pedir(con("/lento", "a-1", "", ""));
            primera.get();
            Thread.sleep(1_200);
            var despues = pedir(con("/lento", "a-1", "", ""));
            Check.equal("PAG-026: la marca en curso no vence mientras la acción corre, aunque pase el plazo del manejador",
                    mientras.estado() + " " + despues.cabecera("Idempotent-Replayed") + " " + (cobros.get() - antes),
                    "409 true 1");

            var partida = pedir(con("/quien", "c-1", "Cookie: a=1\r\nCookie: CEROSESSION=s1\r\n", ""));
            var unida = pedir(con("/quien", "c-1", "Cookie: b=2; CEROSESSION=s1\r\n", ""));
            var otra = pedir(con("/quien", "c-1", "Cookie: CEROSESSION=s2; a=1\r\n", ""));
            Check.equal("PAG-023: solo el valor de la cookie de sesión, con los campos Cookie unidos",
                    unida.cuerpo().equals(partida.cuerpo()) + " " + unida.cabecera("Idempotent-Replayed") + " "
                            + otra.cabecera("Idempotent-Replayed"), "true true null");

            String grande = "x".repeat((1 << 20) + 10);
            var parche = pedir("PATCH /aviso HTTP/1.1\r\nHost: x\r\nIdempotency-Key: d-1\r\nContent-Length: "
                    + grande.length() + "\r\nConnection: close\r\n\r\n" + grande);
            var otroParche = pedir("PATCH /aviso HTTP/1.1\r\nHost: x\r\nIdempotency-Key: d-1\r\nContent-Length: "
                    + grande.length() + "\r\nConnection: close\r\n\r\n" + grande);
            Check.equal("PAG-032: PATCH en el camino de un aviso pasa por idempotente() y el tope normal",
                    parche.estado() + " " + otroParche.cabecera("Idempotent-Replayed"), "200 true");

            for (String camino : List.of("/raro", "/rechazo")) {
                for (String estado : List.of("999", "42")) {
                    antes = cobros.get();
                    var rara = pedir(con(camino, "f-" + estado + camino.substring(1), "X-Estado: " + estado + "\r\n", ""));
                    var otraRara = pedir(con(camino, "f-" + estado + camino.substring(1), "X-Estado: " + estado + "\r\n", ""));
                    Check.equal("PAG-031: " + camino + " con estado " + estado + " es fallo de forma: 500, y se repite",
                            rara.estado() + " " + otraRara.estado() + " " + (cobros.get() - antes), "500 500 1");
                }
            }

            antes = cobros.get();
            var escrita = pedir(con("/escrita", "w-1", "", ""));
            var otraEscrita = pedir(con("/escrita", "w-1", "", ""));
            Check.equal("PAG-024: la acción que escribió un 201 y después lanzó gasta la clave",
                    escrita.estado() + " " + otraEscrita.estado() + " " + (cobros.get() - antes), "201 409 1");
            antes = cobros.get();
            pedir(con("/escrita-500", "w-2", "", ""));
            Check.equal("PAG-024: un 500 escrito por la acción gasta la clave",
                    pedir(con("/escrita-500", "w-2", "", "")).estado() + " " + (cobros.get() - antes), "409 1");

            respuestas(cobros);

            pedir(con("/compartido", "m-1", "", "uno."));
            pedir(con("/compartido", "m-2", "", "dos."));
            Check.equal("PAG-020: si la acción reutiliza su arreglo, cada clave repite su propio cuerpo",
                    pedir(con("/compartido", "m-1", "", "uno.")).cuerpo(), "uno.");
        } finally {
            servidor.stop();
        }

        var falla = new AtomicReference<String>("");
        var memoria = Idempotencia.enMemoria();
        Idempotencia roto = new Idempotencia() {
            @Override
            public Guardada reservar(String clave, String huella, String ficha) {
                if (falla.get().equals("reservar")) {
                    throw new IllegalStateException("sin red");
                }
                return memoria.reservar(clave, huella, ficha);
            }

            @Override
            public void renovar(String clave, String ficha) {
            }

            @Override
            public void guardar(String clave, String ficha, Guardada respuesta) {
                if (falla.get().equals("guardar")) {
                    throw new IllegalStateException("sin red");
                }
                memoria.guardar(clave, ficha, respuesta);
            }
        };
        int antes = cobros.get();
        servidor = Cero.app().port(0).quiet().reporter(ErrorReporter.silent()).idempotente(roto)
                .post("/c", c -> Map.of("n", cobros.incrementAndGet()))
                .post("/aviso-lento", lento).start();
        puerto = servidor.port();
        try {
            long t = ahora();
            String evento = "{\"id\":\"evt_e\"}";
            String valor = "t=" + t + ",v1=" + firma(t, evento);
            var entregas = new ArrayList<CompletableFuture<Integer>>();
            for (int i = 0; i < 6; i++) {
                entregas.add(CompletableFuture.supplyAsync(() -> {
                    try {
                        return avisar("/aviso-lento", "Firma", valor, evento).estado();
                    } catch (Exception fallo) {
                        return 0;
                    }
                }));
            }
            Thread.sleep(200);
            int enCurso = lento.recordados(t + 100_000);
            var estados = new ArrayList<Integer>();
            for (var entrega : entregas) {
                estados.add(entrega.get());
            }
            estados.sort(null);
            Check.equal("PAG-009: duplicados a la vez, la acción corre una vez y la purga respeta la marca en curso",
                    avisos.get() + " " + enCurso + " " + estados, "1 1 [204, 409, 409, 409, 409, 409]");

            falla.set("reservar");
            var antesDe = cobrarEn("/c", "g-1");
            falla.set("guardar");
            var despuesDe = cobrarEn("/c", "g-2");
            Check.equal("almacén caído antes de la acción: 503 con Retry-After, sin ejecutarla",
                    antesDe.estado() + " " + (antesDe.cabecera("Retry-After") != null), "503 true");
            Check.equal("almacén caído después de la acción: la respuesta se entrega igual",
                    despuesDe.estado() + " " + despuesDe.cuerpo() + " " + (cobros.get() - antes), "200 {\"n\":" + cobros.get() + "} 1");
        } finally {
            servidor.stop();
        }

        compartido();

        var sinRuta = new AtomicInteger();
        Server suelto = Cero.app().port(0).quiet().idempotente()
                .fallback((peticion, respuesta) -> respuesta.text("cobro " + sinRuta.incrementAndGet())).start();
        puerto = suelto.port();
        try {
            String cobro = "POST /nada HTTP/1.1\r\nHost: x\r\nIdempotency-Key: k-24\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
            Check.equal("PAG-024: la acción sin ruta también gasta la clave",
                    pedir(cobro).estado() + " " + pedir(cobro).estado() + " " + sinRuta.get(), "200 409 1");
            Check.equal("PAG-024: sin clave corre como siempre",
                    pedir(cobro.replace("Idempotency-Key: k-24\r\n", "")).estado() + " " + sinRuta.get(), "200 2");
        } finally {
            suelto.stop();
        }

        var porOmision = Idempotencia.enMemoria(100_000, IdempotenciaEnMemoria.tope(4L << 30));
        for (int i = 0; i < 4_000; i++) {
            porOmision.reservar("k".repeat(64) + i, "h".repeat(200), "f");
        }
        Check.equal("PAG-027: por omisión caben 4000 claves en curso, cada una con sus 64 KiB",
                porOmision.reservar("k".repeat(64) + 3_999, "h", "f").estado(), Idempotencia.Guardada.EN_CURSO);
        Check.equal("PAG-027: con -Xmx64m el almacén se queda en la cuarta parte",
                IdempotenciaEnMemoria.tope(64L << 20), 16L << 20);
        Check.equal("PAG-027: los octetos cuentan el nombre y el valor de la cabecera",
                new Idempotencia.Guardada("h", 200, Map.of("Content-Type", "text/plain"), new byte[3]).octetos(),
                (long) ("Content-Type".length() + "text/plain".length() + 3));
    }

    private static void respuestas(AtomicInteger cobros) throws Exception {
        for (String camino : List.of("/fallida 503", "/adonde 303", "/afuera 500", "/cabecera 500")) {
            String[] partes = camino.split(" ");
            int antes = cobros.get();
            var primera = pedir(con(partes[0], "v-1" + partes[0].substring(1), "", ""));
            var segunda = pedir(con(partes[0], "v-1" + partes[0].substring(1), "", ""));
            Check.equal("PAG-024: " + partes[0] + " se repite con su estado, su cuerpo y sus cabeceras",
                    primera.estado() + " " + segunda.estado() + " " + segunda.cabecera("Idempotent-Replayed") + " "
                            + primera.cuerpo().equals(segunda.cuerpo()) + " " + (cobros.get() - antes),
                    partes[1] + " " + partes[1] + " true true 1");
            for (String nombre : List.of("Location", "Content-Type", "X-Motivo", "X-Cobro")) {
                Check.equal("PAG-024: " + partes[0] + " repite " + nombre,
                        segunda.cabecera(nombre), primera.cabecera(nombre));
            }
        }
        var adonde = pedir(con("/adonde", "v-2", "", ""));
        var otraVez = pedir(con("/adonde", "v-2", "", ""));
        Check.equal("PAG-033: la redirección se repite con Location y sin Set-Cookie",
                adonde.cabecera("Set-Cookie") + " " + otraVez.cabecera("Location") + " " + otraVez.cabecera("X-Cobro")
                        + " " + otraVez.cabecera("Set-Cookie"), "a=1 /recibo/7 7 null");

        int justo = (64 << 10) - "Content-Type".length() - "a/b".length();
        for (int largo : new int[]{justo, justo + 1}) {
            int antes = cobros.get();
            String extra = "X-Largo: " + largo + "\r\n";
            var primera = pedir(con("/borde", "b-" + largo, extra, ""));
            var segunda = pedir(con("/borde", "b-" + largo, extra, ""));
            Check.equal("PAG-030: el tope de 64 KiB cuenta las cabeceras, con un cuerpo de " + largo,
                    primera.estado() + " " + primera.cuerpo().length() + " " + segunda.estado() + " " + (cobros.get() - antes),
                    "200 " + largo + (largo == justo ? " 200 1" : " 409 1"));
        }
    }

    private static final class Compartido implements Idempotencia {

        private record Fila(String ficha, Guardada guardada, long vence) {
        }

        private final Map<String, Fila> filas = new HashMap<>();

        @Override
        public long concesionMillis() {
            return 400;
        }

        @Override
        public synchronized Guardada reservar(String clave, String huella, String ficha) {
            long ahora = System.currentTimeMillis();
            Fila previa = filas.get(clave);
            if (previa != null && previa.vence() > ahora) {
                return previa.guardada();
            }
            filas.put(clave, new Fila(ficha, new Guardada(huella, Guardada.EN_CURSO), ahora + 400));
            return null;
        }

        @Override
        public synchronized void renovar(String clave, String ficha) {
            poner(clave, ficha, null, 400);
        }

        @Override
        public synchronized void guardar(String clave, String ficha, Guardada respuesta) {
            poner(clave, ficha, respuesta, RETENCION_MILLIS);
        }

        private void poner(String clave, String ficha, Guardada respuesta, long dura) {
            filas.computeIfPresent(clave, (k, fila) -> fila.ficha().equals(ficha)
                    ? new Fila(ficha, respuesta == null ? fila.guardada() : respuesta, System.currentTimeMillis() + dura)
                    : fila);
        }
    }

    private static void compartido() throws Exception {
        var cobros = new AtomicInteger();
        Server servidor = Cero.app().port(0).quiet().reporter(ErrorReporter.silent()).idempotente(new Compartido())
                .post("/lento", c -> {
                    Thread.sleep(1_500);
                    return Map.of("n", cobros.incrementAndGet());
                }).start();
        puerto = servidor.port();
        try {
            var primera = CompletableFuture.supplyAsync(() -> pedirSinFallo(con("/lento", "s-1", "", "")));
            Thread.sleep(1_000);
            var mientras = pedir(con("/lento", "s-1", "", ""));
            primera.get();
            var despues = pedir(con("/lento", "s-1", "", ""));
            Check.equal("PAG-026: en un almacén compartido la concesión se renueva mientras la acción corre",
                    mientras.estado() + " " + despues.cabecera("Idempotent-Replayed") + " " + cobros.get(), "409 true 1");
        } finally {
            servidor.stop();
        }
    }

    private static Vuelta pedirSinFallo(String peticion) {
        try {
            return pedir(peticion);
        } catch (Exception fallo) {
            return new Vuelta(0, "", "");
        }
    }

    private static String con(String camino, String clave, String extra, String cuerpo) {
        return "POST " + camino + " HTTP/1.1\r\nHost: x\r\nIdempotency-Key: " + clave + "\r\n" + extra
                + "Content-Length: " + cuerpo.length() + "\r\nConnection: close\r\n\r\n" + cuerpo;
    }

    private static void avisos(AtomicInteger avisos, List<String> lineas, Aviso corto) throws Exception {
        Check.group("pagos · avisos");
        long t = ahora();
        String cuerpo = "{ \"tipo\" : \"pago\",\t\"id\":\"evt_1\", \"nota\":\"caf\\u00e9\" }";
        var bueno = avisar("/aviso", "Firma", "t=" + t + ",v1=" + firma(t, cuerpo), cuerpo);
        Check.equal("PAG-001: un aviso firmado ejecuta la acción", bueno.estado(), 200);
        Check.equal("PAG-002: sobre el cuerpo crudo, sin reescribir el JSON", bueno.cuerpo(), "{\"id\":\"evt_1\"}");
        Check.equal("PAG-009: repetido, 2xx sin volver a ejecutar",
                avisar("/aviso", "Firma", "t=" + t + ",v1=" + firma(t, cuerpo), cuerpo).estado() / 100 * 100
                        + avisos.get(), 201);

        String trozos = "{\"tipo\":\"pago\",\"id\":\"evt_8\"}";
        var enTrozos = pedir("POST /aviso HTTP/1.1\r\nHost: x\r\nFirma: t=" + t + ",v1=" + firma(t, trozos)
                + "\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n"
                + "a\r\n" + trozos.substring(0, 10) + "\r\n" + Integer.toHexString(trozos.length() - 10) + "\r\n"
                + trozos.substring(10) + "\r\n0\r\n\r\n");
        Check.equal("PAG-003: en trozos verifica igual", enTrozos.estado(), 200);

        String otro = "{\"tipo\":\"pago\",\"id\":\"evt_2\"}";
        Check.equal("PAG-004: sin cabecera de firma, 400", avisar("/aviso", "X", "y", otro).estado(), 400);
        Check.equal("PAG-004: sin v1, 400", avisar("/aviso", "Firma", "t=" + t, otro).estado(), 400);
        Check.equal("PAG-004: t con signo, 400",
                avisar("/aviso", "Firma", "t=+" + t + ",v1=" + firma(t, otro), otro).estado(), 400);
        var malo = avisar("/aviso", "Firma", "t=" + t + ",v1=" + "0".repeat(64), otro);
        Check.equal("PAG-005: firma que no coincide, 401", malo.estado(), 401);
        Check.equal("PAG-005: con WWW-Authenticate: Firma", malo.cabecera("WWW-Authenticate"), "Firma");
        Check.equal("PAG-005: un octeto cambiado, 401",
                avisar("/aviso", "Firma", "t=" + t + ",v1=" + firma(t, otro), otro.replace('2', '3')).estado(), 401);
        Check.equal("PAG-006: basta un v1; v0 no cuenta", avisar("/aviso", "Firma",
                "t=" + t + ",v0=" + firma(t, otro) + ",v1=" + "0".repeat(64) + ",v1=" + firma(t, otro), otro).estado(), 200);
        String mayusculas = "{\"tipo\":\"pago\",\"id\":\"evt_3\"}";
        Check.equal("PAG-007: se comparan los octetos decodificados, no el texto", avisar("/aviso", "Firma",
                "t=" + t + ",v1=" + firma(t, mayusculas).toUpperCase(), mayusculas).estado(), 200);
        long vieja = t - 600;
        var tarde = avisar("/aviso", "Firma", "t=" + vieja + ",v1=" + firma(vieja, otro), otro);
        Check.equal("PAG-008: fuera de la tolerancia, 401", tarde.estado(), 401);
        long futura = t + 240;
        String cerca = "{\"tipo\":\"pago\",\"id\":\"evt_4\"}";
        Check.equal("PAG-008: dentro de la tolerancia pasa",
                avisar("/aviso", "Firma", "t=" + futura + ",v1=" + firma(futura, cerca), cerca).estado(), 200);
        long medio = t - 60;
        Check.equal("PAG-008: la tolerancia se configura",
                avisar("/stripe", "Stripe-Signature", "t=" + medio + ",v1=" + firma(medio, otro), otro).estado(), 401);
        Check.equal("la cabecera de firma se nombra por proveedor",
                avisar("/stripe", "Stripe-Signature", "t=" + t + ",v1=" + firma(t, otro), otro).estado(), 200);

        avisar("/corto", "Firma", "t=" + t + ",v1=" + firma(t, otro), otro);
        Check.equal("PAG-010: el aviso vigente se recuerda", corto.recordados(t), 1);
        Check.equal("PAG-010: pasada la tolerancia se olvida", corto.recordados(t + 5), 0);

        var grande = pedir("POST /aviso HTTP/1.1\r\nHost: x\r\nFirma: t=" + t + ",v1=" + "0".repeat(64)
                + "\r\nContent-Length: " + ((1 << 20) + 1) + "\r\n\r\n");
        Check.equal("PAG-011: Content-Length de más de 1 MiB, 413 sin esperar el cuerpo", grande.estado(), 413);
        String lento = "{\"tipo\":\"pago\",\"id\":\"evt_7\",\"espera\":600}";
        String firmaLenta = firma(t, lento);
        var primero = CompletableFuture.supplyAsync(() -> pedirAviso(t, firmaLenta, lento));
        Thread.sleep(200);
        Check.equal("PAG-009: el mismo aviso en curso, 409", pedirAviso(t, firmaLenta, lento), 409);
        Check.equal("PAG-009: terminado, cuenta como visto", primero.get() + " " + pedirAviso(t, firmaLenta, lento), "200 204");
        String texto = "tipo=pago";
        Check.equal("PAG-012: firmado pero no JSON, 400",
                avisar("/aviso", "Firma", "t=" + t + ",v1=" + firma(t, texto), texto).estado(), 400);
        String falla = "{\"tipo\":\"falla\",\"id\":\"evt_5\"}";
        String valor = "t=" + t + ",v1=" + firma(t, falla);
        Check.equal("PAG-013: la acción falla, 500", avisar("/aviso", "Firma", valor, falla).estado(), 500);
        Check.equal("PAG-013: y el reintento la vuelve a ejecutar, 500",
                avisar("/aviso", "Firma", valor, falla).estado(), 500);
        String libre = "{\"tipo\":\"pago\",\"id\":\"evt_6\"}";
        var sinCsrf = avisar("/aviso", "Firma", "t=" + t + ",v1=" + firma(t, libre), libre);
        Check.equal("PAG-014: con CSRF activo, el aviso pasa", sinCsrf.estado(), 200);
        Check.equal("PAG-014: y no emite Set-Cookie", sinCsrf.cabecera("Set-Cookie"), null);
        Check.raises("PAG-015: un secreto corto falla al registrar", IllegalArgumentException.class,
                () -> Cero.app().aviso("/x", "corto", c -> null));
        Check.raises("PAG-015: un secreto vacío también", IllegalArgumentException.class,
                () -> Cero.app().aviso("/x", "", c -> null));
        Check.equal("PAG-016: los 401 dicen lo mismo", malo.cuerpo(), tarde.cuerpo());
        Check.that("PAG-016: sin la firma esperada ni el secreto", !malo.cuerpo().contains(firma(t, otro))
                && !malo.cuerpo().contains(SECRETO) && !malo.cabeza().contains(SECRETO));
        Check.that("PAG-029: el secreto no está en el log", lineas.stream().noneMatch(l -> l.contains(SECRETO)));
    }

    private static void idempotencia(AtomicInteger cobros, List<String> lineas) throws Exception {
        Check.group("pagos · idempotencia");
        Check.equal("PAG-017: en GET la clave se ignora",
                pedir("GET /nada HTTP/1.1\r\nHost: x\r\nIdempotency-Key: no vale\r\nConnection: close\r\n\r\n").estado(), 404);
        int antes = cobros.get();
        cobrar(null, "{\"monto\":1}", "a");
        cobrar(null, "{\"monto\":1}", "a");
        Check.equal("PAG-018: sin clave, la acción corre cada vez", cobros.get(), antes + 2);
        for (String mala : List.of("", "a".repeat(256), "a b", "a/b")) {
            Check.equal("PAG-019: clave «" + (mala.length() > 9 ? "256 caracteres" : mala) + "», 400",
                    cobrar(mala, "{\"monto\":1}", "a").estado(), 400);
        }
        Check.equal("PAG-019: 255 caracteres valen", cobrar("b".repeat(255), "{\"monto\":1}", "a").estado(), 200);
        var comillas = cobrar("\"k-comillas\"", "{\"monto\":1}", "a");
        Check.equal("PAG-019: entre comillas es la misma clave",
                cobrar("k-comillas", "{\"monto\":1}", "a").cuerpo(), comillas.cuerpo());

        antes = cobros.get();
        var primera = cobrar("k-1", "{\"monto\":2}", "a");
        var segunda = cobrar("k-1", "{\"monto\":2}", "a");
        Check.equal("PAG-020: la misma respuesta", segunda.cuerpo(), primera.cuerpo());
        Check.equal("PAG-020: el mismo Content-Type", segunda.cabecera("Content-Type"), primera.cabecera("Content-Type"));
        Check.equal("PAG-020: Idempotent-Replayed solo en la repetición",
                primera.cabecera("Idempotent-Replayed") + " " + segunda.cabecera("Idempotent-Replayed"), "null true");
        Check.equal("PAG-020: la acción corre una vez", cobros.get(), antes + 1);
        Check.equal("PAG-021: otra huella, 422", cobrar("k-1", "{\"monto\":3}", "a").estado(), 422);
        Check.equal("PAG-021: sin tocar lo guardado", cobrar("k-1", "{\"monto\":2}", "a").cuerpo(), primera.cuerpo());

        var lenta = CompletableFuture.supplyAsync(() -> cobrarSinFallo("k-2", "{\"espera\":600}"));
        Thread.sleep(200);
        Check.equal("PAG-022: en curso, 409", cobrar("k-2", "{\"espera\":600}", "a").estado(), 409);
        var terminada = lenta.get();
        Check.equal("PAG-022: al terminar, la repetición",
                cobrar("k-2", "{\"espera\":600}", "a").cuerpo(), terminada.cuerpo());

        antes = cobros.get();
        cobrar("k-3", "{\"monto\":4}", "a");
        var ajena = cobrar("k-3", "{\"monto\":4}", "b");
        Check.equal("PAG-023: otra identidad es otra operación",
                cobros.get() + " " + ajena.cabecera("Idempotent-Replayed"), (antes + 2) + " null");

        antes = cobros.get();
        cobrar("k-4", "{\"falla\":true}", "a");
        Check.equal("PAG-024: un 500 lanzado por la acción se repite sin otra acción",
                cobrar("k-4", "{\"falla\":true}", "a").estado() + " " + cobros.get(), "500 " + (antes + 1));
        cobrar("k-5", "{roto", "a");
        var rota = cobrar("k-5", "{roto", "a");
        Check.equal("PAG-024: el 400 de la acción gasta la clave",
                rota.estado() + " " + rota.cabecera("Idempotent-Replayed"), "400 true");
        Check.equal("PAG-024: un 403 de CSRF no la gasta",
                pedir("POST /protegido HTTP/1.1\r\nHost: x\r\nIdempotency-Key: k-7\r\nContent-Length: 0\r\nConnection: close\r\n\r\n").estado()
                        + " " + cobrar("k-7", "{\"monto\":5}", "a").cabecera("Idempotent-Replayed"), "403 null");

        antes = cobros.get();
        Check.equal("PAG-031: Cero no puede formar la respuesta, 500",
                cobrar("k-8", "{\"irrepresentable\":true}", "a").estado(), 500);
        Check.equal("PAG-031: y se repite el mismo 500 sin otra acción",
                cobrar("k-8", "{\"irrepresentable\":true}", "a").estado() + " " + cobros.get(), "500 " + (antes + 1));

        long t = ahora();
        String evento = "{\"tipo\":\"pago\",\"id\":\"evt_9\"}";
        Check.equal("PAG-032: un aviso no pasa por idempotente()",
                pedirAviso(t, "0".repeat(64), evento) + " " + pedirAviso(t, firma(t, evento), evento), "401 200");

        var galleta = pedir("POST /galleta HTTP/1.1\r\nHost: x\r\nIdempotency-Key: k-9\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        var sinGalleta = pedir("POST /galleta HTTP/1.1\r\nHost: x\r\nIdempotency-Key: k-9\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        Check.equal("PAG-033: la repetición sale sin Set-Cookie",
                (galleta.cabecera("Set-Cookie") != null) + " " + sinGalleta.cabecera("Set-Cookie")
                        + " " + sinGalleta.cabecera("Idempotent-Replayed"), "true null true");

        antes = cobros.get();
        var enorme = pedir("POST /enorme HTTP/1.1\r\nHost: x\r\nIdempotency-Key: k-6\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        var otraVez = pedir("POST /enorme HTTP/1.1\r\nHost: x\r\nIdempotency-Key: k-6\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        Check.equal("PAG-030: más de 64 KiB se entrega", enorme.estado(), 200);
        Check.equal("PAG-030: y repetirla da 409 sin ejecutar la acción",
                otraVez.estado() + " " + cobros.get(), "409 " + (antes + 1));
        Check.that("PAG-030: el log lo anota sin la clave",
                lineas.stream().anyMatch(l -> l.contains("64 KiB")) && lineas.stream().noneMatch(l -> l.contains("k-6")));
        Check.that("PAG-028: ni Authorization ni la firma en el log",
                lineas.stream().noneMatch(l -> l.contains("Bearer") || l.contains("v1=")));
    }

    private static void almacen() throws Exception {
        Check.group("pagos · almacén");
        var corto = new IdempotenciaEnMemoria(10, 4 << 20, 50);
        corto.reservar("k", "h", "f");
        corto.guardar("k", "f", new Idempotencia.Guardada("h", 200, Map.of("Content-Type", "text/plain"), new byte[1]));
        Check.that("PAG-025: lo guardado se repite mientras vale", corto.reservar("k", "h", "f") != null);
        Thread.sleep(80);
        Check.equal("PAG-025: pasada la retención, la clave es nueva", corto.reservar("k", "h", "f"), null);

        var holgado = new IdempotenciaEnMemoria(10, 4 << 20, 50);
        holgado.reservar("vieja", "h", "f");
        holgado.guardar("vieja", "f", new Idempotencia.Guardada("h", 200));
        Thread.sleep(80);
        holgado.reservar("otra", "h", "f");
        Check.equal("PAG-025: lo vencido se suelta sin esperar a que el almacén se llene", holgado.claves(), 1);

        var lleno = new IdempotenciaEnMemoria(1, 4 << 20, 60_000);
        lleno.reservar("viva", "h", "f");
        Check.raises("PAG-027: lleno, una clave nueva es 503", HttpException.class,
                () -> lleno.reservar("nueva", "h", "f"));
        Check.that("PAG-027: y la clave viva sigue", lleno.reservar("viva", "h", "f") != null);

        var chico = new IdempotenciaEnMemoria(10, 2_000, 60_000);
        Check.raises("PAG-027: cada clave en curso aparta 64 KiB, y sin sitio es 503 antes de la acción",
                HttpException.class, () -> chico.reservar("k", "h", "f"));
        var justo = new IdempotenciaEnMemoria(10, (64 << 10) + 2_000, 60_000);
        justo.reservar("k1", "h", "f");
        justo.guardar("k1", "f", new Idempotencia.Guardada("h", 200, Map.of("Content-Type", "text/plain"), new byte[10]));
        Check.equal("PAG-027: guardar devuelve lo apartado que no se usó", justo.reservar("k2", "h", "f"), null);

        var ajena = new IdempotenciaEnMemoria(10, 4 << 20, 60_000);
        ajena.reservar("k", "nueva", "f2");
        ajena.guardar("k", "f1", new Idempotencia.Guardada("vieja", 200, Map.of("Content-Type", "text/plain"), new byte[1]));
        var vigente = ajena.reservar("k", "nueva", "f3");
        Check.equal("PAG-026: quien termina tarde no pisa la reserva de otro",
                vigente.huella() + " " + vigente.estado(), "nueva " + Idempotencia.Guardada.EN_CURSO);
        ajena.guardar("k", "f2", new Idempotencia.Guardada("nueva", 201));
        Check.equal("PAG-026: el dueño sí la cierra", ajena.reservar("k", "nueva", "f3").estado(), 201);

        var reservas = new AtomicInteger();
        var memoria = Idempotencia.enMemoria();
        Idempotencia propio = new Idempotencia() {
            @Override
            public Guardada reservar(String clave, String huella, String ficha) {
                reservas.incrementAndGet();
                return memoria.reservar(clave, huella, ficha);
            }

            @Override
            public void renovar(String clave, String ficha) {
            }

            @Override
            public void guardar(String clave, String ficha, Guardada respuesta) {
                memoria.guardar(clave, ficha, respuesta);
            }
        };
        Server servidor = Cero.app().port(0).quiet().reporter(ErrorReporter.silent()).idempotente(propio)
                .post("/c", c -> "hecho").start();
        puerto = servidor.port();
        try {
            cobrarEn("/c", "k");
            var repetida = cobrarEn("/c", "k");
            Check.equal("PAG-026: el almacén se cambia y se usa",
                    reservas.get() + " " + repetida.cabecera("Idempotent-Replayed"), "2 true");
        } finally {
            servidor.stop();
        }
    }

    private static Vuelta cobrarEn(String camino, String clave) throws Exception {
        return pedir("POST " + camino + " HTTP/1.1\r\nHost: x\r\nIdempotency-Key: " + clave
                + "\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
    }

    private static int pedirAviso(long t, String v1, String cuerpo) {
        try {
            return avisar("/aviso", "Firma", "t=" + t + ",v1=" + v1, cuerpo).estado();
        } catch (Exception fallo) {
            return 0;
        }
    }

    private static Vuelta cobrarSinFallo(String clave, String cuerpo) {
        try {
            return cobrar(clave, cuerpo, "a");
        } catch (Exception fallo) {
            return new Vuelta(0, "", "");
        }
    }

    private static Vuelta cobrar(String clave, String cuerpo, String quien) throws Exception {
        byte[] octetos = cuerpo.getBytes(StandardCharsets.UTF_8);
        return pedir("POST /cobro HTTP/1.1\r\nHost: x\r\nContent-Type: application/json\r\nAuthorization: Bearer "
                + quien + "\r\n" + (clave == null ? "" : "Idempotency-Key: " + clave + "\r\n")
                + "Content-Length: " + octetos.length + "\r\nConnection: close\r\n\r\n" + cuerpo);
    }

    private static Vuelta avisar(String camino, String cabecera, String valor, String cuerpo) throws Exception {
        byte[] octetos = cuerpo.getBytes(StandardCharsets.UTF_8);
        return pedir("POST " + camino + " HTTP/1.1\r\nHost: x\r\nContent-Type: application/json\r\n" + cabecera
                + ": " + valor + "\r\nContent-Length: " + octetos.length + "\r\nConnection: close\r\n\r\n" + cuerpo);
    }

    private static Vuelta pedir(String peticion) throws Exception {
        try (var socket = new Socket("127.0.0.1", puerto)) {
            socket.setSoTimeout(5_000);
            socket.getOutputStream().write(peticion.getBytes(StandardCharsets.UTF_8));
            var leido = new ByteArrayOutputStream();
            socket.getInputStream().transferTo(leido);
            String todo = leido.toString(StandardCharsets.UTF_8);
            int fin = todo.indexOf("\r\n\r\n");
            String cabeza = fin < 0 ? todo : todo.substring(0, fin);
            String[] linea = cabeza.split(" ", 3);
            return new Vuelta(linea.length > 1 ? Integer.parseInt(linea[1]) : 0, cabeza,
                    fin < 0 ? "" : todo.substring(fin + 4));
        }
    }

    private static long ahora() {
        return System.currentTimeMillis() / 1000;
    }

    private static String firma(long t, String cuerpo) throws Exception {
        Mac mac = Mac.getInstance("HmacSHA256");
        mac.init(new SecretKeySpec(SECRETO.getBytes(StandardCharsets.UTF_8), "HmacSHA256"));
        return HexFormat.of().formatHex(mac.doFinal((t + "." + cuerpo).getBytes(StandardCharsets.UTF_8)));
    }
}
