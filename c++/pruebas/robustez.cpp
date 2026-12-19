#include <netdb.h>
#include <netinet/in.h>
#include <sys/socket.h>
#include <sys/time.h>
#include <unistd.h>

#include <atomic>
#include <cerrno>
#include <chrono>
#include <cstdint>
#include <memory>
#include <optional>
#include <stdexcept>
#include <string>
#include <string_view>
#include <thread>
#include <utility>

#include "cero/formato.hpp"
#include "cero/http2/conexion.hpp"
#include "cero/http2/hpack.hpp"
#include "cero/http2/trama.hpp"
#include "cero/peticion.hpp"
#include "cero/respuesta.hpp"
#include "cero/ruta.hpp"
#include "cero/servidor.hpp"
#include "cero/socket.hpp"
#include "cliente_h2.hpp"
#include "prueba.hpp"

using namespace std;
using namespace cero;

namespace {

unsigned short base() { return static_cast<unsigned short>(30'000 + getpid() % 15'000); }

Servidor servidor_grande() {
    return Servidor{}.get("/", [](const Contexto&) { return string(8 << 20, 'x'); });
}

int conectar_una_vez(unsigned short puerto) {
    const int d = socket(AF_INET, SOCK_STREAM, 0);
    sockaddr_in a{};
    a.sin_family = AF_INET;
    a.sin_addr.s_addr = htonl(INADDR_LOOPBACK);
    a.sin_port = htons(puerto);
    if (connect(d, reinterpret_cast<sockaddr*>(&a), sizeof a) == 0) return d;
    close(d);
    return -1;
}

int conectar(unsigned short puerto) {
    for (int intento = 0; intento < 100; ++intento) {
        if (const int d = conectar_una_vez(puerto); d >= 0) return d;
        this_thread::sleep_for(50ms);
    }
    return -1;
}

PRUEBA(sin_hilos_se_cierra_esa_conexion_y_el_proceso_sigue) {
    const auto puerto = static_cast<unsigned short>(base() + 15'000);
    thread{[puerto] {
        (void)servidor_grande()
            .plazos({.sin_avance = 30s, .escritura = 30s, .inactividad = 30s})
            .limites({.conexiones = 1})
            .escuchar(puerto);
    }}.detach();
    const int ocupa = conectar(puerto);
    COMPRUEBA(ocupa >= 0, "la primera conexión se queda con el único hilo");
    const int d = conectar(puerto);
    COMPRUEBA(d >= 0, "la segunda llega al oyente");
    if (d >= 0) {
        timeval espera{};
        espera.tv_sec = 5;
        setsockopt(d, SOL_SOCKET, SO_RCVTIMEO, &espera, sizeof espera);
        const string_view pedido = "GET / HTTP/1.1\r\nHost: a\r\n\r\n";
        (void)write(d, pedido.data(), pedido.size());
        char c = 0;
        const auto leidos = read(d, &c, 1);
        const bool cerrada = leidos == 0 || (leidos < 0 && errno == ECONNRESET);
        COMPRUEBA(cerrada, "sin hilo para atenderla, la conexión se cierra y no se queda colgada");
        close(d);
    }
    if (ocupa >= 0) close(ocupa);
    bool atendida = false;
    for (int intento = 0; intento < 50 && !atendida; ++intento) {
        this_thread::sleep_for(50ms);
        prueba::Cliente c{conectar(puerto)};
        c.mandar("GET / HTTP/1.1\r\nHost: a\r\nConnection: close\r\n\r\n");
        atendida = c.linea().starts_with("HTTP/1.1 200");
    }
    COMPRUEBA(atendida, "un hilo que no se puede crear no tumba el proceso, y en cuanto hay hilo vuelve a atender");
}

string respuesta(prueba::Cliente& c) {
    string cabeza;
    for (auto l = c.linea(); !l.empty() && l != "\r"; l = c.linea()) cabeza += l + "\n";
    return cabeza + c.linea();
}

class SesionesRotas final : public Sesiones {
public:
    optional<Guardada> recuperar(optional<string_view>) override {
        throw runtime_error("el almacén no responde");
    }
    optional<Guardada> crear() override { return nullopt; }
    optional<string> rotar(const Guardada&) override { return nullopt; }
    size_t cuantas() const override { return 0; }
};

PRUEBA(lo_que_lanza_fuera_de_la_accion_no_tumba_el_proceso) {
    const auto puerto = static_cast<unsigned short>(base() + 6);
    thread{[puerto] {
        (void)Servidor{}.sesiones(make_shared<SesionesRotas>()).escuchar(puerto);
    }}.detach();
    for (int vez = 0; vez < 2; ++vez) {
        prueba::Cliente c{conectar(puerto)};
        c.mandar("GET / HTTP/1.1\r\nHost: a\r\nConnection: close\r\n\r\n");
        COMPRUEBA(respuesta(c).starts_with("HTTP/1.1 500"),
                  "un almacén que lanza da 500 y el proceso sigue para la siguiente");
    }
}

PRUEBA(lo_que_lanza_en_un_flujo_h2_corta_ese_flujo_y_no_el_proceso) {
    auto [d, hilo] = prueba::conductor([](const Peticion& p) -> Respuesta {
        if (p.destino == "/rompe") throw runtime_error("roto");
        return Respuesta::texto("hola");
    });
    {
        prueba::Cliente c{d};
        c.abrir_h2();
        auto rompe = prueba::get();
        rompe[2].second = "/rompe";
        c.mandar(http2::Trama{http2::kHeaders, http2::kFinCabeceras | http2::kFinFlujo, 1,
                              http2::codificar(rompe)});
        const auto rst = c.hasta(http2::kRstStream);
        COMPRUEBA(rst && rst->flujo == 1, "el flujo que lanzó se corta");
        c.mandar(http2::Trama{http2::kHeaders, http2::kFinCabeceras | http2::kFinFlujo, 3,
                              http2::codificar(prueba::get())});
        const auto r = c.hasta(http2::kHeaders);
        COMPRUEBA(r && r->flujo == 3 && prueba::estado(*r) == "200", "y la conexión sigue atendiendo");
    }
    hilo.join();
}

PRUEBA(http_024_una_conexion_ociosa_entre_peticiones_se_cierra) {
    const auto puerto = static_cast<unsigned short>(base() + 1);
    thread{[puerto] {
        (void)Servidor{}
            .get("/", [](const Contexto&) { return "hola\n"; })
            .plazos({.sin_avance = 30s, .escritura = 30s, .inactividad = 400ms})
            .escuchar(puerto);
    }}.detach();
    prueba::Cliente c{conectar(puerto)};
    c.mandar("GET / HTTP/1.1\r\nHost: a\r\n\r\n");
    const auto primera = respuesta(c);
    COMPRUEBA(primera.starts_with("HTTP/1.1 200") && !primera.contains("Connection: close"),
              "HTTP-024: la primera petición se atiende y la conexión sigue");
    this_thread::sleep_for(200ms);
    c.mandar("GET / HTTP/1.1\r\nHost: a\r\n\r\n");
    COMPRUEBA(respuesta(c).starts_with("HTTP/1.1 200"),
              "HTTP-024: una segunda a media inactividad se atiende por la misma conexión");
    const auto empezo = chrono::steady_clock::now();
    const auto resto = c.linea();
    const auto tardo = chrono::steady_clock::now() - empezo;
    COMPRUEBA(resto.empty() && tardo < 2s, "HTTP-024: callar después cierra la conexión");
    COMPRUEBA(tardo >= 300ms, "HTTP-024: y no antes de la inactividad");
}

PRUEBA(http_028_close_entre_otras_fichas_cierra_la_conexion) {
    const auto puerto = static_cast<unsigned short>(base() + 7);
    thread{[puerto] { (void)Servidor{}.get("/", [](const Contexto&) { return "hola\n"; }).escuchar(puerto); }}.detach();
    for (const auto* cabeceras : {"Connection: keep-alive, Close\r\n", "Connection: keep-alive\r\nConnection: close\r\n"}) {
        prueba::Cliente c{conectar(puerto)};
        c.mandar(string{"GET / HTTP/1.1\r\nHost: a\r\n"} + cabeceras + "\r\n");
        COMPRUEBA(respuesta(c).starts_with("HTTP/1.1 200"), formato("HTTP-028: {} se atiende", cabeceras));
        const auto empezo = chrono::steady_clock::now();
        COMPRUEBA(c.linea().empty() && chrono::steady_clock::now() - empezo < 1s,
                  formato("HTTP-028: y con {} la conexión se cierra después", cabeceras));
    }
}

PRUEBA(http_029_http_1_0_con_transfer_encoding_cierra_aunque_pida_keep_alive) {
    const auto puerto = static_cast<unsigned short>(base() + 8);
    thread{[puerto] {
        (void)Servidor{}.post("/eco", [](const Contexto& c) { return c.peticion.cuerpo; }).escuchar(puerto);
    }}.detach();
    prueba::Cliente c{conectar(puerto)};
    const string pedido = "POST /eco HTTP/1.0\r\nHost: a\r\nConnection: keep-alive\r\n"
                          "Transfer-Encoding: chunked\r\n\r\n4\r\nhola\r\n0\r\n\r\n";
    c.mandar(pedido + pedido);
    string todo;
    const auto empezo = chrono::steady_clock::now();
    for (auto l = c.linea(); !l.empty(); l = c.linea()) todo += l + "\n";
    COMPRUEBA(todo.find("HTTP/1.1 ") == 0 && todo.rfind("HTTP/1.1 ") == 0,
              "HTTP-029: se contesta una vez y lo que sobra no es otra petición");
    COMPRUEBA(todo.contains("Connection: close"), "HTTP-029: la respuesta avisa del cierre");
    COMPRUEBA(chrono::steady_clock::now() - empezo < 1s, "HTTP-029: y la conexión se cierra");
}

PRUEBA(http_030_quien_lee_a_500_kib_por_segundo_no_sostiene_la_respuesta) {
    const auto puerto = static_cast<unsigned short>(base() + 9);
    constexpr size_t kTodo = size_t{16} << 20;
    thread{[puerto] {
        (void)Servidor{}
            .get("/", [](const Contexto&) { return string(kTodo, 'x'); })
            .plazos({.sin_avance = 1s, .escritura = 1s, .inactividad = 30s})
            .escuchar(puerto);
    }}.detach();
    const auto descargar = [puerto](chrono::milliseconds lento) {
        prueba::Cliente c{conectar(puerto)};
        c.mandar("GET / HTTP/1.1\r\nHost: a\r\nConnection: close\r\n\r\n");
        const auto hasta = chrono::steady_clock::now() + lento;
        string trozo(50 * 1024, '\0');
        size_t leido = 0;
        while (true) {
            const auto n = read(c.descriptor(), trozo.data(), trozo.size());
            if (n <= 0) return leido;
            leido += static_cast<size_t>(n);
            if (chrono::steady_clock::now() < hasta) this_thread::sleep_for(100ms);
        }
    };
    COMPRUEBA(descargar(0ms) > kTodo, "HTTP-030: quien lee deprisa la recibe entera");
    COMPRUEBA(descargar(5s) < kTodo, "HTTP-030: a 500 KiB/s no se llega a 1 MiB por plazo y la conexión se cierra");
}

PRUEBA(http_025_un_plazo_de_cero_o_negativo_no_arranca) {
    const auto puerto = static_cast<unsigned short>(base() + 2);
    const auto arranca = [&](Plazos p) {
        return Servidor{}.plazos(p).escuchar(puerto) == 0;
    };
    for (const auto malo : {0ms, -1ms}) {
        COMPRUEBA(!arranca({.sin_avance = malo}), "HTTP-025: sin_avance");
        COMPRUEBA(!arranca({.escritura = malo}), "HTTP-025: escritura");
        COMPRUEBA(!arranca({.inactividad = malo}), "HTTP-025: inactividad");
    }
    const auto con_topes = [&](Limites l) {
        return Servidor{}.limites(l).escuchar(puerto) == 0;
    };
    COMPRUEBA(!con_topes({.en_vuelo = 0}), "HTTP-025: el presupuesto de respuestas en vuelo");
    COMPRUEBA(!con_topes({.cuerpo = 0}), "HTTP-025: el tope del cuerpo");
    COMPRUEBA(!con_topes({.conexiones = 0}), "HTTP-025: el tope de conexiones a la vez");
    COMPRUEBA(conectar_una_vez(puerto) < 0, "HTTP-025: y nadie llegó a escuchar");
}

int conectar_por_nombre(const char* nombre, unsigned short puerto) {
    addrinfo pista{};
    pista.ai_socktype = SOCK_STREAM;
    for (int intento = 0; intento < 100; ++intento) {
        addrinfo* lista = nullptr;
        if (getaddrinfo(nombre, to_string(puerto).c_str(), &pista, &lista) != 0) return -1;
        for (const addrinfo* a = lista; a != nullptr; a = a->ai_next) {
            const int d = socket(a->ai_family, a->ai_socktype, a->ai_protocol);
            if (d >= 0 && connect(d, a->ai_addr, a->ai_addrlen) == 0) {
                freeaddrinfo(lista);
                return d;
            }
            if (d >= 0) close(d);
        }
        freeaddrinfo(lista);
        this_thread::sleep_for(50ms);
    }
    return -1;
}

PRUEBA(una_direccion_que_no_vale_o_un_puerto_ocupado_no_arranca) {
    const auto puerto = static_cast<unsigned short>(base() + 3);
    COMPRUEBA(Servidor{}.direccion("no es una dirección").escuchar(puerto) == 1,
              "una dirección que no vale no arranca");
    const int ocupa = socket(AF_INET, SOCK_STREAM, 0);
    sockaddr_in a{};
    a.sin_family = AF_INET;
    a.sin_addr.s_addr = htonl(INADDR_LOOPBACK);
    a.sin_port = htons(puerto);
    const bool ocupado = enlazar(ocupa, reinterpret_cast<sockaddr*>(&a), sizeof a) == 0 && listen(ocupa, 1) == 0;
    COMPRUEBA(ocupado, "el puerto queda ocupado");
    COMPRUEBA(Servidor{}.escuchar(puerto) == 1,
              "un puerto ocupado no arranca");
    close(ocupa);
}

PRUEBA(la_direccion_admite_nombres_e_ipv6) {
    for (const auto& [nombre, desfase] : {pair{"localhost", 4}, pair{"::1", 5}}) {
        const auto puerto = static_cast<unsigned short>(base() + desfase);
        thread{[nombre, puerto] { (void)servidor_grande().direccion(nombre).escuchar(puerto); }}.detach();
        const int d = conectar_por_nombre(nombre, puerto);
        COMPRUEBA(d >= 0, formato("escucha en {}", nombre));
        if (d >= 0) close(d);
    }
}

PRUEBA(un_cliente_que_corta_a_mitad_no_tumba_el_proceso) {
    const auto puerto = base();
    thread{[puerto] { (void)servidor_grande().escuchar(puerto); }}.detach();
    const string_view pedido = "GET / HTTP/1.1\r\nHost: a\r\n\r\n";
    for (int vuelta = 0; vuelta < 20; ++vuelta) {
        const int d = conectar(puerto);
        if (d < 0) break;
        (void)write(d, pedido.data(), pedido.size());
        if (vuelta % 2 == 1) {
            char algo[1024];
            (void)read(d, algo, sizeof algo);
            const linger cortar{1, 0};
            setsockopt(d, SOL_SOCKET, SO_LINGER, &cortar, sizeof cortar);
        }
        close(d);
    }
    this_thread::sleep_for(500ms);
    prueba::Cliente c{conectar(puerto)};
    c.mandar(pedido);
    COMPRUEBA(c.linea().starts_with("HTTP/1.1 200"), "SIGPIPE: el proceso sigue y sigue atendiendo");
}

struct EnMarcha {
    int cliente;
    thread hilo;
    shared_ptr<atomic<bool>> acabo;
};

void par_tcp(int fd[2]) {
    const int oyente = socket(AF_INET, SOCK_STREAM, 0);
    sockaddr_in a{};
    a.sin_family = AF_INET;
    a.sin_addr.s_addr = htonl(INADDR_LOOPBACK);
    auto largo = static_cast<socklen_t>(sizeof a);
    enlazar(oyente, reinterpret_cast<sockaddr*>(&a), largo);
    listen(oyente, 1);
    getsockname(oyente, reinterpret_cast<sockaddr*>(&a), &largo);
    fd[1] = socket(AF_INET, SOCK_STREAM, 0);
    const int poco = 4096;
    setsockopt(fd[1], SOL_SOCKET, SO_RCVBUF, &poco, sizeof poco);
    connect(fd[1], reinterpret_cast<sockaddr*>(&a), largo);
    fd[0] = accept(oyente, nullptr, nullptr);
    setsockopt(fd[0], SOL_SOCKET, SO_SNDBUF, &poco, sizeof poco);
    close(oyente);
}

EnMarcha en_marcha(Plazos plazos, http2::Atender atender, bool tcp = false, Limites limites = {}) {
    int fd[2];
    if (tcp) {
        par_tcp(fd);
    } else {
        socketpair(AF_UNIX, SOCK_STREAM, 0, fd);
    }
    auto acabo = make_shared<atomic<bool>>(false);
    thread hilo{[d = fd[0], acabo, plazos, limites, atender = std::move(atender)] {
        http2::DesdeSocket entrada{d};
        http2::servir(entrada, http2::Ajustes{}, atender, nullopt, plazos, limites);
        *acabo = true;
        close(d);
    }};
    return {fd[1], std::move(hilo), acabo};
}

http2::Atender grande() {
    return [](const Peticion&) { return Respuesta::texto(string(4 << 20, 'x')); };
}

void pedir(prueba::Cliente& c, uint32_t id) {
    c.mandar(http2::Trama{http2::kHeaders, http2::kFinCabeceras | http2::kFinFlujo, id,
                          http2::codificar(prueba::get())});
}

void sin_freno(prueba::Cliente& c) {
    c.abrir_h2(prueba::ajuste(0x4, 0x7fff'ffff));
    c.mandar(http2::Trama::ventana(0, 0x7fff'ffff - 65'535));
}

bool esperar(const atomic<bool>& hecho, chrono::milliseconds cuanto) {
    const auto hasta = chrono::steady_clock::now() + cuanto;
    while (!hecho && chrono::steady_clock::now() < hasta) this_thread::sleep_for(20ms);
    return hecho;
}

PRUEBA(un_cliente_que_no_lee_no_cuelga_la_conexion) {
    auto [d, hilo, acabo] = en_marcha({.sin_avance = 200ms, .escritura = 2s, .inactividad = 30s},
                                      grande());
    {
        prueba::Cliente c{d};
        sin_freno(c);
        for (uint32_t id = 1; id < 8; id += 2) pedir(c, id);
        COMPRUEBA(esperar(*acabo, 3s), "una escritura que no avanza tiene plazo y suelta la conexión");
    }
    hilo.join();
}

PRUEBA(un_cliente_que_lee_a_gotas_no_retiene_la_conexion) {
    auto [d, hilo, acabo] = en_marcha({.sin_avance = 1s, .escritura = 1s, .inactividad = 30s},
                                      grande());
    {
        prueba::Cliente c{d};
        sin_freno(c);
        pedir(c, 1);
        const auto hasta = chrono::steady_clock::now() + 8s;
        char gota[1024];
        while (!*acabo && chrono::steady_clock::now() < hasta) {
            (void)read(d, gota, sizeof gota);
            this_thread::sleep_for(300ms);
        }
        COMPRUEBA(acabo->load(),
                  "leer a gotas reinicia el plazo de cada send, pero no el plazo total de la escritura");
    }
    hilo.join();
}

PRUEBA(h2_052_un_cliente_callado_con_la_ventana_a_cero_suelta_sus_flujos) {
    atomic<int> llamadas{0};
    auto [d, hilo, acabo] = en_marcha({.sin_avance = 30s, .escritura = 300ms, .inactividad = 300ms},
                                      [&](const Peticion&) {
                                          ++llamadas;
                                          return Respuesta::texto("hola");
                                      });
    {
        prueba::Cliente c{d};
        c.abrir_h2(prueba::ajuste(0x4, 0));
        pedir(c, 1);
        pedir(c, 3);
        const auto empezo = chrono::steady_clock::now();
        int cortados = 0;
        optional<http2::Trama> adios;
        for (auto x = c.trama(); x && !adios; x = c.trama()) {
            if (x->tipo == http2::kRstStream &&
                http2::entero32(x->carga, 0) == static_cast<uint32_t>(http2::Error::Anulado)) {
                ++cortados;
            }
            if (x->tipo == http2::kGoaway) adios = x;
        }
        const auto tardo = chrono::steady_clock::now() - empezo;
        COMPRUEBA(cortados == 2, "H2-052: los dos flujos sin crédito se cortan con CANCEL");
        COMPRUEBA(adios && http2::entero32(adios->carga, 4) == 0,
                  "H2-053: y después el silencio se despide con GOAWAY NO_ERROR");
        COMPRUEBA(tardo < 2s, "dentro de los dos plazos");
        COMPRUEBA(esperar(*acabo, 2s), "y los hilos que esperaban ventana terminan");
        COMPRUEBA(llamadas == 2, "los dos flujos se habían atendido");
    }
    hilo.join();
}

PRUEBA(h2_052_el_goteo_de_credito_no_reinicia_el_plazo) {
    auto [d, hilo, acabo] = en_marcha({.sin_avance = 30s, .escritura = 500ms, .inactividad = 30s},
                                      [](const Peticion&) {
                                          return Respuesta::texto(string(100, 'x'));
                                      });
    {
        prueba::Cliente c{d};
        c.abrir_h2(prueba::ajuste(0x4, 0));
        pedir(c, 1);
        atomic<bool> parar{false};
        thread goteo{[&] {
            while (!parar) {
                c.mandar(http2::Trama::ventana(1, 1));
                this_thread::sleep_for(50ms);
            }
        }};
        size_t datos = 0;
        optional<http2::Trama> corte;
        for (auto x = c.trama(); x && !corte; x = c.trama()) {
            if (x->tipo == http2::kData && x->flujo == 1) datos += x->carga.size();
            if (x->tipo == http2::kRstStream && x->flujo == 1) corte = x;
        }
        parar = true;
        goteo.join();
        COMPRUEBA(corte && http2::entero32(corte->carga, 0) ==
                               static_cast<uint32_t>(http2::Error::Anulado),
                  "H2-052: un octeto de crédito cada 50 ms no salva una trama en 500 ms");
        COMPRUEBA(datos > 0 && datos < 100, "H2-052: salió lo que cabía, y no la respuesta entera");
    }
    hilo.join();
}

PRUEBA(h2_053_los_ping_no_reinician_la_inactividad) {
    auto [d, hilo, acabo] = en_marcha({.sin_avance = 30s, .escritura = 30s, .inactividad = 300ms},
                                      [](const Peticion&) { return Respuesta::texto("hola"); });
    {
        prueba::Cliente c{d};
        c.abrir_h2();
        atomic<bool> parar{false};
        thread latido{[&] {
            while (!parar) {
                c.mandar(http2::Trama{http2::kPing, 0, 0, "12345678"});
                c.mandar(http2::Trama::ventana(0, 1));
                c.mandar(http2::Trama{http2::kSettings, 0, 0, ""});
                c.mandar(http2::Trama{http2::kPriority, 0, 3, string{"\0\0\0\0\x0f", 5}});
                this_thread::sleep_for(100ms);
            }
        }};
        const auto empezo = chrono::steady_clock::now();
        const auto adios = c.hasta(http2::kGoaway);
        const auto tardo = chrono::steady_clock::now() - empezo;
        parar = true;
        latido.join();
        COMPRUEBA(adios && http2::entero32(adios->carga, 4) == 0,
                  "H2-053: PING, WINDOW_UPDATE, SETTINGS y PRIORITY no son trabajo, y la conexión se despide");
        COMPRUEBA(tardo < 2s, "H2-053: dentro del plazo de inactividad");
        COMPRUEBA(tardo >= 225ms, "H2-053: y no antes");
    }
    hilo.join();
}

PRUEBA(h2_054_las_respuestas_en_vuelo_tienen_presupuesto) {
    auto [d, hilo, acabo] = en_marcha({.sin_avance = 30s, .escritura = 30s, .inactividad = 30s},
                                      grande());
    {
        prueba::Cliente c{d};
        c.abrir_h2(prueba::ajuste(0x4, 0));
        for (uint32_t id = 1; id < 20; id += 2) pedir(c, id);
        const auto adios = c.hasta(http2::kGoaway);
        COMPRUEBA(adios && http2::entero32(adios->carga, 4) ==
                               static_cast<uint32_t>(http2::Error::Calma),
                  "H2-054: 40 MiB construidos y sin salir pasan de los 32: ENHANCE_YOUR_CALM");
        COMPRUEBA(!c.trama(), "H2-054: y el servidor cierra su mitad");
    }
    COMPRUEBA(esperar(*acabo, 2s), "H2-054: la conexión suelta la memoria y los hilos");
    hilo.join();
}

PRUEBA(h2_054_una_respuesta_sola_pasa_aunque_supere_el_presupuesto) {
    auto [d, hilo, acabo] = en_marcha({.sin_avance = 30s, .escritura = 30s, .inactividad = 30s},
                                      grande(), false, {.en_vuelo = 1 << 20});
    {
        prueba::Cliente c{d};
        sin_freno(c);
        pedir(c, 1);
        size_t datos = 0;
        bool fin = false;
        for (auto x = c.trama(); x && !fin; x = c.trama()) {
            COMPRUEBA(x->tipo != http2::kGoaway, "H2-054: sin GOAWAY");
            if (x->tipo == http2::kData) datos += x->carga.size();
            fin = x->tipo == http2::kData && x->fin_flujo();
        }
        COMPRUEBA(fin && datos == size_t{4} << 20,
                  "H2-054: con nada más en vuelo, 4 MiB salen enteros con un presupuesto de 1 MiB");
    }
    hilo.join();
}

PRUEBA(h2_055_un_cuerpo_de_mas_recibe_413) {
    auto [d, hilo, acabo] = en_marcha({.sin_avance = 30s, .escritura = 30s, .inactividad = 30s},
                                      [](const Peticion& p) { return Respuesta::texto(p.cuerpo); },
                                      false, {.cuerpo = 100});
    {
        prueba::Cliente c{d};
        c.abrir_h2();
        auto post = prueba::get();
        post[0].second = "POST";
        c.mandar(http2::Trama{http2::kHeaders, http2::kFinCabeceras, 1, http2::codificar(post)});
        c.mandar(http2::Trama{http2::kData, 0, 1, string(60, 'x')});
        c.mandar(http2::Trama{http2::kData, 0, 1, string(60, 'x')});
        const auto r = c.hasta(http2::kHeaders);
        COMPRUEBA(r && r->flujo == 1 && prueba::estado(*r) == "413" && r->fin_flujo(),
                  "H2-055: pasar de 100 octetos de cuerpo es 413 y fin de flujo");
        const auto corte = c.hasta(http2::kRstStream);
        COMPRUEBA(corte && corte->flujo == 1 && http2::entero32(corte->carga, 0) == 0,
                  "H2-055: y RST_STREAM NO_ERROR para que deje de mandar");

        auto anunciada = post;
        anunciada.emplace_back("content-length", "1000");
        c.mandar(http2::Trama{http2::kHeaders, http2::kFinCabeceras, 3,
                              http2::codificar(anunciada)});
        const auto antes = c.hasta(http2::kHeaders);
        COMPRUEBA(antes && antes->flujo == 3 && prueba::estado(*antes) == "413",
                  "H2-055: un content-length de más es 413 antes de mandar nada");
    }
    hilo.join();
}

PRUEBA(un_manejador_lento_no_es_un_cliente_callado) {
    auto [d, hilo, acabo] = en_marcha({.sin_avance = 30s, .escritura = 30s, .inactividad = 200ms},
                                      [](const Peticion&) {
                                          this_thread::sleep_for(700ms);
                                          return Respuesta::texto("tarde");
                                      });
    {
        prueba::Cliente c{d};
        c.abrir_h2();
        pedir(c, 1);
        const auto r = c.hasta(http2::kHeaders);
        COMPRUEBA(r && prueba::estado(*r) == "200", "mientras se calcula, callar no es inactividad");
    }
    hilo.join();
}

PRUEBA(un_413_con_fin_de_flujo_devuelve_su_hueco) {
    auto [d, hilo, acabo] = en_marcha({.sin_avance = 30s, .escritura = 30s, .inactividad = 30s},
                                      [](const Peticion&) { return Respuesta::texto("hola"); },
                                      false, {.cuerpo = 10});
    {
        prueba::Cliente c{d};
        c.abrir_h2();
        auto post = prueba::get();
        post[0].second = "POST";
        for (uint32_t f = 1; f < 2 * 130; f += 2) {
            c.mandar(http2::Trama{http2::kHeaders, http2::kFinCabeceras, f, http2::codificar(post)});
            c.mandar(http2::Trama{http2::kData, http2::kFinFlujo, f, string(20, 'x')});
            c.hasta(http2::kRstStream);
        }
        c.mandar(http2::Trama{http2::kHeaders, http2::kFinCabeceras | http2::kFinFlujo, 301,
                              http2::codificar(prueba::get())});
        const auto r = c.hasta(http2::kHeaders);
        COMPRUEBA(r && r->flujo == 301 && prueba::estado(*r) == "200",
                  "ciento treinta cuerpos de más no agotan los flujos de la conexión");
    }
    hilo.join();
}


PRUEBA(los_cuerpos_a_medias_de_una_conexion_comparten_presupuesto) {
    auto [d, hilo, acabo] = en_marcha({.sin_avance = 30s, .escritura = 30s, .inactividad = 30s},
                                      [](const Peticion& p) { return Respuesta::texto(p.cuerpo); },
                                      false, {.en_vuelo = 100, .cuerpo = 80});
    {
        prueba::Cliente c{d};
        c.abrir_h2();
        auto post = prueba::get();
        post[0].second = "POST";
        for (uint32_t f : {1, 3}) {
            c.mandar(http2::Trama{http2::kHeaders, http2::kFinCabeceras, f, http2::codificar(post)});
            c.mandar(http2::Trama{http2::kData, 0, f, string(60, 'x')});
        }
        const auto r = c.hasta(http2::kHeaders);
        COMPRUEBA(r && r->flujo == 3 && prueba::estado(*r) == "413", "el que pasa el presupuesto recibe 413");
        c.mandar(http2::Trama{http2::kData, http2::kFinFlujo, 1, "x"});
        const auto otro = c.hasta(http2::kHeaders);
        COMPRUEBA(otro && otro->flujo == 1 && prueba::estado(*otro) == "200", "y el otro acaba bien");
    }
    hilo.join();
}


PRUEBA(rut_038_un_camino_con_barras_de_mas_no_esquiva_un_guardia) {
    const auto puerto = static_cast<unsigned short>(base() + 15'001);
    thread{[puerto] {
        (void)Servidor{}
            .get("/admin", [](const Contexto&) { return "secreto"; })
            .get("/libre", [](const Contexto&) { return "hola"; })
            .usar([](const Contexto& c, const Accion& sigue) {
                return c.peticion.camino().starts_with("/admin") ? Respuesta::codigo(403) : sigue(c);
            })
            .escuchar(puerto);
    }}.detach();
    for (const auto& [camino, espera] : {pair{"/admin", "403"}, {"/admin/", "403"}, {"//admin", "400"},
                                         {"admin", "400"}, {"/libre/", "200"}, {"/libre?a=//b", "200"}}) {
        prueba::Cliente uno{conectar(puerto)};
        uno.mandar(formato("GET {} HTTP/1.1\r\nHost: a\r\nConnection: close\r\n\r\n", camino));
        COMPRUEBA(uno.linea().starts_with(formato("HTTP/1.1 {}", espera)), camino);

        prueba::Cliente dos{conectar(puerto)};
        dos.abrir_h2();
        auto campos = prueba::get();
        for (auto& [nombre, valor] : campos) {
            if (nombre == ":path") valor = camino;
        }
        dos.mandar(http2::Trama{http2::kHeaders, http2::kFinCabeceras | http2::kFinFlujo, 1,
                                http2::codificar(campos)});
        const auto r = dos.hasta(http2::kHeaders);
        COMPRUEBA(r && prueba::estado(*r) == espera, camino);
    }
}

}

PRUEBAS_MAIN
