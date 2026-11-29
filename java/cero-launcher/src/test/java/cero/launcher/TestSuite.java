package cero.launcher;

import java.io.ByteArrayInputStream;
import java.io.IOException;
import java.net.URI;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;
import java.nio.charset.StandardCharsets;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.ArrayList;
import java.util.Comparator;
import java.util.List;
import java.util.concurrent.TimeUnit;
import java.util.jar.JarFile;
import java.util.zip.ZipEntry;
import java.util.zip.ZipInputStream;
import javax.tools.ToolProvider;

final class TestSuite {

    private static int pasadas;
    private static int fallidas;

    void main() throws Exception {
        System.out.println();
        System.out.println("── cero-launcher, el jar que arranca solo");

        Path salida = Path.of("target", "prueba-app.jar");
        Files.deleteIfExists(salida);

        List<Path> entradas = new ArrayList<>(delClasspath());

        int total = Packager.conMain("cero.launcher.Servidor").anadir(entradas).escribir(salida);

        comprobar("el jar se escribe", Files.exists(salida));
        comprobar("con entradas dentro", total > 100);

        try (var jar = new JarFile(salida.toFile())) {
            comprobar("declara la clase principal",
                    "cero.launcher.Servidor".equals(jar.getManifest()
                            .getMainAttributes().getValue("Main-Class")));
            comprobar("trae la clase de la aplicación",
                    jar.getEntry("cero/launcher/Servidor.class") != null);
            comprobar("y las clases del framework",
                    jar.getEntry("cero/http/Server.class") != null);
            comprobar("sin firmas heredadas de los jar de origen",
                    jar.stream().noneMatch(e -> e.getName().toUpperCase().endsWith(".SF")));
            comprobar("y sin los manifiestos originales",
                    jar.stream().filter(e -> e.getName().equals("META-INF/MANIFEST.MF")).count() <= 1);
        }

        arrancaSolo(salida);
        generaProyectoSinVistas();
        laPlantillaEsLaFormaCorta();

        comprobar("sin clase principal no se empaqueta", lanza(() -> Packager.conMain("  ")));
        comprobar("sin entradas tampoco", lanza(() -> {
            try {
                Packager.conMain("X").escribir(Path.of("target", "vacio.jar"));
            } catch (IOException imposible) {
                throw new IllegalStateException(imposible);
            }
        }));

        System.out.println();
        System.out.println("──────────────────────────────────────────────────");
        System.out.printf("  TOTAL  pass=%d  fail=%d%n", pasadas, fallidas);
        if (fallidas > 0) {
            System.exit(1);
        }
    }

    private static void generaProyectoSinVistas() throws Exception {
        byte[] zip = GeneradorProyecto.construir(
                GeneradorProyecto.Peticion.de("com.ejemplo", "mi-app", "Mi app", "ninguno"));
        boolean limpio = true;
        String pom = "";
        try (var entrada = new ZipInputStream(new ByteArrayInputStream(zip))) {
            for (ZipEntry e = entrada.getNextEntry(); e != null; e = entrada.getNextEntry()) {
                var texto = new String(entrada.readAllBytes(), StandardCharsets.UTF_8);
                if (e.getName().contains("plantillas/") || texto.contains("cero" + "-view")
                        || texto.contains("View" + "Renderer") || texto.contains("plantillas/")) {
                    limpio = false;
                }
                if (e.getName().equals("pom.xml")) {
                    pom = texto;
                }
            }
        }
        comprobar("generaProyectoSinVistas: ningún archivo habla de vistas", limpio);
        comprobar("generaProyectoSinVistas: el pom solo depende de cero-core",
                pom.contains("<artifactId>cero-core</artifactId>")
                        && pom.split("<dependency>", -1).length == 2);
    }

    private static void laPlantillaEsLaFormaCorta() throws Exception {
        var peticion = GeneradorProyecto.Peticion.de("com.ejemplo", "mi-app", "Mi app", "ninguno");
        Path raiz = Path.of("target", "plantilla");
        borrar(raiz);
        Path sola = raiz.resolve("sola");
        Nuevo.descomprimir(GeneradorProyecto.construir(peticion), sola);
        Path conFront = raiz.resolve("con-front");
        Nuevo.descomprimir(GeneradorProyecto.construir(peticion), conFront);
        Frontend.cablearBackend(conFront, peticion);

        for (Path proyecto : List.of(sola, conFront)) {
            Path fuentes = proyecto.resolve("src/main/java/com/ejemplo/miapp");
            String app = Files.readString(fuentes.resolve("App.java"));
            String que = proyecto.getFileName() + ": ";
            comprobar(que + "App arranca con listen()", app.contains(".listen();"));
            comprobar(que + "sin start().await() ni el puerto a mano",
                    !app.contains(".start()") && !app.contains(".await()") && !app.contains(".port("));
            comprobar(que + "sin comentarios", app.lines().map(String::strip)
                    .noneMatch(linea -> linea.startsWith("//") || linea.startsWith("/*")));
            int salida = ToolProvider.getSystemJavaCompiler().run(null, null, null,
                    "-d", proyecto.resolve("clases").toString(),
                    "-cp", System.getProperty("java.class.path"),
                    fuentes.resolve("App.java").toString(), fuentes.resolve("InicioController.java").toString());
            comprobar(que + "y compila contra este cero-core", salida == 0);
        }
        comprobar("el pom generado no lleva comentarios",
                !Files.readString(sola.resolve("pom.xml")).contains("<!--"));
    }

    private static void borrar(Path raiz) throws IOException {
        if (!Files.exists(raiz)) {
            return;
        }
        try (var todos = Files.walk(raiz)) {
            for (Path p : todos.sorted(Comparator.reverseOrder()).toList()) {
                Files.delete(p);
            }
        }
    }

    private static void arrancaSolo(Path jar) throws Exception {
        Process proceso = new ProcessBuilder(
                Path.of(System.getProperty("java.home"), "bin", "java").toString(),
                "-jar", jar.toString(), "18123")
                .redirectErrorStream(true)
                .start();
        try {
            String cuerpo = null;
            for (int intento = 0; intento < 100 && cuerpo == null; intento++) {
                try {
                    cuerpo = HttpClient.newHttpClient().send(
                            HttpRequest.newBuilder(URI.create("http://127.0.0.1:18123/"))
                                    .version(HttpClient.Version.HTTP_1_1).build(),
                            HttpResponse.BodyHandlers.ofString()).body();
                } catch (IOException todavia) {
                    Thread.sleep(100);
                }
            }
            comprobar("java -jar arranca el servidor y responde", "empaquetado".equals(cuerpo));
        } finally {
            proceso.destroy();
            proceso.waitFor(10, TimeUnit.SECONDS);
        }
    }

    private static List<Path> delClasspath() {
        List<Path> entradas = new ArrayList<>();
        for (String parte : System.getProperty("java.class.path")
                .split(System.getProperty("path.separator"))) {
            Path candidato = Path.of(parte);
            if (Files.exists(candidato)) {
                entradas.add(candidato);
            }
        }
        return entradas;
    }

    private static boolean lanza(Runnable accion) {
        try {
            accion.run();
            return false;
        } catch (RuntimeException esperado) {
            return true;
        }
    }

    private static void comprobar(String nombre, boolean condicion) {
        if (condicion) {
            pasadas++;
            System.out.println("  OK  " + nombre);
        } else {
            fallidas++;
            System.out.println("  XX  " + nombre);
        }
    }

}
