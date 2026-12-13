package cero.core;

import cero.http.ErrorReporter;
import cero.http.Server;
import cero.http.ServerOptions;

import java.net.URI;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;
import java.time.Duration;

final class GuardTests {

    private GuardTests() {
    }

    @Route("/api")
    static final class ApiController {

        @Get
        public Object index() {
            return "ok";
        }

        @Post("/guardar")
        public Object guardar() {
            return "guardado";
        }

        @Post("/webhook")
        @CsrfExempt
        public Object webhook() {
            return "recibido";
        }

        @Get("/token")
        public Object token(Context context) {
            return Csrf.token(context);
        }

        @Post("/pedido")
        public Object pedido(@Body Pedido datos) {
            return String.valueOf(datos.cantidad());
        }

        @Post("/registro")
        public Object registro(@Body @Valid ValidationTests.Minimo datos) {
            return datos.nombre();
        }
    }

    record Pedido(int cantidad) {
    }

    static void run() throws Exception {
        Check.group("CORS");
        cors();

        Check.group("CSRF");
        csrf();

        Check.group("rate limit");
        rateLimit();
        rateLimitConLaTablaLlena();
        rateLimitTrasProxy();
        rateLimitPorRed();

        Check.group("sanitizado");
        sanitizado();

        Check.group("@Valid sobre el cuerpo");
        validacionEnRuta();

        Check.group("cabeceras de seguridad");
        cabecerasDeSeguridad();
    }

    private static void cabecerasDeSeguridad() throws Exception {
        Server servidor = Cero.app().host("127.0.0.1").port(0).quiet().reporter(ErrorReporter.silent())
                .use(SecurityHeaders.standard())
                .controllers(ApiController.class)
                .start();
        try {
            HttpResponse<String> r = send("http://127.0.0.1:" + servidor.port() + "/api", "GET");

            Check.equal("nosniff siempre",
                    r.headers().firstValue("x-content-type-options").orElse(null), "nosniff");
            Check.equal("no permite enmarcado",
                    r.headers().firstValue("x-frame-options").orElse(null), "DENY");
            Check.equal("política de referente",
                    r.headers().firstValue("referrer-policy").orElse(null),
                    "strict-origin-when-cross-origin");
            Check.that("cierra cámara, micrófono y ubicación",
                    r.headers().firstValue("permissions-policy").orElse("").contains("camera=()"));
            Check.that("sin TLS no manda HSTS",
                    r.headers().firstValue("strict-transport-security").isEmpty());
            Check.that("sin CSP declarada no la inventa",
                    r.headers().firstValue("content-security-policy").isEmpty());
            Check.equal("y la petición sigue su curso", r.body(), "ok");
        } finally {
            servidor.stop();
        }

        Server aMedida = Cero.app().host("127.0.0.1").port(0).quiet().reporter(ErrorReporter.silent())
                .use(SecurityHeaders.standard()
                        .frameOptions("SAMEORIGIN")
                        .csp("default-src 'self'")
                        .hsts(false))
                .controllers(ApiController.class)
                .start();
        try {
            HttpResponse<String> r = send("http://127.0.0.1:" + aMedida.port() + "/api", "GET");
            Check.equal("frameOptions se puede aflojar",
                    r.headers().firstValue("x-frame-options").orElse(null), "SAMEORIGIN");
            Check.equal("y la CSP se declara",
                    r.headers().firstValue("content-security-policy").orElse(null),
                    "default-src 'self'");
        } finally {
            aMedida.stop();
        }
    }

