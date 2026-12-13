package cero.core;

import java.math.BigInteger;
import java.net.URLEncoder;
import java.nio.charset.StandardCharsets;
import java.security.KeyFactory;
import java.security.MessageDigest;
import java.security.SecureRandom;
import java.security.Signature;
import java.security.spec.RSAPublicKeySpec;
import java.time.Instant;
import java.util.Base64;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;
import java.util.concurrent.ConcurrentHashMap;

public final class OAuth {

    private static final SecureRandom ALEATORIO = new SecureRandom();
    private static final Base64.Encoder URL64 = Base64.getUrlEncoder().withoutPadding();
    private static final Base64.Decoder URL64_DEC = Base64.getUrlDecoder();

    private static final String SESION = "cero.oauth";

    private static final Map<String, Claves> CACHE_CLAVES = new ConcurrentHashMap<>();

    private static final long VIDA_CLAVES_MILLIS = 10 * 60_000L;

    private static final long HOLGURA_SEGUNDOS = 30;

    private record Claves(List<?> juego, long expira) {
    }

    private final Proveedor proveedor;
    private final String idCliente;
    private final String secreto;
    private final String redireccion;
    private final List<String> alcances;
    private final List<String> inquilinos;

    private OAuth(Proveedor proveedor, String idCliente, String secreto,
                  String redireccion, List<String> alcances, List<String> inquilinos) {
        this.proveedor = proveedor;
        this.idCliente = requerido(idCliente, "idCliente");
        this.secreto = requerido(secreto, "secreto");
        this.redireccion = requerido(redireccion, "redireccion");
        this.alcances = alcances;
        this.inquilinos = inquilinos;
    }

    public static OAuth google(String idCliente, String secreto, String redireccion) {
        return new OAuth(Proveedor.GOOGLE, idCliente, secreto, redireccion,
                List.of("openid", "email", "profile"), List.of());
    }

    public static OAuth microsoft(String idCliente, String secreto, String redireccion, String... inquilinos) {
        return new OAuth(Proveedor.MICROSOFT, idCliente, secreto, redireccion,
                List.of("openid", "email", "profile"), List.of(inquilinos));
    }

    public static OAuth github(String idCliente, String secreto, String redireccion) {
        return new OAuth(Proveedor.GITHUB, idCliente, secreto, redireccion, List.of("read:user", "user:email"), List.of());
    }

    public static OAuth de(Proveedor proveedor, String idCliente, String secreto,
                           String redireccion, String... alcances) {
        return new OAuth(proveedor, idCliente, secreto, redireccion, List.of(alcances), List.of());
    }

    public OAuth alcances(String... valores) {
        return new OAuth(proveedor, idCliente, secreto, redireccion, List.of(valores), inquilinos);
    }

    public OAuth inquilinos(String... valores) {
        return new OAuth(proveedor, idCliente, secreto, redireccion, alcances, List.of(valores));
    }

    public Salida autorizar(Context contexto) {
        Salida salida = autorizar();
        contexto.session().set(SESION, salida.verificador() + "|" + salida.estado());
        return salida;
    }

    public Identidad intercambiar(Context contexto) {
        Object guardado = contexto.session().get(SESION);
        if (!(guardado instanceof String pareja) || pareja.indexOf('|') < 0) {
            throw new OAuthException("no hay un intercambio OAuth en curso en esta sesión");
        }
        contexto.session().remove(SESION);

        int barra = pareja.indexOf('|');
        String verificador = pareja.substring(0, barra);
        String estadoEsperado = pareja.substring(barra + 1);
        String estadoRecibido = contexto.query("state");

        if (estadoRecibido == null || !igualesEnTiempoConstante(estadoEsperado, estadoRecibido)) {
            throw new OAuthException("el estado no coincide: el retorno no es de esta sesión");
        }
        return intercambiar(contexto.query("code"), verificador);
    }

    public Salida autorizar() {
        String verificador = azar(64);
        String estado = azar(32);
        String reto = URL64.encodeToString(sha256(verificador.getBytes(StandardCharsets.US_ASCII)));

        var url = new StringBuilder(proveedor.autorizacion())
                .append(proveedor.autorizacion().indexOf('?') >= 0 ? '&' : '?')
                .append("client_id=").append(escapar(idCliente))
                .append("&redirect_uri=").append(escapar(redireccion))
                .append("&response_type=code")
                .append("&scope=").append(escapar(String.join(" ", alcances)))
                .append("&state=").append(escapar(estado))
                .append("&code_challenge=").append(escapar(reto))
                .append("&code_challenge_method=S256");

        if (proveedor.pideConsentimiento()) {
            url.append("&access_type=offline&prompt=consent");
        }
        return new Salida(url.toString(), verificador, estado);
    }

