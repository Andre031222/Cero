package cero.core;

import java.sql.Date;
import java.sql.Time;
import java.sql.Timestamp;
import java.time.Instant;
import java.time.LocalDate;
import java.util.ArrayList;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;
import java.util.Optional;
import java.util.UUID;

final class JsonTests {

    private JsonTests() {
    }

    record Persona(String nombre, int edad, boolean activo) {
    }

    record Equipo(String nombre, List<Persona> miembros) {
    }

    enum Estado { ALTA, BAJA }

    static final class Cuenta {
        private String titular;
        private double saldo;

        public String getTitular() {
            return titular;
        }

        public double getSaldo() {
            return saldo;
        }
    }

    static void run() {
        Check.group("json");

        escritura();
        lectura();
        vinculacion();
        camposAjenos();
        numerosQueNoCaben();
        errores();
    }

    private static void escritura() {
        Check.equal("null", Json.write(null), "null");
        Check.equal("cadena", Json.write("hola"), "\"hola\"");
        Check.equal("entero", Json.write(42), "42");
        Check.equal("decimal", Json.write(1.5), "1.5");
        Check.equal("booleano", Json.write(true), "true");
        Check.equal("lista", Json.write(List.of(1, 2, 3)), "[1,2,3]");
        Check.equal("mapa", Json.write(new LinkedHashMap<>(Map.of("a", 1))), "{\"a\":1}");
        Check.equal("record", Json.write(new Persona("Ana", 30, true)),
                "{\"nombre\":\"Ana\",\"edad\":30,\"activo\":true}");
        Check.equal("record anidado",
                Json.write(new Equipo("core", List.of(new Persona("Ana", 30, true)))),
                "{\"nombre\":\"core\",\"miembros\":[{\"nombre\":\"Ana\",\"edad\":30,\"activo\":true}]}");
        Check.equal("enum", Json.write(Estado.ALTA), "\"ALTA\"");
        Check.equal("optional con valor", Json.write(Optional.of("x")), "\"x\"");
        Check.equal("optional vacío", Json.write(Optional.empty()), "null");
        Check.equal("array nativo", Json.write(new int[]{1, 2}), "[1,2]");
        Check.equal("uuid", Json.write(UUID.fromString("00000000-0000-0000-0000-000000000001")),
                "\"00000000-0000-0000-0000-000000000001\"");
        Check.equal("instante", Json.write(Instant.parse("2026-08-01T10:00:00Z")),
                "\"2026-08-01T10:00:00Z\"");
        Check.equal("fecha", Json.write(LocalDate.of(2026, 8, 1)), "\"2026-08-01\"");

        Check.equal("hora sql es etiqueta de reloj, no instante",
                Json.write(Time.valueOf("19:00:00")), "\"19:00:00\"");
        Check.equal("fecha sql no se desplaza a UTC",
                Json.write(Date.valueOf("2026-10-01")), "\"2026-10-01\"");
        Check.equal("marca de tiempo sql sí es un instante",
                Json.write(Timestamp.from(Instant.parse("2026-08-01T10:00:00Z"))),
                "\"2026-08-01T10:00:00Z\"");
        Check.equal("escapes", Json.write("a\"b\\c\nd\te"), "\"a\\\"b\\\\c\\nd\\te\"");
        Check.equal("control", Json.write("\u0001"), "\"\\u0001\"");
        Check.equal("acentos sin escapar", Json.write("añó"), "\"añó\"");
        Check.equal("NaN se serializa como null", Json.write(Double.NaN), "null");
        Check.equal("infinito se serializa como null", Json.write(Double.POSITIVE_INFINITY), "null");

        var cuenta = new Cuenta();
        cuenta.titular = "Ana";
        cuenta.saldo = 10.5;
        String bean = Json.write(cuenta);
        Check.that("bean usa getters", bean.contains("\"titular\":\"Ana\"") && bean.contains("\"saldo\":10.5"));
    }

    private static void lectura() {
        Check.equal("lee cadena", Json.read("\"hola\""), "hola");
        Check.equal("lee entero como long", Json.read("42"), 42L);
        Check.equal("lee decimal", Json.read("1.5"), 1.5);
        Check.equal("lee negativo", Json.read("-7"), -7L);
        Check.equal("lee exponente", Json.read("1e2"), 100.0);
        Check.equal("lee booleano", Json.read("true"), Boolean.TRUE);
        Check.equal("lee null", Json.read("null"), null);
        Check.equal("lee lista", Json.read("[1,2]"), List.of(1L, 2L));
        Check.equal("lee objeto", Json.read("{\"a\":1}"), Map.of("a", 1L));
        Check.equal("ignora espacios", Json.read("  {  \"a\" : 1 }  "), Map.of("a", 1L));
        Check.equal("lee escapes", Json.read("\"a\\nb\""), "a\nb");
        Check.equal("lee unicode", Json.read("\"\\u00f1\""), "ñ");
        Check.equal("lista vacía", Json.read("[]"), List.of());
        Check.equal("objeto vacío", Json.read("{}"), Map.of());
        Check.equal("anidado",
                Json.read("{\"a\":{\"b\":[1]}}"), Map.of("a", Map.of("b", List.of(1L))));
    }

