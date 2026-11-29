#pragma once

#include <string>
#include <string_view>
#include <utility>
#include <vector>

#include "cero/json.hpp"

namespace cero {

using Pares = std::vector<std::pair<std::string, std::string>>;

struct Respuesta {
    unsigned estado = 200;
    std::string tipo = "text/plain; charset=utf-8";
    std::string cuerpo;
    Pares extra;

    static Respuesta texto(std::string_view cuerpo);
    static Respuesta json(const Json& valor, unsigned estado = 200);
    static Respuesta descarga(std::string cuerpo, std::string_view nombre, std::string_view tipo);
    static Respuesta nada();
    static Respuesta redirigir(std::string_view a);
    static Respuesta html(std::string_view cuerpo);
    static Respuesta codigo(unsigned estado, std::string_view cuerpo = {});

    Respuesta&& cabecera(std::string_view nombre, std::string_view valor) &&;
};

std::string_view razon(unsigned estado);

}