    private static void cors() throws Exception {
        Server server = Cero.app().host("127.0.0.1").port(0).quiet().reporter(ErrorReporter.silent())
                .use(Cors.allowing("https://app.pe").credentials(true))
                .controllers(ApiController.class)
                .start();
        try {
            String base = "http://127.0.0.1:" + server.port();

            HttpResponse<String> permitido = send(base + "/api", "GET",
                    "Origin", "https://app.pe");
            Check.equal("origen permitido recibe la cabecera",
                    permitido.headers().firstValue("access-control-allow-origin").orElse(null),
                    "https://app.pe");
            Check.equal("con credenciales",
                    permitido.headers().firstValue("access-control-allow-credentials").orElse(null),
                    "true");
            Check.equal("y Vary: Origin",
                    permitido.headers().firstValue("vary").orElse(null), "Origin");
            Check.equal("la petición sigue su curso", permitido.body(), "ok");

            HttpResponse<String> ajeno = send(base + "/api", "GET", "Origin", "https://malo.pe");
            Check.that("un origen no permitido no recibe cabecera CORS",
                    ajeno.headers().firstValue("access-control-allow-origin").isEmpty());
            Check.equal("pero la petición simple no se bloquea", ajeno.statusCode(), 200);

            HttpResponse<String> sinOrigen = send(base + "/api", "GET");
            Check.that("sin Origin no se añade nada",
                    sinOrigen.headers().firstValue("access-control-allow-origin").isEmpty());

            HttpResponse<String> preflight = HttpClient.newHttpClient().send(
                    HttpRequest.newBuilder(URI.create(base + "/api"))
                            .version(HttpClient.Version.HTTP_1_1)
                            .header("Origin", "https://app.pe")
                            .header("Access-Control-Request-Method", "POST")
                            .method("OPTIONS", HttpRequest.BodyPublishers.noBody()).build(),
                    HttpResponse.BodyHandlers.ofString());
            Check.equal("el preflight responde 204", preflight.statusCode(), 204);
            Check.that("anuncia los métodos",
                    preflight.headers().firstValue("access-control-allow-methods").orElse("")
                            .contains("POST"));
            Check.that("anuncia las cabeceras",
                    preflight.headers().firstValue("access-control-allow-headers").orElse("")
                            .contains("Content-Type"));
            Check.that("y el tiempo de caché",
                    preflight.headers().firstValue("access-control-max-age").isPresent());

            HttpResponse<String> preflightAjeno = HttpClient.newHttpClient().send(
                    HttpRequest.newBuilder(URI.create(base + "/api"))
                            .version(HttpClient.Version.HTTP_1_1)
                            .header("Origin", "https://malo.pe")
                            .header("Access-Control-Request-Method", "POST")
                            .method("OPTIONS", HttpRequest.BodyPublishers.noBody()).build(),
                    HttpResponse.BodyHandlers.ofString());
            Check.equal("un preflight de origen ajeno da 403", preflightAjeno.statusCode(), 403);
        } finally {
            server.stop();
        }

        Server abierto = Cero.app().host("127.0.0.1").port(0).quiet().reporter(ErrorReporter.silent())
                .use(Cors.anyOrigin())
                .controllers(ApiController.class)
                .start();
        try {
            Check.equal("anyOrigin responde con comodín",
                    send("http://127.0.0.1:" + abierto.port() + "/api", "GET",
                            "Origin", "https://cualquiera.pe")
                            .headers().firstValue("access-control-allow-origin").orElse(null), "*");
        } finally {
            abierto.stop();
        }

        corsConCredenciales();
    }

