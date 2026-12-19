package cero.core;

import cero.http.ErrorReporter;
import cero.http.Server;

import javax.crypto.Mac;
import javax.crypto.spec.SecretKeySpec;
import java.io.ByteArrayOutputStream;
import java.net.Socket;
import java.nio.charset.StandardCharsets;
import java.time.Duration;
import java.util.ArrayList;
import java.util.HexFormat;
import java.util.List;
import java.util.Map;
import java.util.concurrent.CompletableFuture;
import java.util.concurrent.atomic.AtomicInteger;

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
                    return "x".repeat((1 << 20) + 1);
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
            Check.equal("PAG-031: una respuesta demasiado honda es 500 y la clave queda usada",
                    honda.estado() + " " + otraHonda.estado() + " " + (cobros.get() - antes), "500 409 1");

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
        } finally {
            servidor.stop();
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
        Check.equal("PAG-024: un 500 libera la clave",
                cobrar("k-4", "{\"falla\":true}", "a").estado() + " " + cobros.get(), "500 " + (antes + 2));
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
        Check.equal("PAG-031: y la clave queda usada, 409 sin repetir la acción",
                cobrar("k-8", "{\"irrepresentable\":true}", "a").estado() + " " + cobros.get(), "409 " + (antes + 1));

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
        Check.equal("PAG-030: más de 1 MiB se entrega", enorme.estado(), 200);
        Check.equal("PAG-030: y repetirla da 409 sin ejecutar la acción",
                otraVez.estado() + " " + cobros.get(), "409 " + (antes + 1));
        Check.that("PAG-030: el log lo anota sin la clave",
                lineas.stream().anyMatch(l -> l.contains("1 MiB")) && lineas.stream().noneMatch(l -> l.contains("k-6")));
        Check.that("PAG-028: ni Authorization ni la firma en el log",
                lineas.stream().noneMatch(l -> l.contains("Bearer") || l.contains("v1=")));
    }

    private static void almacen() throws Exception {
        Check.group("pagos · almacén");
        var corto = new IdempotenciaEnMemoria(10, 4 << 20, 50);
        corto.reservar("k", "h", 1_000);
        corto.guardar("k", new Idempotencia.Guardada("h", 200, "text/plain", new byte[1]));
        Check.that("PAG-025: lo guardado se repite mientras vale", corto.reservar("k", "h", 1_000) != null);
        Thread.sleep(80);
        Check.equal("PAG-025: pasada la retención, la clave es nueva", corto.reservar("k", "h", 1_000), null);

        var lleno = new IdempotenciaEnMemoria(1, 4 << 20, 60_000);
        lleno.reservar("viva", "h", 60_000);
        Check.raises("PAG-027: lleno, una clave nueva es 503", cero.http.HttpException.class,
                () -> lleno.reservar("nueva", "h", 60_000));
        Check.that("PAG-027: y la clave viva sigue", lleno.reservar("viva", "h", 60_000) != null);

        var chico = new IdempotenciaEnMemoria(10, 2_000, 60_000);
        Check.raises("PAG-027: cada clave en curso aparta 1 MiB, y sin sitio es 503 antes de la acción",
                cero.http.HttpException.class, () -> chico.reservar("k", "h", 60_000));
        var justo = new IdempotenciaEnMemoria(10, (1 << 20) + 1_000, 60_000);
        justo.reservar("k1", "h", 60_000);
        justo.guardar("k1", new Idempotencia.Guardada("h", 200, "text/plain", new byte[10]));
        Check.equal("PAG-027: guardar devuelve lo apartado que no se usó", justo.reservar("k2", "h", 60_000), null);

        var colgada = new IdempotenciaEnMemoria(10, 4 << 20, 60_000);
        colgada.reservar("k", "h", 30);
        Thread.sleep(60);
        Check.equal("PAG-022: una clave en curso vence con su plazo y no queda atascada",
                colgada.reservar("k", "h", 30), null);

        var reservas = new AtomicInteger();
        var memoria = Idempotencia.enMemoria();
        Idempotencia propio = new Idempotencia() {
            @Override
            public Guardada reservar(String clave, String huella, long plazoMillis) {
                reservas.incrementAndGet();
                return memoria.reservar(clave, huella, plazoMillis);
            }

            @Override
            public void guardar(String clave, Guardada respuesta) {
                memoria.guardar(clave, respuesta);
            }

            @Override
            public void liberar(String clave) {
                memoria.liberar(clave);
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