    private static void vinculacion() {
        Persona persona = Json.read("{\"nombre\":\"Ana\",\"edad\":30,\"activo\":true}", Persona.class);
        Check.equal("record: nombre", persona.nombre(), "Ana");
        Check.equal("record: edad", persona.edad(), 30);
        Check.equal("record: activo", persona.activo(), true);

        Equipo equipo = Json.read(
                "{\"nombre\":\"core\",\"miembros\":[{\"nombre\":\"Ana\",\"edad\":30,\"activo\":true}]}",
                Equipo.class);
        Check.equal("record anidado: tamaño", equipo.miembros().size(), 1);
        Check.equal("record anidado: elemento", equipo.miembros().get(0).nombre(), "Ana");

        Check.equal("campo ausente queda a cero",
                Json.read("{\"nombre\":\"Ana\"}", Persona.class).edad(), 0);
        Check.equal("vincula a int", Json.bind(30L, int.class), 30);
        Check.equal("vincula texto a int", Json.bind("30", int.class), 30);
        Check.equal("vincula texto a boolean", Json.bind("true", boolean.class), true);
        Check.equal("vincula texto a enum", Json.bind("ALTA", Estado.class), Estado.ALTA);
        Check.equal("vincula texto a fecha", Json.bind("2026-08-01", LocalDate.class),
                LocalDate.of(2026, 8, 1));

        Cuenta cuenta = Json.read("{\"titular\":\"Ana\",\"saldo\":10.5}", Cuenta.class);
        Check.equal("bean: titular", cuenta.getTitular(), "Ana");
        Check.equal("bean: saldo", cuenta.getSaldo(), 10.5);

        Check.equal("ida y vuelta",
                Json.read(Json.write(new Persona("Ana", 30, true)), Persona.class),
                new Persona("Ana", 30, true));
    }

    static final class FichaConEstado {
        static String moneda = "PEN";
        final List<String> roles = new ArrayList<>();
        transient boolean admin;
        String nombre;
    }

    private static void camposAjenos() {
        FichaConEstado cuenta = Json.read("{\"nombre\":\"Ana\",\"moneda\":\"USD\",\"roles\":[\"admin\"],\"admin\":true}",
                FichaConEstado.class);
        Check.equal("un campo normal se llena", cuenta.nombre, "Ana");
        Check.equal("un campo static no lo toca el cuerpo", FichaConEstado.moneda, "PEN");
        Check.that("ni uno final", cuenta.roles.isEmpty());
        Check.that("ni uno transient", !cuenta.admin);
    }

    private static void numerosQueNoCaben() {
        Check.equal("9.0 es un entero", Json.read("9.0", int.class), 9);
        Check.equal("el mayor long entra", Json.read("9223372036854775807", long.class), Long.MAX_VALUE);
        Check.raises("4294967297 no entra en un int", IllegalArgumentException.class,
                () -> Json.read("4294967297", int.class));
        Check.raises("9.9 no es un entero", IllegalArgumentException.class, () -> Json.read("9.9", Integer.class));
        Check.raises("9223372036854775808 no entra en un long", IllegalArgumentException.class,
                () -> Json.read("9223372036854775808", long.class));
        Check.raises("300 no entra en un byte", IllegalArgumentException.class, () -> Json.read("300", byte.class));
        Check.raises("ni 1e999999999 en un long", IllegalArgumentException.class,
                () -> Json.read("1e999999999", long.class));
    }

    private static void errores() {
        Check.raises("json truncado", IllegalArgumentException.class, () -> Json.read("{\"a\":"));
        Check.raises("cadena sin cerrar", IllegalArgumentException.class, () -> Json.read("\"abc"));
        Check.raises("contenido sobrante", IllegalArgumentException.class, () -> Json.read("{} {}"));
        Check.raises("documento vacío", IllegalArgumentException.class, () -> Json.read(""));
        Check.raises("clave sin comillas", IllegalArgumentException.class, () -> Json.read("{a:1}"));

        List<Object> ciclo = new ArrayList<>();
        ciclo.add(ciclo);
        Check.raises("ciclo al serializar", IllegalArgumentException.class, () -> Json.write(ciclo));

        anidamiento();
    }

    private static void anidamiento() {
        Check.group("json · anidamiento");

        Check.that("64 niveles de array pasan",
                Json.read("[".repeat(64) + "]".repeat(64)) instanceof List);
        Check.that("64 niveles de objeto pasan",
                Json.read("{\"a\":".repeat(63) + "1" + "}".repeat(63)) instanceof Map);

        Check.raises("65 niveles se rechazan", IllegalArgumentException.class,
                () -> Json.read("[".repeat(65) + "]".repeat(65)));
        Check.raises("un array de cien mil niveles no revienta la pila",
                IllegalArgumentException.class, () -> Json.read("[".repeat(100_000)));
        Check.raises("un objeto de cien mil niveles tampoco",
                IllegalArgumentException.class, () -> Json.read("{\"a\":".repeat(100_000)));
        Check.raises("alternando objeto y array igual", IllegalArgumentException.class,
                () -> Json.read("[{\"a\":".repeat(50_000)));

        var hermanos = new StringBuilder("[");
        for (int i = 0; i < 1_000; i++) {
            hermanos.append(i > 0 ? "," : "").append("[[1]]");
        }
        Check.that("mil ramas poco hondas pasan",
                Json.read(hermanos.append("]").toString()) instanceof List<?> lista
                        && lista.size() == 1_000);
    }
}
