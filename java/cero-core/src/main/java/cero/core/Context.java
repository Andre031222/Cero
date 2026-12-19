package cero.core;

import cero.http.HttpException;
import cero.http.HttpMethod;
import cero.http.Part;
import cero.http.Request;
import cero.http.Response;
import cero.http.Session;

import java.nio.charset.StandardCharsets;
import java.time.DateTimeException;
import java.util.HashMap;
import java.util.List;
import java.util.Map;

public final class Context {

    private final Request request;
    private final Response response;
    private final Map<String, String> pathVariables;
    private final RouteEntry route;
    private final boolean methodNotAllowed;
    private Map<String, Object> attributes;
    private byte[] cuerpo;

    private Principal principal;
    private Messages messages;
    private String idioma;

    Context(Request request, Response response, Map<String, String> pathVariables, RouteEntry route,
            boolean methodNotAllowed) {
        this.request = request;
        this.response = response;
        this.pathVariables = pathVariables;
        this.route = route;
        this.methodNotAllowed = methodNotAllowed;
    }

    boolean methodNotAllowed() {
        return methodNotAllowed;
    }

    public RouteEntry route() {
        return route;
    }

    public boolean routed() {
        return route != null;
    }

    public Request request() {
        return request;
    }

    public Response response() {
        return response;
    }

    public HttpMethod method() {
        return request.method();
    }

    public String path() {
        return request.path();
    }

    public String variable(String name) {
        return pathVariables.get(name);
    }

    public Map<String, String> variables() {
        return pathVariables;
    }

    @Deprecated(since = "0.9.0")
    public String pathVariable(String name) {
        return variable(name);
    }

    @Deprecated(since = "0.9.0")
    public Map<String, String> pathVariables() {
        return variables();
    }

    public String query(String name) {
        return request.query(name);
    }

    public String query(String name, String fallback) {
        String found = request.query(name);
        return found == null ? fallback : found;
    }

    public List<String> queryAll(String name) {
        return request.queryAll(name);
    }

    public String form(String name) {
        return request.form(name);
    }

    public String form(String name, String fallback) {
        String found = request.form(name);
        return found == null ? fallback : found;
    }

    public List<String> formAll(String name) {
        return request.formAll(name);
    }

    public Map<String, List<String>> forms() {
        return request.forms();
    }

    public String header(String name) {
        return request.header(name);
    }

    public String cookie(String name) {
        return request.cookie(name);
    }

    public Session session() {
        return request.session();
    }

    public Session session(boolean create) {
        return request.session(create);
    }

    public List<Part> parts() {
        return request.parts();
    }

    public Part part(String name) {
        return request.part(name);
    }

    public String field(String name) {
        return request.field(name);
    }

    public String bodyText() {
        return cuerpo == null ? request.bodyText() : new String(cuerpo, StandardCharsets.UTF_8);
    }

    public byte[] bodyBytes() {
        return cuerpo == null ? request.bodyBytes() : cuerpo;
    }

    void cuerpo(byte[] leido) {
        cuerpo = leido;
    }

    public Object json() {
        try {
            return Json.read(bodyText());
        } catch (IllegalArgumentException malFormado) {
            throw new HttpException(400, "el cuerpo no es JSON: " + malFormado.getMessage(), malFormado);
        }
    }

    public <T> T body(Class<T> type) {
        Object arbol = json();
        try {
            return Json.bind(arbol, type);
        } catch (IllegalArgumentException | DateTimeException noEncaja) {
            throw new HttpException(400, "el cuerpo no encaja con lo que espera la ruta", noEncaja);
        }
    }

    public Principal principal() {
        return principal;
    }

    public void principal(Principal value) {
        principal = value;
    }

    public boolean authenticated() {
        return principal != null;
    }

    public String t(String clave, Object... argumentos) {
        return messages == null ? clave : messages.get(idioma(), clave, argumentos);
    }

    public Trace trace() {
        return Trace.actual();
    }

    public String idioma() {
        if (idioma == null) {
            idioma = messages == null ? "" : messages.negociar(header("Accept-Language"));
        }
        return idioma;
    }

    public Context idioma(String value) {
        idioma = value;
        return this;
    }

    void messages(Messages value) {
        messages = value;
    }

    public Object attribute(String name) {
        return attributes == null ? null : attributes.get(name);
    }

    public Context attribute(String name, Object value) {
        if (attributes == null) {
            attributes = new HashMap<>(4);
        }
        attributes.put(name, value);
        return this;
    }
}
