package cero.http;

import java.io.ByteArrayInputStream;
import java.io.IOException;
import java.io.InputStream;
import java.nio.charset.StandardCharsets;

final class RequestReader {

    private static final InputStream EMPTY = new ByteArrayInputStream(new byte[0]);
    private static final HttpMethod[] METODOS = HttpMethod.values();
    private static final String[] PROTOCOLOS = { "HTTP/1.1", "HTTP/1.0" };

    private final ByteReader reader;
    private final ServerContext context;
    private final ServerOptions options;

    RequestReader(ByteReader reader, ServerContext context) {
        this.reader = reader;
        this.context = context;
        this.options = context.options();
    }

    IncomingRequest read(String remoteAddress) throws IOException {
        if (!reader.esperar()) {
            return null;
        }
        int max = options.maxRequestLineBytes();
        boolean leida = reader.leerLinea(max);
        while (leida && reader.largo() == 0) {
            leida = reader.leerLinea(max);
        }
        if (!leida) {
            return null;
        }

        byte[] linea = reader.linea();
        int inicio = reader.inicio();
        int fin = inicio + reader.largo();
        int firstSpace = posicion(linea, inicio, fin, ' ');
        int secondSpace = firstSpace < 0 ? -1 : posicion(linea, firstSpace + 1, fin, ' ');
        if (firstSpace <= inicio || secondSpace < 0) {
            throw new HttpException(400, "línea de petición inválida");
        }

        HttpMethod method = metodo(linea, inicio, firstSpace);
        String target = new String(linea, firstSpace + 1, secondSpace - firstSpace - 1, StandardCharsets.ISO_8859_1);
        String protocol = protocolo(linea, secondSpace + 1, fin);

        Headers headers;
        String origen;

        if (target.equals("*")) {
            if (method != HttpMethod.OPTIONS) {
                throw new HttpException(400, "el destino * solo vale para OPTIONS");
            }
            headers = readHeaders();
            origen = "*";
        } else if (esAbsoluta(target)) {
            int barra = target.indexOf('/', target.indexOf("//") + 2);
            String autoridad = barra < 0
                    ? target.substring(target.indexOf("//") + 2)
                    : target.substring(target.indexOf("//") + 2, barra);
            origen = barra < 0 ? "/" : target.substring(barra);
            headers = readHeaders();
            headers.set("Host", autoridad);
        } else if (target.isEmpty() || target.charAt(0) != '/') {
            throw new HttpException(400, "destino inválido: " + target);
        } else {
            origen = target;
            headers = readHeaders();
        }

        int mark = origen.indexOf('?');
        String path = mark < 0 ? origen : origen.substring(0, mark);
        String rawQuery = mark < 0 ? null : origen.substring(mark + 1);

        requireHost(headers, protocol);
        InputStream body = openBody(method, headers);

        return new IncomingRequest(method, path.equals("*") ? "*" : Url.decodePath(path),
                rawQuery, protocol, headers, body, remoteAddress, context);
    }

    private void requireHost(Headers headers, String protocol) {
        if (!options.requireHost()) {
            return;
        }
        int count = headers.count("Host");
        if (protocol.equals("HTTP/1.1") && count != 1) {
            throw new HttpException(400, count == 0 ? "falta la cabecera Host" : "cabecera Host duplicada");
        }
        if (count > 1) {
            throw new HttpException(400, "cabecera Host duplicada");
        }
    }

    private Headers readHeaders() throws IOException {
        var headers = new Headers();
        int budget = options.maxHeaderBytes();

        while (true) {
            if (!reader.leerLinea(Math.min(budget, options.maxHeaderBytes()))) {
                throw new HttpException(400, "cabeceras incompletas");
            }
            byte[] linea = reader.linea();
            int inicio = reader.inicio();
            int largo = reader.largo();
            if (largo == 0) {
                return headers;
            }
            budget -= largo + 2;
            if (budget <= 0) {
                throw new HttpException(431, "cabeceras demasiado grandes");
            }
            if (headers.size() >= options.maxHeaderCount()) {
                throw new HttpException(431, "demasiadas cabeceras");
            }
            if (linea[inicio] == ' ' || linea[inicio] == '\t') {
                throw new HttpException(400, "cabecera plegada no permitida");
            }

            int fin = inicio + largo;
            int colon = posicion(linea, inicio, fin, ':') - inicio;
            if (colon <= 0) {
                throw new HttpException(400, "cabecera inválida");
            }
            String name = canonico(linea, inicio, colon);
            if (name == null) {
                name = new String(linea, inicio, colon, StandardCharsets.ISO_8859_1);
                if (!isToken(name)) {
                    throw new HttpException(400, "nombre de cabecera inválido: " + name);
                }
            }
            int desde = inicio + colon + 1;
            while (desde < fin && (linea[desde] == ' ' || linea[desde] == '\t')) {
                desde++;
            }
            while (fin > desde && (linea[fin - 1] == ' ' || linea[fin - 1] == '\t')) {
                fin--;
            }
            if (tieneControl(linea, desde, fin)) {
                throw new HttpException(400, "valor de cabecera con caracteres de control: " + name);
            }
            headers.add(name, new String(linea, desde, fin - desde, StandardCharsets.ISO_8859_1));
        }
    }

