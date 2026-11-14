package cero.http;

import java.util.ArrayList;
import java.util.Arrays;
import java.util.List;

public final class Headers {

    private String[] campos;
    private int size;

    public Headers() {
        this(8);
    }

    public Headers(int capacity) {
        campos = new String[2 * Math.max(1, capacity)];
    }

    public int size() {
        return size;
    }

    public boolean isEmpty() {
        return size == 0;
    }

    public String name(int index) {
        return campos[2 * index];
    }

    public String value(int index) {
        return campos[2 * index + 1];
    }

    public Headers add(String name, String value) {
        if (2 * size == campos.length) {
            campos = Arrays.copyOf(campos, 2 * campos.length);
        }
        campos[2 * size] = name;
        campos[2 * size + 1] = value;
        size++;
        return this;
    }

    public Headers set(String name, String value) {
        remove(name);
        return add(name, value);
    }

    public Headers remove(String name) {
        int kept = 0;
        for (int i = 0; i < size; i++) {
            if (!campos[2 * i].equalsIgnoreCase(name)) {
                campos[2 * kept] = campos[2 * i];
                campos[2 * kept + 1] = campos[2 * i + 1];
                kept++;
            }
        }
        Arrays.fill(campos, 2 * kept, 2 * size, null);
        size = kept;
        return this;
    }

    public String get(String name) {
        for (int i = 0; i < size; i++) {
            if (campos[2 * i].equalsIgnoreCase(name)) {
                return campos[2 * i + 1];
            }
        }
        return null;
    }

    public String get(String name, String fallback) {
        String found = get(name);
        return found != null ? found : fallback;
    }

    public List<String> all(String name) {
        List<String> found = new ArrayList<>(2);
        for (int i = 0; i < size; i++) {
            if (campos[2 * i].equalsIgnoreCase(name)) {
                found.add(campos[2 * i + 1]);
            }
        }
        return found;
    }

    int count(String name) {
        int veces = 0;
        for (int i = 0; i < size; i++) {
            if (campos[2 * i].equalsIgnoreCase(name)) {
                veces++;
            }
        }
        return veces;
    }

    public boolean has(String name) {
        return get(name) != null;
    }

    public boolean contains(String name, String token) {
        for (int i = 0; i < size; i++) {
            if (campos[2 * i].equalsIgnoreCase(name) && containsToken(campos[2 * i + 1], token)) {
                return true;
            }
        }
        return false;
    }

    public void clear() {
        Arrays.fill(campos, 0, 2 * size, null);
        size = 0;
    }

    private static boolean containsToken(String value, String token) {
        int from = 0;
        while (from < value.length()) {
            int comma = value.indexOf(',', from);
            int end = comma < 0 ? value.length() : comma;
            int inicio = from;
            while (inicio < end && value.charAt(inicio) <= ' ') {
                inicio++;
            }
            while (end > inicio && value.charAt(end - 1) <= ' ') {
                end--;
            }
            if (end - inicio == token.length() && value.regionMatches(true, inicio, token, 0, end - inicio)) {
                return true;
            }
            if (comma < 0) {
                return false;
            }
            from = comma + 1;
        }
        return false;
    }
}