    private static void corsConCredenciales() throws Exception {
        Check.raises("anyOrigin con credenciales no se deja construir",
                IllegalStateException.class, () -> Cors.anyOrigin().credentials(true));
        Check.raises("allowing(\"*\") con credenciales tampoco",
                IllegalStateException.class, () -> Cors.allowing("*").credentials(true));

        Check.that("anyOrigin sin credenciales sigue valiendo",
                Cors.anyOrigin().credentials(false) != null);
        Check.that("y una lista concreta con credenciales también",
                Cors.allowing("https://app.pe").credentials(true) != null);

        Server credenciales = Cero.app().host("127.0.0.1").port(0).quiet().reporter(ErrorReporter.silent())
                .use(Cors.allowing("https://app.pe").credentials(true))
                .controllers(ApiController.class)
                .start();
        try {
            String base = "http://127.0.0.1:" + credenciales.port();
            HttpResponse<String> propio = send(base + "/api", "GET", "Origin", "https://app.pe");
            Check.equal("el origen listado se devuelve tal cual",
                    propio.headers().firstValue("access-control-allow-origin").orElse(null),
                    "https://app.pe");
            Check.equal("con credenciales",
                    propio.headers().firstValue("access-control-allow-credentials").orElse(null), "true");
            Check.that("y con Vary, porque la respuesta depende del origen",
                    propio.headers().firstValue("vary").orElse("").contains("Origin"));

            HttpResponse<String> ajeno = send(base + "/api", "GET", "Origin", "https://mala.pe");
            Check.equal("un origen no listado no recibe cabecera de permiso",
                    ajeno.headers().firstValue("access-control-allow-origin").orElse(null), null);
            Check.equal("ni de credenciales",
                    ajeno.headers().firstValue("access-control-allow-credentials").orElse(null), null);
        } finally {
            credenciales.stop();
        }
    }

    private static void csrf() throws Exception {
        Server server = Cero.app().host("127.0.0.1").port(0).quiet().reporter(ErrorReporter.silent())
                .use(Csrf.enabled().exempt("/api/publico"))
                .controllers(ApiController.class)
                .start();
        try {
            String base = "http://127.0.0.1:" + server.port();

            Check.equal("GET pasa sin token", send(base + "/api", "GET").statusCode(), 200);

            HttpResponse<String> sinToken = send(base + "/api/guardar", "POST");
            Check.equal("POST sin token da 403", sinToken.statusCode(), 403);

            HttpResponse<String> emision = send(base + "/api/token", "GET");
            String cookie = emision.headers().firstValue("set-cookie").orElse("");
            String token = emision.body();
            Check.that("se emite un token", token.length() >= 40);
            Check.that("y una sesión", cookie.contains("CEROSESSION"));

            String sesion = cookie.substring(0, cookie.indexOf(';'));

            HttpResponse<String> conToken = HttpClient.newHttpClient().send(
                    HttpRequest.newBuilder(URI.create(base + "/api/guardar"))
                            .version(HttpClient.Version.HTTP_1_1)
                            .header("Cookie", sesion)
                            .header(Csrf.HEADER, token)
                            .POST(HttpRequest.BodyPublishers.noBody()).build(),
                    HttpResponse.BodyHandlers.ofString());
            Check.equal("POST con token válido pasa", conToken.statusCode(), 200);

            HttpResponse<String> tokenMalo = HttpClient.newHttpClient().send(
                    HttpRequest.newBuilder(URI.create(base + "/api/guardar"))
                            .version(HttpClient.Version.HTTP_1_1)
                            .header("Cookie", sesion)
                            .header(Csrf.HEADER, "token-inventado")
                            .POST(HttpRequest.BodyPublishers.noBody()).build(),
                    HttpResponse.BodyHandlers.ofString());
            Check.equal("POST con token erróneo da 403", tokenMalo.statusCode(), 403);

            HttpResponse<String> exento = send(base + "/api/webhook", "POST");
            Check.equal("@CsrfExempt salta la comprobación", exento.statusCode(), 200);
        } finally {
            server.stop();
        }
    }

