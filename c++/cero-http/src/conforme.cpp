#include <charconv>
#include <chrono>
#include <optional>
#include <string>
#include <string_view>
#include <system_error>

#include "cero/servidor.hpp"

using namespace std;
using namespace cero;

int main(int argc, char** argv) {
    optional<unsigned short> puerto;
    if (argc > 1) {
        const string_view arg{argv[1]};
        if (from_chars(arg.data(), arg.data() + arg.size(), puerto.emplace()).ec != errc{}) return 2;
    }
    Plazos plazos;
    if (argc > 2) {
        const string_view arg{argv[2]};
        long long ms = 0;
        if (from_chars(arg.data(), arg.data() + arg.size(), ms).ec != errc{}) return 2;
        const chrono::milliseconds plazo{ms};
        plazos = {plazo, plazo, 2 * plazo};
    }

    const auto eco = [](const Contexto& c) { return c.peticion.cuerpo; };
    return Servidor{}
        .get("/", [](const Contexto&) { return "cero, conforme\n"; })
        .get("/eco", eco)
        .post("/eco", eco)
        .get("/grande", [](const Contexto&) { return string(1 << 20, 'x'); })
        .get("/descarga", [](const Contexto&) { return string(32 << 20, 'x'); })
        .plazos(plazos)
        .escuchar(puerto);
}
