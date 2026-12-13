#pragma once

#include <sys/socket.h>

#include <chrono>
#include <cstddef>
#include <string_view>

#include "cero/peticion.hpp"

namespace cero {

struct Plazos {
    std::chrono::milliseconds sin_avance{30'000};
    std::chrono::milliseconds escritura{60'000};
    std::chrono::milliseconds inactividad{120'000};
    std::chrono::milliseconds apagado{10'000};

    bool validos() const {
        return sin_avance.count() > 0 && escritura.count() > 0 && inactividad.count() > 0 &&
               apagado.count() > 0;
    }
};

struct Limites {
    std::size_t en_vuelo = 32 * 1024 * 1024;
    std::size_t cuerpo = kMaxCuerpo;
    std::size_t conexiones = 10'000;

    bool validos() const { return en_vuelo > 0 && cuerpo > 0 && conexiones > 0; }
};

int enlazar(int descriptor, const sockaddr* direccion, socklen_t largo);
void sin_sigpipe(int descriptor);
void plazo_de_lectura(int descriptor, std::chrono::milliseconds plazo);
bool mandar_todo(int descriptor, std::string_view datos, const Plazos& plazos);

}