    private static void rateLimit() throws Exception {
        RateLimit limite = RateLimit.of(3, Duration.ofSeconds(30));
        Server server = Cero.app().host("127.0.0.1").port(0).quiet().reporter(ErrorReporter.silent())
                .use(limite)
                .controllers(ApiController.class)
                .start();
        try {
            String base = "http://127.0.0.1:" + server.port();

            HttpResponse<String> primera = send(base + "/api", "GET");
            Check.equal("la primera pasa", primera.statusCode(), 200);
            Check.equal("anuncia el límite",
                    primera.headers().firstValue("x-ratelimit-limit").orElse(null), "3");
            Check.equal("y lo que queda",
                    primera.headers().firstValue("x-ratelimit-remaining").orElse(null), "2");

            send(base + "/api", "GET");
            send(base + "/api", "GET");

            HttpResponse<String> cuarta = send(base + "/api", "GET");
            Check.equal("la cuarta da 429", cuarta.statusCode(), 429);
            Check.that("con Retry-After", cuarta.headers().firstValue("retry-after").isPresent());
            Check.equal("y sin cupo restante",
                    cuarta.headers().firstValue("x-ratelimit-remaining").orElse(null), "0");

            Check.equal("cambiar de ruta no da cuota nueva",
                    send(base + "/api/token", "GET").statusCode(), 429);

            limite.reset();
            Check.equal("reset devuelve el cupo", send(base + "/api", "GET").statusCode(), 200);
        } finally {
            server.stop();
        }
    }

    private static void rateLimitConLaTablaLlena() throws Exception {
        RateLimit limite = RateLimit.of(1, Duration.ofSeconds(30)).maxClaves(2).keyBy(c -> c.query("k"));
        Server server = Cero.app().host("127.0.0.1").port(0).quiet().reporter(ErrorReporter.silent())
                .use(limite)
                .controllers(ApiController.class)
                .start();
        try {
            String base = "http://127.0.0.1:" + server.port() + "/api";
            send(base + "?k=a", "GET");
            send(base + "?k=b", "GET");
            Check.equal("con la tabla llena, una clave nueva entra", send(base + "?k=c", "GET").statusCode(), 200);
            Check.equal("y también se limita", send(base + "?k=c", "GET").statusCode(), 429);
            Check.equal("sin pasar del tope de claves", limite.tracked(), 2);
            Check.equal("sin clave se puede pedir", send(base, "GET").statusCode(), 200);
            Check.equal("y todas las peticiones sin clave comparten cupo", send(base, "GET").statusCode(), 429);
        } finally {
            server.stop();
        }
    }

    private static void rateLimitTrasProxy() throws Exception {
        ServerOptions opciones = ServerOptions.builder().host("127.0.0.1").port(0)
                .trustProxy("127.0.0.1", "10.0.0.2").build();
        Server server = Cero.app().options(opciones).quiet().reporter(ErrorReporter.silent())
                .use(RateLimit.of(1, Duration.ofSeconds(30)))
                .controllers(ApiController.class)
                .start();
        try {
            String base = "http://127.0.0.1:" + server.port() + "/api";
            Check.equal("la primera de un cliente pasa",
                    send(base, "GET", "X-Forwarded-For", "1.1.1.1, 203.0.113.7, 10.0.0.2").statusCode(), 200);
            Check.equal("inventarse el principio de X-Forwarded-For no da cuota nueva",
                    send(base, "GET", "X-Forwarded-For", "2.2.2.2, 203.0.113.7, 10.0.0.2").statusCode(), 429);
            Check.equal("ni mandarlo en otra línea",
                    send(base, "GET", "X-Forwarded-For", "3.3.3.3",
                            "X-Forwarded-For", "203.0.113.7").statusCode(), 429);
            Check.equal("otro cliente tiene su cupo",
                    send(base, "GET", "X-Forwarded-For", "203.0.113.8").statusCode(), 200);
        } finally {
            server.stop();
        }
    }

    private static void rateLimitPorRed() {
        Check.equal("dos IPv6 del mismo /64 son la misma clave",
                RateLimit.red("2001:db8:1:2::1"), RateLimit.red("2001:db8:1:2:ffff::9%en0"));
        Check.that("y de otro /64, no",
                !RateLimit.red("2001:db8:1:2::1").equals(RateLimit.red("2001:db8:1:3::1")));
        Check.equal("una IPv4 envuelta en IPv6 es la IPv4", RateLimit.red("::ffff:203.0.113.7"), "203.0.113.7");
        Check.equal("y una IPv4 queda como está", RateLimit.red("203.0.113.7"), "203.0.113.7");
    }