    public Identidad intercambiar(String codigo, String verificador) {
        if (codigo == null || codigo.isBlank()) {
            throw new IllegalArgumentException("falta el código de autorización");
        }
        Map<String, Object> campos = new LinkedHashMap<>();
        campos.put("client_id", idCliente);
        campos.put("client_secret", secreto);
        campos.put("code", codigo);
        campos.put("code_verifier", verificador);
        campos.put("grant_type", "authorization_code");
        campos.put("redirect_uri", redireccion);

        Http.Respuesta respuesta = Http.to(proveedor.token())
                .header("Accept", "application/json")
                .retry(2)
                .postForm(campos);

        if (!respuesta.ok()) {
            throw new OAuthException("el proveedor rechazó el canje: " + respuesta.cuerpo());
        }
        var tokens = (Map<?, ?>) respuesta.json();
        String acceso = texto(tokens.get("access_token"));
        String identidad = texto(tokens.get("id_token"));

        if (identidad != null && proveedor.emisor() != null) {
            return desdeIdToken(identidad, acceso);
        }
        if (acceso == null) {
            throw new OAuthException("la respuesta no trae access_token");
        }
        return desdePerfil(acceso);
    }

    public Identidad verificarIdToken(String idToken) {
        String[] partes = idToken.split("\\.");
        if (partes.length != 3) {
            throw new OAuthException("el id_token no tiene tres partes");
        }
        var cabecera = (Map<?, ?>) Json.read(new String(URL64_DEC.decode(partes[0]), StandardCharsets.UTF_8));
        var cuerpo = (Map<?, ?>) Json.read(new String(URL64_DEC.decode(partes[1]), StandardCharsets.UTF_8));

        String algoritmo = texto(cabecera.get("alg"));
        if (!"RS256".equals(algoritmo)) {
            throw new OAuthException("algoritmo no admitido en el id_token: " + algoritmo);
        }
        if (!firmaValida(partes, texto(cabecera.get("kid")))) {
            throw new OAuthException("la firma del id_token no es válida");
        }
        comprobarReivindicaciones(cuerpo);
        return identidadDe(cuerpo);
    }

    private Identidad desdeIdToken(String idToken, String acceso) {
        Identidad quien = verificarIdToken(idToken);
        return new Identidad(quien.sujeto(), quien.correo(), quien.correoVerificado(),
                quien.nombre(), quien.foto(), acceso, idToken);
    }

    private Identidad desdePerfil(String acceso) {
        Http.Respuesta perfil = Http.to(proveedor.perfil())
                .bearer(acceso)
                .header("Accept", "application/json")
                .get();
        if (!perfil.ok()) {
            throw new OAuthException("no se pudo leer el perfil: " + perfil.cuerpo());
        }
        var datos = (Map<?, ?>) perfil.json();
        return new Identidad(
                texto(datos.get("id") != null ? datos.get("id") : datos.get("sub")),
                texto(datos.get("email")),
                Boolean.TRUE.equals(datos.get("email_verified")),
                texto(datos.get("name") != null ? datos.get("name") : datos.get("login")),
                texto(datos.get("picture") != null ? datos.get("picture") : datos.get("avatar_url")),
                acceso, null);
    }

    private void comprobarReivindicaciones(Map<?, ?> cuerpo) {
        String audiencia = texto(cuerpo.get("aud"));
        if (!idCliente.equals(audiencia)) {
            throw new OAuthException("el id_token es para otra aplicación: " + audiencia);
        }
        String emisor = texto(cuerpo.get("iss"));
        String inquilino = texto(cuerpo.get("tid"));
        if (emisor == null || !proveedor.emisorValido(emisor, inquilino)
                || (!inquilinos.isEmpty() && !inquilinos.contains(inquilino))) {
            throw new OAuthException("emisor inesperado: " + emisor);
        }
        long ahora = Instant.now().getEpochSecond();
        if (!(cuerpo.get("exp") instanceof Number caduca) || caduca.longValue() + HOLGURA_SEGUNDOS < ahora) {
            throw new OAuthException("el id_token está caducado o no dice cuándo caduca");
        }
        for (String desde : List.of("nbf", "iat")) {
            if (cuerpo.get(desde) instanceof Number cuando && cuando.longValue() - HOLGURA_SEGUNDOS > ahora) {
                throw new OAuthException("el id_token todavía no vale: " + desde);
            }
        }
        if (texto(cuerpo.get("sub")) == null) {
            throw new OAuthException("el id_token no trae sub");
        }
    }

    private Identidad identidadDe(Map<?, ?> cuerpo) {
        String sujeto = texto(cuerpo.get("sub"));
        String inquilino = texto(cuerpo.get("tid"));
        boolean porInquilino = proveedor.emisor().contains("{tid}");
        return new Identidad(
                porInquilino ? inquilino + "/" + sujeto : sujeto,
                texto(cuerpo.get("email")),
                Boolean.TRUE.equals(cuerpo.get("email_verified"))
                        && (!porInquilino || inquilinos.contains(inquilino)),
                texto(cuerpo.get("name")),
                texto(cuerpo.get("picture")),
                null, null);
    }

    private boolean firmaValida(String[] partes, String kid) {
        if (verificaCon(clavesDelProveedor(false), partes, kid)) {
            return true;
        }
        return verificaCon(clavesDelProveedor(true), partes, kid);
    }

