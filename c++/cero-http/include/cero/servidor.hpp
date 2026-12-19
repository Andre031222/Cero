#pragma once

#include <charconv>
#include <chrono>
#include <concepts>
#include <cstddef>
#include <functional>
#include <memory>
#include <optional>
#include <stdexcept>
#include <string>
#include <string_view>
#include <system_error>
#include <type_traits>
#include <utility>
#include <vector>

#include "cero/fallo.hpp"
#include "cero/json.hpp"
#include "cero/observabilidad.hpp"
#include "cero/pagos.hpp"
#include "cero/peticion.hpp"
#include "cero/respuesta.hpp"
#include "cero/ruta.hpp"
#include "cero/seguridad.hpp"
#include "cero/sesion.hpp"
#include "cero/socket.hpp"
#include "cero/tipos.hpp"

namespace cero {

class Servidor;

template <class T, class... Otros>
concept UnoDe = (std::same_as<std::remove_cv_t<T>, Otros> || ...);

template <class T>
concept EnteroDeRuta = std::integral<T> && !UnoDe<T, bool, char, signed char, unsigned char,
                                                  wchar_t, char8_t, char16_t, char32_t>;

template <class T>
concept DesdeJson = requires(const Json& j) {
    { T::de_json(j) } -> std::same_as<std::optional<T>>;
};

struct SinEnlace : Fallo {
    using Fallo::Fallo;
};

enum class Desenlace { accion, sin_forma, antes };

class Contexto {
public:
    const Peticion& peticion;

    const std::string& variable(std::string_view nombre) const;
    std::optional<std::string_view> cabecera(std::string_view nombre) const;
    std::optional<std::string> consulta(std::string_view nombre) const;
    std::optional<std::string> campo(std::string_view nombre) const;
    Json cuerpo_json() const;

    template <EnteroDeRuta T>
    T variable_como(std::string_view nombre) const {
        const auto hay = variables_.find(nombre);
        const auto texto = hay == variables_.end() ? std::string_view{} : hay->second;
        const auto fin = texto.data() + texto.size();
        T valor{};
        const auto [resto, error] = std::from_chars(texto.data(), fin, valor);
        if (texto.empty() || error != std::errc{} || resto != fin) {
            throw SinEnlace{400, "la variable " + std::string{nombre} + " no tiene el tipo esperado"};
        }
        return valor;
    }

    template <DesdeJson T>
    T cuerpo_como() const {
        auto valor = T::de_json(cuerpo_json());
        if (!valor) throw Fallo{422, "el cuerpo no tiene la forma esperada"};
        return std::move(*valor);
    }

    const std::optional<Guardada>& sesion() const { return llegada_; }
    std::optional<Guardada> abrir_sesion() const;
    std::optional<std::string> token_csrf() const;

private:
    friend class Servidor;
    Contexto(const Peticion& p, const Captura& v, std::optional<Guardada> llegada, Sesiones& fuente)
        : peticion(p), variables_(v), llegada_(std::move(llegada)), fuente_(fuente) {}

    std::optional<Guardada> final() const { return abierta_ ? abierta_ : llegada_; }

    const Captura& variables_;
    std::optional<Guardada> llegada_;
    mutable std::optional<Guardada> abierta_;
    Sesiones& fuente_;
};

struct SinForma : std::runtime_error {
    SinForma() : std::runtime_error("la acción terminó pero su respuesta no se pudo formar") {}
};

using Accion = std::function<Respuesta(const Contexto&)>;
using Medio = std::function<Respuesta(const Contexto&, const Accion&)>;
using AlFallar = std::function<Respuesta(const Contexto&, const Fallo&)>;

template <class F>
Respuesta en_respuesta(const F& f, const Contexto& c) {
    using Devuelto = std::invoke_result_t<const F&, const Contexto&>;
    if constexpr (std::is_void_v<Devuelto>) {
        f(c);
        return Respuesta::nada();
    } else if constexpr (std::same_as<Devuelto, Respuesta>) {
        return f(c);
    } else if constexpr (std::convertible_to<Devuelto, std::string_view>) {
        return Respuesta::texto(f(c));
    } else {
        auto&& valor = f(c);
        try {
            return Respuesta::json(valor);
        } catch (...) {
            throw SinForma{};
        }
    }
}

class Servidor {
public:
    template <class F>
    Servidor&& get(std::string_view patron, F f) && {
        return std::move(*this).accion("GET", patron, std::move(f));
    }
    template <class F>
    Servidor&& post(std::string_view patron, F f) && {
        return std::move(*this).accion("POST", patron, std::move(f));
    }
    template <class F>
    Servidor&& put(std::string_view patron, F f) && {
        return std::move(*this).accion("PUT", patron, std::move(f));
    }
    template <class F>
    Servidor&& delete_(std::string_view patron, F f) && {
        return std::move(*this).accion("DELETE", patron, std::move(f));
    }
    template <class F>
    Servidor&& patch(std::string_view patron, F f) && {
        return std::move(*this).accion("PATCH", patron, std::move(f));
    }