    private static void sanitizado() {
        Check.equal("elimina script",
                Sanitize.html("hola <script>alert(1)</script> mundo"), "hola  mundo");
        Check.equal("elimina style",
                Sanitize.html("a<style>body{}</style>b"), "ab");
        Check.equal("elimina iframe",
                Sanitize.html("a<iframe src=x></iframe>b"), "ab");
        Check.equal("elimina manejadores de evento",
                Sanitize.html("<div onclick=\"malo()\">x</div>"), "<div>x</div>");
        Check.equal("elimina el protocolo javascript",
                Sanitize.html("<a href=\"javascript:malo()\">x</a>"), "<a>x</a>");
        Check.equal("conserva el marcado inocuo",
                Sanitize.html("<p><b>hola</b></p>"), "<p><b>hola</b></p>");

        Check.equal("text quita todas las etiquetas",
                Sanitize.text("<p>hola <b>mundo</b></p>"), "hola mundo");
        Check.equal("text sobre script no deja rastro",
                Sanitize.text("<script>alert(1)</script>texto"), "texto");

        Check.equal("filename quita la ruta", Sanitize.filename("../../etc/passwd"), "passwd");
        Check.equal("filename quita separadores de Windows",
                Sanitize.filename("C:\\temp\\a.txt"), "a.txt");
        Check.equal("filename limpia caracteres raros",
                Sanitize.filename("in forme;rm -rf.pdf"), "in_forme_rm_-rf.pdf");
        Check.equal("filename nunca queda vacío", Sanitize.filename("..."), "archivo");
        Check.equal("filename deja pasar lo normal", Sanitize.filename("informe_2026.pdf"),
                "informe_2026.pdf");
    }

    private static void validacionEnRuta() throws Exception {
        Server server = Cero.app().host("127.0.0.1").port(0).quiet().reporter(ErrorReporter.silent())
                .controllers(ApiController.class)
                .start();
        try {
            String base = "http://127.0.0.1:" + server.port();

            HttpResponse<String> bueno = post(base + "/api/registro", "{\"nombre\":\"Ana\"}");
            Check.equal("un cuerpo válido pasa", bueno.statusCode(), 200);
            Check.equal("y llega al controlador", bueno.body(), "Ana");

            Check.equal("un número que no cabe da 400",
                    post(base + "/api/pedido", "{\"cantidad\":4294967297}").statusCode(), 400);
            Check.equal("y un decimal donde va un entero, también",
                    post(base + "/api/pedido", "{\"cantidad\":9.9}").statusCode(), 400);

            HttpResponse<String> malo = post(base + "/api/registro", "{\"nombre\":\"\"}");
            Check.equal("un cuerpo inválido da 422", malo.statusCode(), 422);
            Check.that("y detalla el campo", malo.body().contains("\"nombre\":\"es obligatorio\""));
            Check.that("bajo la clave fields", malo.body().contains("\"fields\""));
        } finally {
            server.stop();
        }
    }

    private static HttpResponse<String> send(String url, String method, String... headers)
            throws Exception {
        HttpRequest.Builder request = HttpRequest.newBuilder(URI.create(url))
                .version(HttpClient.Version.HTTP_1_1);
        for (int i = 0; i < headers.length; i += 2) {
            request.header(headers[i], headers[i + 1]);
        }
        request.method(method, HttpRequest.BodyPublishers.noBody());
        return HttpClient.newBuilder().version(HttpClient.Version.HTTP_1_1).build()
                .send(request.build(), HttpResponse.BodyHandlers.ofString());
    }

    private static HttpResponse<String> post(String url, String body) throws Exception {
        return HttpClient.newBuilder().version(HttpClient.Version.HTTP_1_1).build().send(
                HttpRequest.newBuilder(URI.create(url))
                        .version(HttpClient.Version.HTTP_1_1)
                        .header("Content-Type", "application/json")
                        .POST(HttpRequest.BodyPublishers.ofString(body)).build(),
                HttpResponse.BodyHandlers.ofString());
    }
}
