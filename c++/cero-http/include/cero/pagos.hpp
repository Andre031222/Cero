#pragma once

#include <chrono>
#include <cstddef>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <variant>

#include "cero/peticion.hpp"
#include "cero/respuesta.hpp"
#include "cero/tipos.hpp"

namespace cero {

inline constexpr std::size_t kMaxGuardada = 1 << 20;

struct Firmado {
    std::string cabecera = "Firma";
    std::chrono::seconds tolerancia{300};
    std::size_t tope = 1 << 20;
};

struct Anterior {
    std::string huella;
    bool en_curso = false;
    std::optional<Respuesta> respuesta;
};

struct Nueva {
    std::string ficha;
};

struct Lleno {};

using Reserva = std::variant<Nueva, Lleno, Anterior>;

class Claves {
public:
    virtual ~Claves() = default;
    virtual Reserva reservar(const std::string& clave, const std::string& huella) = 0;
    virtual void cerrar(const std::string& clave, const std::string& ficha, std::optional<Respuesta> respuesta) = 0;
    virtual void soltar(const std::string& clave, const std::string& ficha) = 0;
    virtual std::optional<std::chrono::milliseconds> arriendo() const { return std::nullopt; }
    virtual void renovar(const std::string&, const std::string&) {}
};

class ClavesEnMemoria final : public Claves {
public:
    explicit ClavesEnMemoria(std::size_t entradas = 100'000, std::size_t octetos = std::size_t{256} << 20,
                             std::chrono::seconds retencion = std::chrono::hours{24})
        : max_entradas_(entradas), max_octetos_(octetos), retencion_(retencion) {}

    Reserva reservar(const std::string& clave, const std::string& huella) override;
    void cerrar(const std::string& clave, const std::string& ficha, std::optional<Respuesta> respuesta) override;
    void soltar(const std::string& clave, const std::string& ficha) override;

private:
    struct Entrada {
        std::string huella;
        std::string ficha;
        std::optional<Respuesta> respuesta;
        std::optional<std::chrono::steady_clock::time_point> vence;
        std::size_t octetos;
    };

    void purgar(std::chrono::steady_clock::time_point ahora);
    void quitar(PorNombre<Entrada>::iterator i);
    PorNombre<Entrada>::iterator propia(const std::string& clave, const std::string& ficha);

    std::mutex candado_;
    PorNombre<Entrada> entradas_;
    std::size_t usados_ = 0;
    std::size_t max_entradas_;
    std::size_t max_octetos_;
    std::chrono::seconds retencion_;
    std::uint64_t fichas_ = 0;
    std::chrono::steady_clock::time_point purgado_{};
};

class Vistos {
public:
    enum class Estado { nuevo, en_curso, visto };

    Estado reservar(const std::string& huella);
    void cerrar(const std::string& huella, std::optional<std::chrono::seconds> visto);

private:
    std::mutex candado_;
    PorNombre<std::optional<std::chrono::steady_clock::time_point>> marcas_;
    std::chrono::steady_clock::time_point purgado_{};
};

std::optional<std::string> clave_idempotente(std::string_view cabecera);
std::string huella_de(const Peticion& p);
std::string identidad_de(const Peticion& p, std::string_view clave);
std::optional<Respuesta> para_guardar(const Respuesta& r);

}
