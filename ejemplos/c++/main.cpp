#include "cero/servidor.hpp"

using namespace cero;

int main() {
    return Servidor{}
        .get("/", [](const Contexto&) { return Objeto{{"hola", "mundo"}}; })
        .get("/saludo/{nombre}",
             [](const Contexto& c) { return Objeto{{"saludo", "hola, " + c.variable("nombre")}}; })
        .post("/eco", [](const Contexto& c) { return c.cuerpo_json(); })
        .escuchar();
}