    private static HttpMethod metodo(byte[] linea, int desde, int hasta) {
        for (HttpMethod candidato : METODOS) {
            String nombre = candidato.name();
            if (nombre.length() == hasta - desde && iguales(linea, desde, nombre, false)) {
                return candidato;
            }
        }
        throw new HttpException(501, "método no soportado: "
                + new String(linea, desde, hasta - desde, StandardCharsets.ISO_8859_1));
    }

    private static String protocolo(byte[] linea, int desde, int hasta) {
        for (String conocido : PROTOCOLOS) {
            if (conocido.length() == hasta - desde && iguales(linea, desde, conocido, false)) {
                return conocido;
            }
        }
        throw new HttpException(505, "versión no soportada: "
                + new String(linea, desde, hasta - desde, StandardCharsets.ISO_8859_1));
    }

    private static int posicion(byte[] linea, int desde, int hasta, char buscado) {
        for (int i = desde; i < hasta; i++) {
            if (linea[i] == buscado) {
                return i;
            }
        }
        return -1;
    }

    private static boolean iguales(byte[] linea, int desde, String texto, boolean sinMayusculas) {
        for (int i = 0; i < texto.length(); i++) {
            int byteLeido = linea[desde + i] & 0xFF;
            int esperado = texto.charAt(i);
            if (sinMayusculas ? minuscula(byteLeido) != minuscula(esperado) : byteLeido != esperado) {
                return false;
            }
        }
        return true;
    }

    private static int minuscula(int c) {
        return c >= 'A' && c <= 'Z' ? c + 32 : c;
    }

    private static boolean esAbsoluta(String target) {
        return target.regionMatches(true, 0, "http://", 0, 7)
                || target.regionMatches(true, 0, "https://", 0, 8);
    }

    private static boolean chunkedAlFinal(Headers headers) {
        if (!headers.has("Transfer-Encoding")) {
            return false;
        }
        String declarado = null;
        for (String valor : headers.all("Transfer-Encoding")) {
            declarado = declarado == null ? valor : declarado + "," + valor;
        }
        if (declarado == null) {
            return false;
        }
        String[] codificaciones = declarado.split(",");
        String ultima = codificaciones[codificaciones.length - 1].trim();
        if (!ultima.equalsIgnoreCase("chunked")) {
            throw new HttpException(400, "chunked debe ser la última codificación de transferencia");
        }
        for (int i = 0; i < codificaciones.length - 1; i++) {
            if (codificaciones[i].trim().equalsIgnoreCase("chunked")) {
                throw new HttpException(400, "chunked declarado dos veces");
            }
        }
        return true;
    }

    private InputStream openBody(HttpMethod method, Headers headers) {
        boolean chunked = chunkedAlFinal(headers);
        boolean sized = headers.has("Content-Length");

        if (chunked && sized) {
            throw new HttpException(400, "Content-Length y Transfer-Encoding a la vez");
        }
        if (chunked) {
            return new ChunkedBody(reader, options.maxBodyBytes(), options.maxRequestLineBytes(), options.maxHeaderCount());
        }
        if (!sized) {
            return EMPTY;
        }
        if (headers.count("Content-Length") > 1) {
            throw new HttpException(400, "Content-Length duplicado");
        }

        long length;
        try {
            length = Long.parseLong(headers.get("Content-Length").trim());
        } catch (NumberFormatException cause) {
            throw new HttpException(400, "Content-Length inválido");
        }
        if (length < 0) {
            throw new HttpException(400, "Content-Length negativo");
        }
        if (length > options.maxBodyBytes()) {
            throw new HttpException(413, "cuerpo demasiado grande");
        }
        if (length > 0 && !method.allowsBody()) {
            throw new HttpException(400, "cuerpo no permitido en " + method);
        }
        return length == 0 ? EMPTY : new FixedBody(reader, length);
    }

    private static boolean tieneControl(byte[] linea, int desde, int hasta) {
        for (int i = desde; i < hasta; i++) {
            int c = linea[i] & 0xFF;
            if ((c < 0x20 && c != '\t') || c == 0x7F) {
                return true;
            }
        }
        return false;
    }

    private static boolean isToken(String text) {
        if (text.isEmpty()) {
            return false;
        }
        for (int i = 0; i < text.length(); i++) {
            char c = text.charAt(i);
            if (c <= 0x20 || c >= 0x7F || c == ':' || c == '(' || c == ')' || c == ',' || c == '/'
                    || c == ';' || c == '<' || c == '=' || c == '>' || c == '?' || c == '@'
                    || c == '[' || c == '\\' || c == ']' || c == '{' || c == '}' || c == '"') {
                return false;
            }
        }
        return true;
    }

    private static final String[] CONOCIDAS = {
        "Host", "User-Agent", "Accept", "Accept-Encoding", "Accept-Language", "Connection",
        "Content-Type", "Content-Length", "Cookie", "Referer", "Origin", "Authorization",
        "Cache-Control", "Pragma", "Upgrade-Insecure-Requests", "Sec-Fetch-Site",
        "Sec-Fetch-Mode", "Sec-Fetch-Dest", "Sec-Fetch-User", "X-Forwarded-For",
        "X-Forwarded-Proto", "X-Requested-With", "If-None-Match", "If-Modified-Since",
        "Range", "TE", "Transfer-Encoding", "Expect", "Upgrade",
    };

    private static String canonico(byte[] linea, int desde, int colon) {
        for (String candidata : CONOCIDAS) {
            if (candidata.length() == colon && iguales(linea, desde, candidata, true)) {
                return candidata;
            }
        }
        return null;
    }
}
