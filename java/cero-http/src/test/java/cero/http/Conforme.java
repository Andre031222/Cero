package cero.http;

class Conforme {

    void main(String[] args) throws InterruptedException {
        var opciones = ServerOptions.builder().host("127.0.0.1")
                .port(args.length > 0 ? Integer.parseInt(args[0]) : ServerOptions.portFrom(System.getenv("PUERTO")));
        if (args.length > 1) {
            int plazo = Integer.parseInt(args[1]);
            opciones.idleTimeoutMillis(2 * plazo).writeTimeoutMillis(plazo);
        }
        Server.start(opciones.build(), Conforme::rutas).awaitSigterm();
    }

    private static void rutas(Request peticion, Response respuesta) throws Exception {
        switch (peticion.path()) {
            case "/eco" -> respuesta.send(peticion.bodyBytes());
            case "/cabecera" -> respuesta.header("X-Valor", peticion.bodyText()).text("ok");
            case "/grande" -> respuesta.text("x".repeat(1 << 20));
            case "/descarga" -> respuesta.text("x".repeat(32 << 20));
            default -> respuesta.text("cero, conforme\n");
        }
    }
}
