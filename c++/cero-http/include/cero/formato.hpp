#pragma once

#include <algorithm>
#include <cctype>
#include <cstdio>
#include <format>
#include <string>
#include <string_view>
#include <utility>

namespace cero {

template <class... Datos>
std::string formato(std::format_string<Datos...> plantilla, Datos&&... datos) {
    return std::format(plantilla, std::forward<Datos>(datos)...);
}

template <class... Datos>
void linea(std::format_string<Datos...> plantilla, Datos&&... datos) {
    const auto s = formato(plantilla, std::forward<Datos>(datos)...);
    std::fwrite(s.data(), 1, s.size(), stdout);
    std::fputc('\n', stdout);
}

template <class... Datos>
void aviso(std::format_string<Datos...> plantilla, Datos&&... datos) {
    const auto s = formato(plantilla, std::forward<Datos>(datos)...);
    std::fwrite(s.data(), 1, s.size(), stderr);
    std::fputc('\n', stderr);
}

inline bool es_nombre_de_campo(std::string_view s) {
    return !s.empty() && std::ranges::all_of(s, [](unsigned char c) {
        return std::isalnum(c) != 0 || std::string_view{"!#$%&'*+-.^_`|~"}.contains(static_cast<char>(c));
    });
}

inline bool es_valor_de_campo(std::string_view s) {
    return std::ranges::none_of(s, [](unsigned char c) { return (c < 0x20 && c != '\t') || c == 0x7f; });
}

inline std::string minuscula(std::string_view s) {
    std::string r{s};
    std::ranges::transform(r, r.begin(), [](unsigned char c) { return std::tolower(c); });
    return r;
}

inline bool contiene_token(std::string_view lista, std::string_view token) {
    while (!lista.empty()) {
        const auto coma = lista.find(',');
        auto pieza = lista.substr(0, coma);
        const auto desde = pieza.find_first_not_of(" \t");
        pieza = desde == std::string_view::npos ? std::string_view{} : pieza.substr(desde);
        pieza = pieza.substr(0, pieza.find_last_not_of(" \t") + 1);
        if (minuscula(pieza) == token) return true;
        if (coma == std::string_view::npos) break;
        lista.remove_prefix(coma + 1);
    }
    return false;
}

}
