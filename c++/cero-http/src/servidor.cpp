#include "cero/servidor.hpp"

#include <fcntl.h>
#include <netdb.h>
#include <netinet/in.h>
#include <poll.h>
#include <sys/socket.h>
#include <unistd.h>

#include <algorithm>
#include <atomic>
#include <cerrno>
#include <cstdlib>
#include <charconv>
#include <chrono>
#include <condition_variable>
#include <cstddef>
#include <cstdio>
#include <cstring>
#include <exception>
#include <expected>
#include <functional>
#include <memory>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <stop_token>
#include <system_error>
#include <thread>
#include <utility>
#include <variant>
#include <vector>

#include "cero/cripto.hpp"
#include "cero/formato.hpp"
#include "cero/http2/conexion.hpp"
#include "cero/http2/trama.hpp"
#include "cero/parada.hpp"
#include "cero/socket.hpp"

using namespace std;

namespace cero {
namespace {

string escribir(const Respuesta& r, bool solo_cabeceras, bool cerrar) {
    auto salida = formato("HTTP/1.1 {} {}\r\nContent-Length: {}\r\nContent-Type: {}\r\n", r.estado,
                        razon(r.estado), r.cuerpo.size(), r.tipo);
    for (const auto& [nombre, valor] : r.extra) salida += formato("{}: {}\r\n", nombre, valor);
    salida += cerrar ? "Connection: close\r\n\r\n" : "\r\n";
    if (!solo_cabeceras) salida += r.cuerpo;
    return salida;
}

string desescapar(string_view s) {
    string r;
    for (size_t i = 0; i < s.size(); ++i) {
        if (s[i] == '+') {
            r += ' ';
        } else if (s[i] == '%' && i + 2 < s.size()) {
            unsigned valor = 0;
            const auto desde = s.data() + i + 1;
            if (from_chars(desde, desde + 2, valor, 16).ec == errc{}) {
                r += static_cast<char>(valor);
                i += 2;
                continue;
            }
            r += s[i];
        } else {
            r += s[i];
        }
    }
    return r;
}

optional<string> de_pares(string_view cadena, string_view nombre) {
    while (!cadena.empty()) {
        const auto fin = cadena.find('&');
        const auto par = cadena.substr(0, fin);
        if (const auto igual = par.find('='); igual != string_view::npos) {
            if (par.substr(0, igual) == nombre) return desescapar(par.substr(igual + 1));
        }
        if (fin == string_view::npos) break;
        cadena.remove_prefix(fin + 1);
    }
    return nullopt;
}

class Latido {
public:
    Latido(Claves& claves, const string& clave, const string& ficha) {
        const auto arriendo = claves.arriendo();
        if (!arriendo) return;
        hilo_ = jthread{[&claves, clave, ficha, mitad = *arriendo / 2](stop_token alto) {
            mutex m;
            condition_variable_any despertar;
            unique_lock tomado{m};
            while (!despertar.wait_for(tomado, alto, mitad, [] { return false; }) && !alto.stop_requested()) {
                try {
                    claves.renovar(clave, ficha);
                } catch (...) {
                }
            }
        }};
    }

private:
    jthread hilo_;
};

Fallo en_curso() {
    try {
        throw;
    } catch (const Fallo& f) {
        return f;
    } catch (const exception& e) {
        return Fallo::interno(e.what());
    } catch (...) {
        return Fallo::interno("excepción que no es estándar");
    }
}

}

const string& Contexto::variable(string_view nombre) const {
    const auto i = variables_.find(nombre);
    if (i == variables_.end()) {
        throw Fallo::interno(formato("la ruta no tiene la variable {}", nombre));
    }
    return i->second;
}

optional<string_view> Contexto::cabecera(string_view nombre) const {
    return peticion.cabecera(nombre);
}

optional<string> Contexto::consulta(string_view nombre) const {
    const auto interrogante = peticion.destino.find('?');
    if (interrogante == string::npos) return nullopt;
    return de_pares(string_view{peticion.destino}.substr(interrogante + 1), nombre);
}

optional<string> Contexto::campo(string_view nombre) const {
    return de_pares(peticion.cuerpo, nombre);
}

Json Contexto::cuerpo_json() const {
    auto leido = leer(peticion.cuerpo);
    if (!leido) throw Fallo{400, "el cuerpo no es JSON válido: " + leido.error().porque};
    return std::move(*leido);
}

optional<Guardada> Contexto::abrir_sesion() const {
    if (abierta_) return abierta_;
    if (llegada_) return llegada_;
    abierta_ = fuente_.crear();
    return abierta_;
}

optional<string> Contexto::token_csrf() const {
    const auto g = abrir_sesion();
    if (!g) return nullopt;
    const auto tomado = g->tomar();
    if (const auto ya = g->sesion->leer(kClaveCsrf)) return string{*ya};
    const auto nuevo = identificador();
    if (!nuevo) return nullopt;
    g->sesion->poner(kClaveCsrf, *nuevo);
    return nuevo;
}

string Servidor::anotar(string_view metodo, string_view patron) {
    auto nombre = formato("{} {}", metodo, patron);
    if (auto hecho = router_.ruta(metodo, patron, nombre); !hecho) {
        mal_formadas_.push_back(formato("{}: {}", nombre, hecho.error()));
    }
    return nombre;
}

void Servidor::registrar_aviso(const string& nombre, string secreto, Firmado firmado) {
    if (secreto.size() < 16) {
        mal_formadas_.push_back(formato("{}: el secreto del aviso tiene que tener al menos 16 octetos", nombre));
    }
    if (!es_nombre_de_campo(firmado.cabecera)) {
        mal_formadas_.push_back(formato("{}: la cabecera de firma tiene que ser un nombre de campo", nombre));
    }
    if (firmado.tolerancia.count() <= 0 || firmado.tope == 0) {
        mal_formadas_.push_back(formato("{}: la tolerancia y el tope del aviso tienen que ser mayores que cero", nombre));
    }
    avisos_.insert_or_assign(nombre, Aviso{std::move(secreto), std::move(firmado), make_shared<Vistos>()});
}

Servidor&& Servidor::idempotente(shared_ptr<Claves> claves) && {
    claves_ = std::move(claves);
    return std::move(*this);
}

Servidor&& Servidor::usar(Medio m) && {
    medios_.push_back(std::move(m));
    return std::move(*this);
}

Servidor&& Servidor::al_fallar(AlFallar f) && {
    al_fallar_ = std::move(f);
    return std::move(*this);
}

Servidor&& Servidor::proteccion(Proteccion p) && {
    proteccion_ = std::move(p);
    return std::move(*this);
}

Servidor&& Servidor::cors(Cors c) && {
    cors_ = std::move(c);
    return std::move(*this);
}

Servidor&& Servidor::limitador(unsigned cupo, chrono::seconds ventana) && {
    limitador_ = make_shared<Limitador>(cupo, ventana);
    return std::move(*this);
}

Servidor&& Servidor::csrf(Textos exenciones) && {
    csrf_activo_ = true;
    csrf_exento_ = std::move(exenciones);
    return std::move(*this);
}

Servidor&& Servidor::salud(shared_ptr<Salud> s) && {
    salud_ = std::move(s);
    return std::move(*this);
}

Servidor&& Servidor::sesiones(shared_ptr<Sesiones> s) && {
    sesiones_ = std::move(s);
    return std::move(*this);
}

Servidor&& Servidor::sin_registrar(Textos caminos) && {
    sin_registrar_ = std::move(caminos);
    for (const auto& c : sin_registrar_) metricas_->ignorar(c);
    return std::move(*this);
}

Servidor&& Servidor::plazos(Plazos p) && {
    plazos_ = p;
    return std::move(*this);
}

Servidor&& Servidor::limites(Limites l) && {
    limites_ = l;
    return std::move(*this);
}

Servidor&& Servidor::direccion(string d) && {
    direccion_ = std::move(d);
    return std::move(*this);
}

Servidor&& Servidor::tras_tls() && {
    seguro_ = true;
    return std::move(*this);
}

Respuesta Servidor::interno(const Json& cuerpo) const {
    auto r = Respuesta::json(cuerpo, 500);
    const auto proteccion = proteccion_.aplicar(seguro_);
    r.extra.insert(r.extra.end(), proteccion.begin(), proteccion.end());
    return r;
}

Respuesta Servidor::responder(const Peticion& p, string_view cliente) const {
    if (!mal_formadas_.empty()) {
        const Lista rutas{mal_formadas_.begin(), mal_formadas_.end()};
        return interno(Objeto{{"error", "rutas mal formadas"}, {"rutas", rutas}});
    }
    try {
        return despachar(p, cliente);
    } catch (...) {
        const auto camino = p.camino();
        log_->escribir(Nivel::Error, "{} {} falló fuera de la acción: {}",
                       {p.metodo, camino, en_curso().mensaje});
        return interno(Objeto{{"error", "error interno"}, {"ruta", camino}});
    }
}

Respuesta Servidor::despachar(const Peticion& p, string_view cliente) const {
    const auto empezo = chrono::steady_clock::now();
    const string camino{p.camino()};

    if (camino != "*" && (!camino.starts_with('/') || camino.contains("//"))) {
        return rematar(Respuesta::codigo(400, "camino mal formado"), p, camino, empezo, nullopt);
    }

    if (salud_) {
        const auto informe = camino == "/cero/vivo"  ? optional{salud_->vivo()}
                             : camino == "/cero/listo" ? optional{salud_->listo()}
                                                       : nullopt;
        if (informe) {
            Respuesta r{informe->estado, "application/json; charset=utf-8", informe->cuerpo, {}};
            return rematar(std::move(r), p, camino, empezo, nullopt);
        }
    }

    if (limitador_) {
        const auto v = limitador_->pedir(cliente);
        auto cabeceras = cabeceras_limite(v);
        if (!v.permitida) {
            auto r = Respuesta::codigo(429, "demasiadas peticiones");
            r.extra.insert(r.extra.end(), cabeceras.begin(), cabeceras.end());
            return rematar(std::move(r), p, camino, empezo, nullopt);
        }
    }

    Pares de_cors;
    if (cors_) {
        const auto decision = cors_->decidir(p.metodo, p.cabecera("origin"));
        if (const auto* corta = get_if<Cors::Corta>(&decision)) {
            auto r = Respuesta::codigo(corta->estado);
            r.extra = corta->cabeceras;
            return rematar(std::move(r), p, camino, empezo, nullopt);
        }
        de_cors = std::get<Cors::Sigue>(decision).cabeceras;
    }

    auto llegada = sesiones_->recuperar(id_de_cookie(p.cabecera("cookie")));

    const auto resolucion = router_.resolver(p.metodo, camino);
    const auto* hay = get_if<Encontrada>(&resolucion);
    static const Captura kSinVariables;
    const Contexto ctx{p, hay != nullptr ? hay->variables : kSinVariables, std::move(llegada),
                       *sesiones_};

    Respuesta r;
    try {
        r = cadena(0, ctx, camino, resolucion);
    } catch (...) {
        r = del_fallo(ctx, patron(p, camino), en_curso());
    }
    r.extra.insert(r.extra.end(), de_cors.begin(), de_cors.end());
    return rematar(std::move(r), p, camino, empezo, ctx.final());
}

Respuesta Servidor::cadena(size_t i, const Contexto& ctx, string_view camino,
                           const Resolucion& resolucion) const {
    if (i == medios_.size()) return atender_ruta(ctx, camino, resolucion);
    return medios_[i](ctx, [this, i, camino, &resolucion](const Contexto& c) {
        return cadena(i + 1, c, camino, resolucion);
    });
}

Respuesta Servidor::atender_ruta(const Contexto& ctx, string_view camino,
                                 const Resolucion& resolucion) const {
    const auto& p = ctx.peticion;
    if (p.destino == "*") {
        return Respuesta::codigo(p.metodo == "OPTIONS" ? 200 : 400);
    }

    if (const auto* mal = get_if<VerboNoPermitido>(&resolucion)) {
        string lista;
        for (const auto& v : mal->verbos) lista += (lista.empty() ? "" : ", ") + v;
        return Respuesta::codigo(405).cabecera("Allow", lista);
    }
    const auto* hay = get_if<Encontrada>(&resolucion);
    if (hay == nullptr) {
        return por_defecto_ ? por_defecto_(ctx) : Respuesta::codigo(404, "no encontrado");
    }

    const auto ruta = patron(p, camino);
    if (const auto aviso = avisos_.find(hay->nombre); aviso != avisos_.end()) {
        return avisar(ctx, aviso->second, hay->nombre, ruta);
    }

    if (csrf_activo_) {
        optional<string> en_sesion;
        if (const auto& g = ctx.sesion()) {
            const auto tomado = g->tomar();
            if (const auto t = g->sesion->leer(kClaveCsrf)) en_sesion = string{*t};
        }
        auto presentado = ctx.cabecera("x-csrf-token").transform([](auto v) { return string{v}; });
        if (!presentado) presentado = ctx.campo(kCampoCsrf);
        if (!presentado) presentado = ctx.consulta(kCampoCsrf);

        const auto vista = [](const optional<string>& o) {
            return o ? optional<string_view>{*o} : nullopt;
        };
        if (!csrf_valido(p.metodo, camino, csrf_exento_, vista(en_sesion), vista(presentado))) {
            return Respuesta::codigo(403, "token CSRF ausente o inválido");
        }
    }

    return sin_repetir(ctx, hay->nombre, ruta);
}

Respuesta Servidor::avisar(const Contexto& ctx, const Aviso& aviso, string_view nombre,
                           string_view ruta) const {
    const auto& p = ctx.peticion;
    if (p.cuerpo.size() > aviso.firmado.tope) return Respuesta::codigo(413);
    const auto cabecera = p.cabecera(aviso.firmado.cabecera);
    if (!cabecera || p.repetida(aviso.firmado.cabecera)) {
        return Respuesta::codigo(400, "falta la cabecera de firma o viene repetida");
    }
    const auto ahora = chrono::duration_cast<chrono::seconds>(chrono::system_clock::now().time_since_epoch());
    Resumen firmado{};
    switch (verificar_firma(*cabecera, aviso.secreto, p.cuerpo, ahora.count(), aviso.firmado.tolerancia.count(),
                            &firmado)) {
        case Firma::ilegible: return Respuesta::codigo(400, "la cabecera de firma no se puede leer");
        case Firma::mala: return Respuesta::codigo(401, "firma no válida").cabecera("WWW-Authenticate", "Firma");
        case Firma::valida: break;
    }
    if (!leer(p.cuerpo)) return Respuesta::codigo(400, "el cuerpo del aviso no es JSON");

    const auto huella = hex(firmado);
    switch (aviso.vistos->reservar(huella)) {
        case Vistos::Estado::visto: return Respuesta::codigo(200, "aviso ya recibido");
        case Vistos::Estado::en_curso: return Respuesta::codigo(409, "el mismo aviso está en curso");
        case Vistos::Estado::nuevo: break;
    }
    try {
        auto r = actuar(ctx, nombre, ruta);
        const bool bien = r.estado >= 200 && r.estado < 300;
        aviso.vistos->cerrar(huella, bien ? optional{2 * aviso.firmado.tolerancia} : nullopt);
        return r;
    } catch (...) {
        aviso.vistos->cerrar(huella, nullopt);
        throw;
    }
}

Respuesta Servidor::sin_repetir(const Contexto& ctx, string_view nombre, string_view ruta) const {
    const auto& p = ctx.peticion;
    const auto cabecera = p.cabecera("idempotency-key");
    if (!claves_ || (p.metodo != "POST" && p.metodo != "PATCH") || !cabecera) return actuar(ctx, nombre, ruta);
    const auto clave = clave_idempotente(*cabecera);
    if (!clave || p.repetida("idempotency-key")) return Respuesta::codigo(400, "Idempotency-Key mal formada");

    const auto identidad = identidad_de(p, *clave);
    const auto huella = huella_de(p);
    Reserva reserva;
    try {
        reserva = claves_->reservar(identidad, huella);
    } catch (...) {
        log_->escribir(Nivel::Error, "{}: el almacén de claves falló al reservar: {}", {ruta, en_curso().mensaje});
        return Respuesta::codigo(503, "el almacén de claves no responde").cabecera("Retry-After", "5");
    }
    if (holds_alternative<Lleno>(reserva)) {
        return Respuesta::codigo(503, "el almacén de claves está lleno").cabecera("Retry-After", "5");
    }
    if (const auto* antes = get_if<Anterior>(&reserva)) {
        if (antes->huella != huella) return Respuesta::codigo(422, "la Idempotency-Key ya se usó con otra petición");
        if (antes->en_curso) return Respuesta::codigo(409, "la petición con esta Idempotency-Key sigue en curso");
        if (!antes->respuesta) return Respuesta::codigo(409, "la primera respuesta no se pudo guardar");
        auto copia = *antes->respuesta;
        copia.extra.emplace_back("Idempotent-Replayed", "true");
        return copia;
    }

    const auto& ficha = std::get<Nueva>(reserva).ficha;
    auto desenlace = Desenlace::accion;
    Respuesta r;
    try {
        const Latido latido{*claves_, identidad, ficha};
        r = actuar(ctx, nombre, ruta, &desenlace);
    } catch (...) {
        claves_->soltar(identidad, ficha);
        throw;
    }
    try {
        if (desenlace == Desenlace::antes || (r.estado >= 500 && desenlace == Desenlace::accion)) {
            claves_->soltar(identidad, ficha);
            return r;
        }
        auto guardada = desenlace == Desenlace::sin_forma ? nullopt : para_guardar(r);
        if (desenlace == Desenlace::accion && !guardada) {
            log_->escribir(Nivel::Aviso, "{} dio una respuesta de más de 1 MiB: no se guarda y la clave queda usada", {ruta});
        }
        claves_->cerrar(identidad, ficha, std::move(guardada));
    } catch (...) {
        log_->escribir(Nivel::Error, "{}: el almacén de claves falló al guardar: {}", {ruta, en_curso().mensaje});
    }
    return r;
}

size_t Servidor::tope_de(const Peticion& p, size_t general) const {
    if (avisos_.empty() || p.metodo != "POST") return general;
    const auto resolucion = router_.resolver(p.metodo, p.camino());
    const auto* hay = get_if<Encontrada>(&resolucion);
    if (hay == nullptr) return general;
    const auto aviso = avisos_.find(hay->nombre);
    return aviso == avisos_.end() ? general : min(general, aviso->second.firmado.tope);
}

Respuesta Servidor::actuar(const Contexto& ctx, string_view nombre, string_view ruta, Desenlace* desenlace) const {
    const auto accion = acciones_.find(nombre);
    if (accion == acciones_.end()) {
        const auto huerfana = formato("la ruta {} no tiene acción registrada", nombre);
        return del_fallo(ctx, ruta, Fallo::interno(huerfana));
    }
    const auto marcar = [desenlace](Desenlace d) {
        if (desenlace) *desenlace = d;
    };
    try {
        auto r = accion->second(ctx);
        if (r.estado >= 100 && r.estado <= 599) return r;
        marcar(Desenlace::sin_forma);
        return del_fallo(ctx, ruta, Fallo::interno(formato("la acción respondió el estado {}", r.estado)));
    } catch (const SinForma& e) {
        marcar(Desenlace::sin_forma);
        return del_fallo(ctx, ruta, Fallo::interno(e.what()));
    } catch (const SinEnlace& f) {
        marcar(Desenlace::antes);
        return del_fallo(ctx, ruta, f);
    } catch (...) {
        return del_fallo(ctx, ruta, en_curso());
    }
}

Respuesta Servidor::del_fallo(const Contexto& ctx, string_view ruta, const Fallo& fallo) const {
    if (al_fallar_) {
        try {
            return al_fallar_(ctx, fallo);
        } catch (...) {
            log_->escribir(Nivel::Error, "el manejador de fallos de {} también falló: {} · el fallo era: {}",
                           {ruta, en_curso().mensaje, fallo.mensaje});
        }
    }
    if (fallo.contable()) {
        if (!fallo.detalle) return Respuesta::codigo(fallo.estado, fallo.mensaje);
        return Respuesta::json(*fallo.detalle, fallo.estado);
    }
    const auto detalle = fallo.detalle ? fallo.detalle->escribir() : string{};
    log_->escribir(Nivel::Error, "{} falló: {} {}", {ruta, fallo.mensaje, detalle});
    return Respuesta::json(Objeto{{"error", "error interno"}, {"ruta", ruta}}, fallo.estado);
}

string Servidor::patron(const Peticion& p, string_view camino) const {
    return router_.patron_de(p.metodo, camino).value_or(string{camino});
}

Respuesta Servidor::rematar(Respuesta r, const Peticion& p, string_view camino,
                            chrono::steady_clock::time_point empezo,
                            const optional<Guardada>& sesion) const {
    if (!es_valor_de_campo(r.tipo) || !ranges::all_of(r.extra, [](const auto& c) {
            return es_nombre_de_campo(c.first) && es_valor_de_campo(c.second);
        })) {
        log_->escribir(Nivel::Error, "{} respondió una cabecera con caracteres prohibidos", {patron(p, camino)});
        r = Respuesta::json(Objeto{{"error", "error interno"}}, 500);
    }
    const auto proteccion = proteccion_.aplicar(seguro_);
    r.extra.insert(r.extra.end(), proteccion.begin(), proteccion.end());

    if (sesion) {
        {
            const auto tomado = sesion->tomar();
            if (const auto id = sesion->sesion->cookie_pendiente()) {
                r.extra.emplace_back("Set-Cookie", cabecera_cookie(*id, seguro_));
            }
        }
        sesiones_->guardar(*sesion);
    }

    const auto tardo = chrono::duration_cast<chrono::microseconds>(
        chrono::steady_clock::now() - empezo);
    metricas_->anotar(patron(p, camino), r.estado, tardo);
    if (ranges::find(sin_registrar_, camino) == sin_registrar_.end()) {
        log_->escribir(Nivel::Info, "{}",
                       {linea_acceso(p.metodo, p.destino, r.estado, nullopt, tardo)});
    }
    return r;
}

namespace {

constexpr int kCola = 128;

int abrir_oyente(const string& direccion, unsigned short puerto) {
    addrinfo pista{};
    pista.ai_family = AF_UNSPEC;
    pista.ai_socktype = SOCK_STREAM;
    pista.ai_flags = AI_PASSIVE;
    addrinfo* lista = nullptr;
    const auto servicio = to_string(puerto);
    if (const int fallo = getaddrinfo(direccion.c_str(), servicio.c_str(), &pista, &lista);
        fallo != 0) {
        aviso("cero · dirección no válida: {} ({})", direccion, gai_strerror(fallo));
        return -1;
    }
    int oyente = -1;
    int error = 0;
    for (const addrinfo* a = lista; a != nullptr; a = a->ai_next) {
        oyente = socket(a->ai_family, a->ai_socktype, a->ai_protocol);
        if (oyente < 0) {
            error = errno;
            continue;
        }
        const int si = 1;
        setsockopt(oyente, SOL_SOCKET, SO_REUSEADDR, &si, sizeof si);
        if (enlazar(oyente, a->ai_addr, a->ai_addrlen) == 0 && listen(oyente, kCola) == 0) break;
        error = errno;
        close(oyente);
        oyente = -1;
    }
    freeaddrinfo(lista);
    if (oyente < 0) {
        aviso("cero · no se puede escuchar en {}:{}: {}", direccion, puerto, strerror(error));
    }
    return oyente;
}

optional<unsigned short> puerto_de_entorno() {
    const char* crudo = getenv("PUERTO");
    if (crudo == nullptr) return 8080;
    const string_view texto{crudo};
    const auto final = texto.data() + texto.size();
    unsigned short valor = 0;
    const auto [fin, error] = from_chars(texto.data(), final, valor);
    if (error == errc{} && fin == final && valor > 0) return valor;
    aviso("cero · PUERTO tiene que ser un número de 1 a 65535, solo con dígitos, y es «{}»", texto);
    return nullopt;
}

bool hay_conexion(int oyente) {
    pollfd mira[] = {{oyente, POLLIN, 0}, {aviso_de_parada(), POLLIN, 0}};
    return poll(mira, 2, -1) > 0 && mira[0].revents != 0;
}

string quien_es(const sockaddr_storage& quien, socklen_t cuanto) {
    char texto[NI_MAXHOST] = {};
    if (getnameinfo(reinterpret_cast<const sockaddr*>(&quien), cuanto, texto, sizeof texto,
                    nullptr, 0, NI_NUMERICHOST) != 0) {
        return "desconocido";
    }
    return texto;
}

}

void Servidor::conversar(int cliente, const string& desde, Plazos plazos, Limites limites) const {
    plazo_de_lectura(cliente, plazos.inactividad);
    http2::DesdeSocket lector{cliente};
    const http2::Atender atender = [this, &desde](const Peticion& p) { return responder(p, desde); };
    const Tope tope = [this, general = limites.cuerpo](const Peticion& p) { return tope_de(p, general); };
    if (!lector.esperar(plazos.inactividad)) return;
    if (lector.asomar(http2::kPreambulo)) {
        http2::servir(lector, http2::Ajustes{}, atender, nullopt, plazos, limites, tope);
        return;
    }
    while (lector.esperar(plazos.inactividad)) {
        auto peticion = leer(lector, tope);
        if (!peticion) {
            const auto fallo = Respuesta::codigo(estado_de(peticion.error()));
            mandar_todo(cliente, escribir(fallo, false, true), plazos);
            return;
        }
        if (http2::pide_h2c(*peticion)) {
            http2::servir(lector, http2::Ajustes{}, atender, std::move(*peticion), plazos, limites, tope);
            return;
        }
        const auto respuesta = responder(*peticion, desde);
        const bool cerrar = parada_pedida() || peticion->version == "HTTP/1.0" ||
                            contiene_token(peticion->cabecera("connection").value_or(""), "close");
        const bool cabeza = peticion->metodo == "HEAD";
        if (!mandar_todo(cliente, escribir(respuesta, cabeza, cerrar), plazos) || cerrar) return;
    }
}

int Servidor::escuchar(optional<unsigned short> elegido) const {
    if (!mal_formadas_.empty()) {
        for (const auto& m : mal_formadas_) cero::aviso("cero · ruta mal formada, {}", m);
        return 1;
    }
    if (!plazos_.validos() || !limites_.validos()) {
        cero::aviso("cero · los plazos y los topes tienen que ser mayores que cero");
        return 1;
    }
    const auto puerto = elegido ? elegido : puerto_de_entorno();
    if (!puerto) return 1;
    if (!atender_sigterm()) {
        cero::aviso("cero · no se puede atender SIGTERM: {}", strerror(errno));
        return 1;
    }
    const int oyente = abrir_oyente(direccion_, *puerto);
    if (oyente < 0) return 1;
    fcntl(oyente, F_SETFL, O_NONBLOCK);
    linea("cero · escuchando en :{}", *puerto);

    const auto vivas = make_shared<atomic<size_t>>(0);
    for (int en_cola = kCola; en_cola > 0;) {
        const bool hay = hay_conexion(oyente);
        if (parada_pedida()) --en_cola;
        if (!hay) {
            if (parada_pedida()) break;
            continue;
        }
        sockaddr_storage quien{};
        auto cuanto = static_cast<socklen_t>(sizeof quien);
        const int cliente = accept(oyente, reinterpret_cast<sockaddr*>(&quien), &cuanto);
        if (cliente < 0) continue;
        fcntl(cliente, F_SETFL, 0);
        const auto desde = quien_es(quien, cuanto);
        sin_sigpipe(cliente);
        try {
            if (++*vivas > limites_.conexiones) throw system_error{make_error_code(errc::resource_unavailable_try_again)};
            thread{[this, cliente, desde, vivas, plazos = plazos_, limites = limites_] {
                try {
                    conversar(cliente, desde, plazos, limites);
                } catch (...) {
                    log_->escribir(Nivel::Error, "la conexión con {} cayó: {}", {desde, en_curso().mensaje});
                }
                close(cliente);
                --*vivas;
            }}.detach();
        } catch (const system_error&) {
            --*vivas;
            close(cliente);
        }
    }
    close(oyente);
    const auto hasta = chrono::steady_clock::now() + plazos_.apagado;
    while (*vivas > 0 && chrono::steady_clock::now() < hasta) this_thread::sleep_for(10ms);
    if (*vivas > 0) {
        fflush(stdout);
        _Exit(0);
    }
    return 0;
}

}
