#include "cero/pagos.hpp"

#include <algorithm>
#include <cctype>
#include <utility>

#include "cero/cripto.hpp"
#include "cero/formato.hpp"
#include "cero/sesion.hpp"

using namespace std;

namespace cero {
namespace {

constexpr auto kPurga = chrono::seconds{5};

size_t peso(const Respuesta& r) {
    size_t n = r.cuerpo.size() + r.tipo.size();
    for (const auto& [nombre, valor] : r.extra) n += nombre.size() + valor.size();
    return n;
}

}

Reserva ClavesEnMemoria::reservar(const string& clave, const string& huella) {
    const lock_guard tomado{candado_};
    const auto ahora = chrono::steady_clock::now();
    purgar(ahora);
    if (const auto i = entradas_.find(clave); i != entradas_.end()) {
        const auto& e = i->second;
        if (!e.vence || *e.vence > ahora) return Anterior{e.huella, !e.vence, e.respuesta};
        quitar(i);
    }
    const auto octetos = kMaxGuardada + clave.size() + huella.size();
    if (entradas_.size() >= max_entradas_ || usados_ + octetos > max_octetos_) return Lleno{};
    auto ficha = to_string(++fichas_);
    entradas_.emplace(clave, Entrada{huella, ficha, nullopt, nullopt, octetos});
    usados_ += octetos;
    return Nueva{std::move(ficha)};
}

void ClavesEnMemoria::cerrar(const string& clave, const string& ficha, optional<Respuesta> respuesta) {
    const lock_guard tomado{candado_};
    const auto i = propia(clave, ficha);
    if (i == entradas_.end()) return;
    auto& e = i->second;
    usados_ -= e.octetos;
    e.octetos = clave.size() + e.huella.size() + (respuesta ? peso(*respuesta) : 0);
    usados_ += e.octetos;
    e.respuesta = std::move(respuesta);
    e.vence = chrono::steady_clock::now() + retencion_;
}

void ClavesEnMemoria::soltar(const string& clave, const string& ficha) {
    const lock_guard tomado{candado_};
    if (const auto i = propia(clave, ficha); i != entradas_.end()) quitar(i);
}

PorNombre<ClavesEnMemoria::Entrada>::iterator ClavesEnMemoria::propia(const string& clave, const string& ficha) {
    const auto i = entradas_.find(clave);
    return i != entradas_.end() && !i->second.vence && i->second.ficha == ficha ? i : entradas_.end();
}

void ClavesEnMemoria::purgar(chrono::steady_clock::time_point ahora) {
    if (ahora - purgado_ < kPurga) return;
    purgado_ = ahora;
    for (auto i = entradas_.begin(); i != entradas_.end();) {
        const auto sigue = next(i);
        if (i->second.vence && *i->second.vence <= ahora) quitar(i);
        i = sigue;
    }
}

void ClavesEnMemoria::quitar(PorNombre<Entrada>::iterator i) {
    usados_ -= i->second.octetos;
    entradas_.erase(i);
}

Vistos::Estado Vistos::reservar(const string& huella) {
    const lock_guard tomado{candado_};
    const auto ahora = chrono::steady_clock::now();
    if (ahora - purgado_ >= kPurga) {
        purgado_ = ahora;
        erase_if(marcas_, [ahora](const auto& m) { return m.second && *m.second <= ahora; });
    }
    const auto [i, nueva] = marcas_.try_emplace(huella, nullopt);
    if (nueva) return Estado::nuevo;
    if (!i->second) return Estado::en_curso;
    if (*i->second > ahora) return Estado::visto;
    i->second = nullopt;
    return Estado::nuevo;
}

void Vistos::cerrar(const string& huella, optional<chrono::seconds> visto) {
    const lock_guard tomado{candado_};
    const auto i = marcas_.find(huella);
    if (i == marcas_.end() || i->second) return;
    if (visto) {
        i->second = chrono::steady_clock::now() + *visto;
    } else {
        marcas_.erase(i);
    }
}

optional<string> clave_idempotente(string_view cabecera) {
    if (cabecera.size() >= 2 && cabecera.front() == '"' && cabecera.back() == '"') {
        cabecera = cabecera.substr(1, cabecera.size() - 2);
    }
    constexpr string_view otros = "-_.:";
    const auto valida = [otros](char c) {
        return isalnum(static_cast<unsigned char>(c)) != 0 || otros.contains(c);
    };
    if (cabecera.empty() || cabecera.size() > 255 || !ranges::all_of(cabecera, valida)) return nullopt;
    return string{cabecera};
}

string huella_de(const Peticion& p) {
    const string_view destino{p.destino};
    const auto interrogante = min(destino.find('?'), destino.size());
    return hex(sha256(p.metodo + "\n" + string{destino.substr(0, interrogante)} + "\n" +
                      string{destino.substr(interrogante)} + "\n" + hex(sha256(p.cuerpo))));
}

string identidad_de(const Peticion& p, string_view clave) {
    const auto autorizacion = p.cabecera("authorization").value_or("");
    const auto sesion = id_de_cookie(p.cabecera("cookie")).value_or("");
    return hex(sha256(hex(sha256(autorizacion)) + "\n" + hex(sha256(sesion)) + "\n" + string{clave}));
}

optional<Respuesta> para_guardar(const Respuesta& r) {
    if (r.cuerpo.size() > kMaxGuardada) return nullopt;
    auto copia = r;
    erase_if(copia.extra, [](const auto& c) { return minuscula(c.first) == "set-cookie"; });
    return copia;
}

}
