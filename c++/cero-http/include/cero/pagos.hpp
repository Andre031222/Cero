#pragma once

#include <chrono>
#include <cstddef>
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

struct Lleno {};

using Reserva = std::variant<std::monostate, Lleno, Anterior>;

class Claves {
public:
    virtual ~Claves() = default;
    virtual Reserva reservar(const std::string& clave, const std::string& huella,
                             std::chrono::milliseconds en_curso) = 0;
    virtual void cerrar(const std::string& clave, std::optional<Respuesta> respuesta) = 0;
    virtual void soltar(const std::string& clave) = 0;
};

class ClavesEnMemoria final : public Claves {
public:
    explicit ClavesEnMemoria(std::size_t entradas = 100'000, std::size_t octetos = std::size_t{512} << 20,
                             std::chrono::seconds retencion = std::chrono::hours{24})
        : max_entradas_(entradas), max_octetos_(octetos), retencion_(retencion) {}

    Reserva reservar(const std::string& clave, const std::string& huella,
                     std::chrono::milliseconds en_curso) override;
    void cerrar(const std::string& clave, std::optional<Respuesta> respuesta) override;
    void soltar(const std::string& clave) override;

private:
    struct Entrada {
        std::string huella;
        bool en_curso;
        std::optional<Respuesta> respuesta;
        std::chrono::steady_clock::time_point vence;
        std::size_t octetos;
    };

    void purgar(std::chrono::steady_clock::time_point ahora);
    void quitar(PorNombre<Entrada>::iterator i);

    std::mutex candado_;
    PorNombre<Entrada> entradas_;
    std::size_t usados_ = 0;
    std::size_t max_entradas_;
    std::size_t max_octetos_;
    std::chrono::seconds retencion_;
    std::chrono::steady_clock::time_point purgado_{};
};

class Vistos {
public:
    enum class Estado { nuevo, en_curso, visto };

    Estado reservar(const std::string& huella, std::chrono::seconds vida);
    void cerrar(const std::string& huella, bool visto);

private:
    struct Marca {
        bool visto;
        std::chrono::steady_clock::time_point vence;
    };

    std::mutex candado_;
    PorNombre<Marca> marcas_;
    std::chrono::steady_clock::time_point purgado_{};
};

std::optional<std::string> clave_idempotente(std::string_view cabecera);
std::string huella_de(const Peticion& p);
std::string identidad_de(const Peticion& p, std::string_view clave);
std::optional<Respuesta> para_guardar(const Respuesta& r);

}
