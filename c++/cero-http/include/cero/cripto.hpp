#pragma once

#include <array>
#include <cstdint>
#include <optional>
#include <string>
#include <string_view>

namespace cero {

using Resumen = std::array<std::uint8_t, 32>;

Resumen sha256(std::string_view datos);
Resumen hmac_sha256(std::string_view clave, std::string_view datos);
std::string hex(const Resumen& r);
bool iguales_en_tiempo_constante(std::string_view a, std::string_view b);
std::optional<std::string> de_hex(std::string_view texto);

enum class Firma { valida, ilegible, mala };

Firma verificar_firma(std::string_view cabecera, std::string_view secreto, std::string_view cuerpo,
                      std::int64_t ahora, std::int64_t tolerancia, Resumen* firmado = nullptr);

}
