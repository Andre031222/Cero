#include <atomic>
#include <charconv>
#include <cmath>
#include <stdexcept>
#include <thread>
#include <chrono>
#include <optional>
#include <string>
#include <string_view>
#include <system_error>

#include "cero/servidor.hpp"

using namespace std;
using namespace cero;

namespace {

atomic<long long> avisos{0};
atomic<long long> cobros{0};

void esperar(const Json& cuerpo) {
    if (const auto* e = cuerpo.get("espera")) this_thread::sleep_for(chrono::milliseconds{e->entero().value_or(0)});
}

bool verdadero(const Json& cuerpo, string_view campo) {
    const auto* v = cuerpo.get(campo);
    return v && v->booleano().value_or(false);
}

Json avisar(const Contexto& c) {
    const auto cuerpo = c.cuerpo_json();
    esperar(cuerpo);
    if (const auto* t = cuerpo.get("tipo"); t && t->cadena() == "falla") throw runtime_error("el aviso pidió fallar");
    ++avisos;
    const auto* id = cuerpo.get("id");
    return Objeto{{"id", id ? *id : Json{}}};
}

Json cobrar(const Contexto& c) {
    const auto cuerpo = c.cuerpo_json();
    const auto cobro = ++cobros;
    esperar(cuerpo);
    if (verdadero(cuerpo, "falla")) throw runtime_error("el cobro pidió fallar");
    const auto* monto = cuerpo.get("monto");
    if (verdadero(cuerpo, "irrepresentable")) return Objeto{{"monto", NAN}};
    Objeto hecho{{"cobro", cobro}, {"monto", monto ? *monto : Json{}}};
    if (const auto* n = cuerpo.get("relleno")) hecho["relleno"] = string(n->entero().value_or(0), 'a');
    return hecho;
}

Respuesta abrir_en_protegido(const Contexto& c, const Accion& sigue) {
    if (c.peticion.camino() == "/pagos/protegido") c.abrir_sesion();
    return sigue(c);
}

}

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
        .post("/cabecera", [](const Contexto& c) { return Respuesta::texto("ok").cabecera("X-Valor", c.peticion.cuerpo); })
        .get("/grande", [](const Contexto&) { return string(1 << 20, 'x'); })
        .get("/descarga", [](const Contexto&) { return string(32 << 20, 'x'); })
        .aviso("/pagos/aviso", "cero-conformidad-pagos-no-es-un-secreto", avisar)
        .post("/pagos/cobro", cobrar)
        .post("/pagos/protegido", cobrar)
        .get("/pagos/cuenta", [](const Contexto&) {
            return Json{Objeto{{"avisos", avisos.load()}, {"cobros", cobros.load()}}};
        })
        .usar(abrir_en_protegido)
        .csrf({"/eco", "/cabecera", "/pagos/cobro"})
        .idempotente()
        .plazos(plazos)
        .escuchar(puerto);
}