    private List<?> clavesDelProveedor(boolean forzar) {
        String url = proveedor.claves();
        Claves guardadas = CACHE_CLAVES.get(url);
        if (!forzar && guardadas != null && guardadas.expira() > System.currentTimeMillis()) {
            return guardadas.juego();
        }
        Http.Respuesta claves = Http.to(url).retry(2).get();
        if (!claves.ok()) {
            throw new OAuthException("no se pudieron leer las claves del proveedor");
        }
        Object lista = ((Map<?, ?>) claves.json()).get("keys");
        if (!(lista instanceof List<?> items)) {
            throw new OAuthException("el juego de claves no tiene el formato esperado");
        }
        CACHE_CLAVES.put(url, new Claves(items, System.currentTimeMillis() + VIDA_CLAVES_MILLIS));
        return items;
    }

    private boolean verificaCon(List<?> items, String[] partes, String kid) {
        byte[] firmado = (partes[0] + "." + partes[1]).getBytes(StandardCharsets.US_ASCII);
        byte[] firma = URL64_DEC.decode(partes[2]);

        for (Object item : items) {
            if (!(item instanceof Map<?, ?> clave)) {
                continue;
            }
            if (kid != null && !kid.equals(texto(clave.get("kid")))) {
                continue;
            }
            if (!"RSA".equals(texto(clave.get("kty")))) {
                continue;
            }
            try {
                var modulo = new BigInteger(1, URL64_DEC.decode(texto(clave.get("n"))));
                var exponente = new BigInteger(1, URL64_DEC.decode(texto(clave.get("e"))));
                var publica = KeyFactory.getInstance("RSA")
                        .generatePublic(new RSAPublicKeySpec(modulo, exponente));
                Signature verificador = Signature.getInstance("SHA256withRSA");
                verificador.initVerify(publica);
                verificador.update(firmado);
                if (verificador.verify(firma)) {
                    return true;
                }
            } catch (Exception claveInservible) {
                continue;
            }
        }
        return false;
    }

    private static boolean igualesEnTiempoConstante(String esperado, String recibido) {
        byte[] a = esperado.getBytes(StandardCharsets.UTF_8);
        byte[] b = recibido.getBytes(StandardCharsets.UTF_8);
        int diferencia = a.length ^ b.length;
        for (int i = 0; i < a.length && i < b.length; i++) {
            diferencia |= a[i] ^ b[i];
        }
        return diferencia == 0;
    }

    private static String azar(int bytes) {
        byte[] datos = new byte[bytes];
        ALEATORIO.nextBytes(datos);
        return URL64.encodeToString(datos);
    }

    private static byte[] sha256(byte[] datos) {
        try {
            return MessageDigest.getInstance("SHA-256").digest(datos);
        } catch (Exception imposible) {
            throw new IllegalStateException("falta SHA-256 en la JVM", imposible);
        }
    }

    private static String escapar(String texto) {
        return URLEncoder.encode(texto, StandardCharsets.UTF_8);
    }

    private static String texto(Object valor) {
        return valor == null ? null : String.valueOf(valor);
    }

    private static String requerido(String valor, String nombre) {
        if (valor == null || valor.isBlank()) {
            throw new IllegalArgumentException("falta " + nombre);
        }
        return valor;
    }

    public record Identidad(String sujeto, String correo, boolean correoVerificado,
                            String nombre, String foto, String accessToken, String idToken) {

        public Principal comoPrincipal(String... roles) {
            return Principal.of(correo != null && correoVerificado ? correo : sujeto, roles);
        }
    }

    public record Salida(String url, String verificador, String estado) {
    }

    public record Proveedor(String nombre, String autorizacion, String token,
                            String claves, String perfil, String emisor,
                            boolean pideConsentimiento) {

        public static final Proveedor GOOGLE = new Proveedor("google",
                "https://accounts.google.com/o/oauth2/v2/auth",
                "https://oauth2.googleapis.com/token",
                "https://www.googleapis.com/oauth2/v3/certs",
                "https://www.googleapis.com/oauth2/v3/userinfo",
                "https://accounts.google.com",
                true);

        public static final Proveedor MICROSOFT = new Proveedor("microsoft",
                "https://login.microsoftonline.com/common/oauth2/v2.0/authorize",
                "https://login.microsoftonline.com/common/oauth2/v2.0/token",
                "https://login.microsoftonline.com/common/discovery/v2.0/keys",
                "https://graph.microsoft.com/oidc/userinfo",
                "https://login.microsoftonline.com/{tid}/v2.0",
                false);

        public static final Proveedor GITHUB = new Proveedor("github",
                "https://github.com/login/oauth/authorize",
                "https://github.com/login/oauth/access_token",
                null,
                "https://api.github.com/user",
                null,
                false);

        boolean emisorValido(String recibido, String inquilino) {
            if (emisor == null) {
                return false;
            }
            if (emisor.contains("{tid}")) {
                return inquilino != null && recibido.equals(emisor.replace("{tid}", inquilino));
            }
            return recibido.equals(emisor) || recibido.equals(emisor.replace("https://", ""));
        }
    }

    public static final class OAuthException extends RuntimeException {
        public OAuthException(String mensaje) {
            super(mensaje);
        }
    }
}
