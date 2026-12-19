#include "cero/cripto.hpp"

#include <bit>
#include <charconv>
#include <vector>
#include <cstddef>

namespace cero {

namespace {

constexpr std::array<std::uint32_t, 64> K = {
    0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
    0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
    0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
    0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
    0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
    0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
    0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
    0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2};

void bloque(std::array<std::uint32_t, 8>& h, const std::uint8_t* p) {
    using std::rotr;
    std::array<std::uint32_t, 64> w{};
    for (int i = 0; i < 16; ++i)
        w[i] = std::uint32_t(p[4 * i]) << 24 | std::uint32_t(p[4 * i + 1]) << 16 |
               std::uint32_t(p[4 * i + 2]) << 8 | p[4 * i + 3];
    for (int i = 16; i < 64; ++i) {
        const auto s0 = rotr(w[i - 15], 7) ^ rotr(w[i - 15], 18) ^ (w[i - 15] >> 3);
        const auto s1 = rotr(w[i - 2], 17) ^ rotr(w[i - 2], 19) ^ (w[i - 2] >> 10);
        w[i] = w[i - 16] + s0 + w[i - 7] + s1;
    }
    auto [a, b, c, d, e, f, g, hh] = h;
    for (int i = 0; i < 64; ++i) {
        const auto t1 = hh + (rotr(e, 6) ^ rotr(e, 11) ^ rotr(e, 25)) + ((e & f) ^ (~e & g)) + K[i] + w[i];
        const auto t2 = (rotr(a, 2) ^ rotr(a, 13) ^ rotr(a, 22)) + ((a & b) ^ (a & c) ^ (b & c));
        hh = g; g = f; f = e; e = d + t1; d = c; c = b; b = a; a = t1 + t2;
    }
    h[0] += a; h[1] += b; h[2] += c; h[3] += d; h[4] += e; h[5] += f; h[6] += g; h[7] += hh;
}

}

Resumen sha256(std::string_view datos) {
    std::array<std::uint32_t, 8> h = {0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a,
                                      0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19};
    const auto* p = reinterpret_cast<const std::uint8_t*>(datos.data());
    const std::size_t n = datos.size();
    std::size_t i = 0;
    for (; i + 64 <= n; i += 64) bloque(h, p + i);
    std::array<std::uint8_t, 128> cola{};
    const std::size_t resto = n - i;
    for (std::size_t j = 0; j < resto; ++j) cola[j] = p[i + j];
    cola[resto] = 0x80;
    const std::size_t largo = resto + 9 <= 64 ? 64 : 128;
    const std::uint64_t bits = std::uint64_t(n) * 8;
    for (int j = 0; j < 8; ++j) cola[largo - 1 - j] = std::uint8_t(bits >> (8 * j));
    for (std::size_t j = 0; j < largo; j += 64) bloque(h, cola.data() + j);
    Resumen r{};
    for (int j = 0; j < 8; ++j)
        for (int k = 0; k < 4; ++k) r[4 * j + k] = std::uint8_t(h[j] >> (24 - 8 * k));
    return r;
}

Resumen hmac_sha256(std::string_view clave, std::string_view datos) {
    std::string k(64, '\0');
    if (clave.size() > 64) {
        const auto r = sha256(clave);
        for (std::size_t i = 0; i < r.size(); ++i) k[i] = char(r[i]);
    } else {
        for (std::size_t i = 0; i < clave.size(); ++i) k[i] = clave[i];
    }
    std::string dentro(64, '\0'), fuera(64, '\0');
    for (std::size_t i = 0; i < 64; ++i) {
        dentro[i] = char(k[i] ^ 0x36);
        fuera[i] = char(k[i] ^ 0x5c);
    }
    dentro.append(datos);
    const auto r = sha256(dentro);
    fuera.append(reinterpret_cast<const char*>(r.data()), r.size());
    return sha256(fuera);
}

std::string hex(const Resumen& r) {
    constexpr std::string_view digitos = "0123456789abcdef";
    std::string s;
    s.reserve(64);
    for (const auto b : r) {
        s += digitos[b >> 4];
        s += digitos[b & 15];
    }
    return s;
}

bool iguales_en_tiempo_constante(std::string_view a, std::string_view b) {
    unsigned diferencia = a.size() != b.size();
    for (std::size_t i = 0; i < a.size(); ++i) diferencia |= unsigned(a[i]) ^ unsigned(i < b.size() ? b[i] : 0);
    return diferencia == 0;
}

std::optional<std::string> de_hex(std::string_view texto) {
    if (texto.size() % 2) return std::nullopt;
    const auto valor = [](char c) -> int {
        if (c >= '0' && c <= '9') return c - '0';
        if (c >= 'a' && c <= 'f') return c - 'a' + 10;
        if (c >= 'A' && c <= 'F') return c - 'A' + 10;
        return -1;
    };
    std::string bytes;
    for (std::size_t i = 0; i < texto.size(); i += 2) {
        const int alto = valor(texto[i]), bajo = valor(texto[i + 1]);
        if (alto < 0 || bajo < 0) return std::nullopt;
        bytes += char(alto << 4 | bajo);
    }
    return bytes;
}

Firma verificar_firma(std::string_view cabecera, std::string_view secreto, std::string_view cuerpo,
                      std::int64_t ahora, std::int64_t tolerancia, Resumen* firmado) {
    std::optional<std::int64_t> t;
    std::vector<std::string_view> firmas;
    while (!cabecera.empty()) {
        const auto coma = cabecera.find(',');
        auto parte = cabecera.substr(0, coma);
        cabecera = coma == std::string_view::npos ? std::string_view{} : cabecera.substr(coma + 1);
        while (!parte.empty() && (parte.front() == ' ' || parte.front() == '\t')) parte.remove_prefix(1);
        while (!parte.empty() && (parte.back() == ' ' || parte.back() == '\t')) parte.remove_suffix(1);
        const auto igual = parte.find('=');
        if (igual == std::string_view::npos) continue;
        const auto nombre = parte.substr(0, igual), valor = parte.substr(igual + 1);
        if (nombre == "t") {
            if (t || valor.empty() || valor.size() > 18) return Firma::ilegible;
            for (const char c : valor)
                if (c < '0' || c > '9') return Firma::ilegible;
            std::int64_t n = 0;
            std::from_chars(valor.data(), valor.data() + valor.size(), n);
            t = n;
        } else if (nombre == "v1") {
            firmas.push_back(valor);
        }
    }
    if (!t || firmas.empty()) return Firma::ilegible;
    const auto esperada = hmac_sha256(secreto, std::to_string(*t) + "." + std::string(cuerpo));
    if (firmado) *firmado = esperada;
    const std::string_view crudo(reinterpret_cast<const char*>(esperada.data()), esperada.size());
    bool alguna = false;
    for (const auto f : firmas) {
        const auto bytes = de_hex(f);
        if (bytes && iguales_en_tiempo_constante(*bytes, crudo)) alguna = true;
    }
    const auto desvio = ahora > *t ? ahora - *t : *t - ahora;
    return alguna && desvio <= tolerancia ? Firma::valida : Firma::mala;
}

}