    template <class F>
    Servidor&& por_defecto(F f) && {
        por_defecto_ = [f = std::move(f)](const Contexto& c) { return en_respuesta(f, c); };
        return std::move(*this);
    }

    template <class F>
    Servidor&& aviso(std::string_view camino, std::string secreto, F f, Firmado firmado = {}) && {
        auto nombre = anotar("POST", camino);
        registrar_aviso(nombre, std::move(secreto), std::move(firmado));
        acciones_.emplace(std::move(nombre),
                          [f = std::move(f)](const Contexto& c) { return en_respuesta(f, c); });
        return std::move(*this);
    }

    Servidor&& idempotente(std::shared_ptr<Claves> claves = std::make_shared<ClavesEnMemoria>()) &&;
    Servidor&& usar(Medio m) &&;
    Servidor&& al_fallar(AlFallar f) &&;
    Servidor&& proteccion(Proteccion p) &&;
    Servidor&& cors(Cors c) &&;
    Servidor&& limitador(unsigned cupo, std::chrono::seconds ventana) &&;
    Servidor&& csrf(Textos exenciones) &&;
    Servidor&& salud(std::shared_ptr<Salud> s) &&;
    Servidor&& sesiones(std::shared_ptr<Sesiones> s) &&;
    Servidor&& sin_registrar(Textos caminos) &&;
    Servidor&& plazos(Plazos p) &&;
    Servidor&& limites(Limites l) &&;
    Servidor&& direccion(std::string d) &&;
    Servidor&& tras_tls() &&;

    Respuesta responder(const Peticion& peticion, std::string_view cliente = "local") const;

    int escuchar(std::optional<unsigned short> puerto = std::nullopt) const;

    const Metricas& metricas() const { return *metricas_; }
    Log& log() const { return *log_; }

private:
    template <class F>
    Servidor&& accion(std::string_view metodo, std::string_view patron, F f) && {
        acciones_.emplace(anotar(metodo, patron),
                          [f = std::move(f)](const Contexto& c) { return en_respuesta(f, c); });
        return std::move(*this);
    }

    struct Aviso {
        std::string secreto;
        Firmado firmado;
        std::shared_ptr<Vistos> vistos;
    };

    std::string anotar(std::string_view metodo, std::string_view patron);
    void registrar_aviso(const std::string& nombre, std::string secreto, Firmado firmado);
    std::size_t tope_de(const Peticion& p, std::size_t general) const;
    Respuesta avisar(const Contexto& ctx, const Aviso& aviso, std::string_view nombre,
                     std::string_view ruta) const;
    Respuesta sin_repetir(const Contexto& ctx, std::string_view nombre, std::string_view ruta) const;
    Respuesta interno(const Json& cuerpo) const;
    Respuesta despachar(const Peticion& p, std::string_view cliente) const;
    void conversar(int cliente, const std::string& desde, Plazos plazos, Limites limites) const;
    Respuesta cadena(std::size_t i, const Contexto& ctx, std::string_view camino,
                     const Resolucion& resolucion) const;
    Respuesta atender_ruta(const Contexto& ctx, std::string_view camino,
                           const Resolucion& resolucion) const;
    Respuesta actuar(const Contexto& ctx, std::string_view nombre, std::string_view ruta,
                     Desenlace* desenlace = nullptr) const;
    Respuesta del_fallo(const Contexto& ctx, std::string_view ruta, const Fallo& fallo) const;
    std::string patron(const Peticion& p, std::string_view camino) const;
    Respuesta rematar(Respuesta r, const Peticion& p, std::string_view camino,
                      std::chrono::steady_clock::time_point empezo,
                      const std::optional<Guardada>& sesion) const;

    Router router_;
    Textos mal_formadas_;
    PorNombre<Accion> acciones_;
    PorNombre<Aviso> avisos_;
    std::shared_ptr<Claves> claves_;
    std::vector<Medio> medios_;
    AlFallar al_fallar_;
    Accion por_defecto_;
    std::shared_ptr<Sesiones> sesiones_ =
        std::make_shared<Almacen>(std::chrono::minutes{30}, std::chrono::hours{8});
    Proteccion proteccion_;
    std::optional<Cors> cors_;
    std::shared_ptr<Limitador> limitador_;
    std::shared_ptr<Salud> salud_;
    Textos csrf_exento_;
    bool csrf_activo_ = false;
    Textos sin_registrar_;
    bool seguro_ = false;
    Plazos plazos_;
    Limites limites_;
    std::string direccion_ = "127.0.0.1";
    std::shared_ptr<Metricas> metricas_ = std::make_shared<Metricas>();
    std::shared_ptr<Log> log_ = std::make_shared<Log>("cero", Nivel::Info);
};

}
