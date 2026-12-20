#include <netinet/in.h>
#include <signal.h>
#include <sys/socket.h>
#include <sys/wait.h>
#include <unistd.h>

#include <chrono>
#include <cstdio>
#include <cstdlib>
#include <string>
#include <string_view>
#include <thread>

#include "cero/formato.hpp"
#include "cero/http2/hpack.hpp"
#include "cero/http2/trama.hpp"
#include "cero/servidor.hpp"
#include "cliente_h2.hpp"
#include "prueba.hpp"

using namespace std;
using namespace cero;

namespace {

unsigned short base() { return static_cast<unsigned short>(31'500 + getpid() % 490); }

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

struct Hijo {
    pid_t pid;
    int errores;

    string mensaje() const {
        string todo;
        char trozo[512];
        for (auto n = read(errores, trozo, sizeof trozo); n > 0; n = read(errores, trozo, sizeof trozo)) {
            todo.append(trozo, static_cast<size_t>(n));
        }
        close(errores);
        return todo;
    }

    int codigo() const {
        int estado = 0;
        const auto hasta = chrono::steady_clock::now() + 5s;
        while (waitpid(pid, &estado, WNOHANG) == 0) {
            if (chrono::steady_clock::now() > hasta) kill(pid, SIGKILL);
            this_thread::sleep_for(10ms);
        }
        return WIFEXITED(estado) ? WEXITSTATUS(estado) : -1;
    }
};

template <class F>
Hijo lanzar(F f) {
    int tubo[2];
    (void)pipe(tubo);
    fflush(stdout);
    const auto pid = fork();
    if (pid < 0) abort();
    if (pid == 0) {
        dup2(tubo[1], STDERR_FILENO);
        close(tubo[0]);
        close(tubo[1]);
        _Exit(f());
    }
    close(tubo[1]);
    return {pid, tubo[0]};
}

}

PRUEBA(http_031_un_puerto_que_no_vale_no_arranca) {
    for (const auto* malo : {"", "abc", "0", "65536", "-1", "+8080", " 8080", "8080 ", "80a", "٨٠٨٠"}) {
        const auto hijo = lanzar([malo] {
            alarm(3);
            setenv("PUERTO", malo, 1);
            return Servidor{}.escuchar();
        });
        COMPRUEBA(hijo.mensaje().contains("PUERTO"), formato("HTTP-031: «{}» se explica nombrando PUERTO", malo));
        COMPRUEBA(hijo.codigo() == 1, formato("HTTP-031: «{}» no arranca", malo));
    }
}

PRUEBA(http_031_sin_argumento_escucha_en_puerto) {
    const auto puerto = base();
    const auto hijo = lanzar([puerto] {
        setenv("PUERTO", to_string(puerto).c_str(), 1);
        return Servidor{}.escuchar();
    });
    const int d = conectar(puerto);
    COMPRUEBA(d >= 0, "HTTP-031: escuchar() sin puerto escucha en el de PUERTO");
    close(d);
    kill(hijo.pid, SIGKILL);
    (void)hijo.codigo();
    close(hijo.errores);
}

namespace {

Hijo servidor(unsigned short puerto, chrono::milliseconds apagado = 10s) {
    return lanzar([=] {
        return Servidor{}
            .get("/", [](const Contexto&) { return "hola\n"; })
            .get("/lenta", [](const Contexto&) { this_thread::sleep_for(600ms); return "lenta\n"; })
            .get("/eterna", [](const Contexto&) { this_thread::sleep_for(20s); return "eterna\n"; })
            .post("/eco", [](const Contexto& c) { return c.peticion.cuerpo; })
            .plazos({.apagado = apagado})
            .escuchar(puerto);
    });
}

void parar(const Hijo& hijo) {
    this_thread::sleep_for(200ms);
    kill(hijo.pid, SIGTERM);
    this_thread::sleep_for(200ms);
}

string hasta_el_final(prueba::Cliente& c) {
    string todo;
    for (auto l = c.linea(); !l.empty(); l = c.linea()) todo += l + "\n";
    return todo;
}

}

PRUEBA(http_032_sigterm_termina_lo_empezado_y_sale_con_0) {
    const auto puerto = static_cast<unsigned short>(base() + 1);
    const auto hijo = servidor(puerto);
    {
        prueba::Cliente ociosa{conectar(puerto)};
        prueba::Cliente muda{conectar(puerto)};
        prueba::Cliente subida{conectar(puerto)};
        prueba::Cliente lenta{conectar(puerto)};
        ociosa.mandar("GET / HTTP/1.1\r\nHost: a\r\n\r\n");
        subida.mandar("POST /eco HTTP/1.1\r\nHost: a\r\nContent-Length: 8\r\n\r\nhola");
        lenta.mandar("GET /lenta HTTP/1.1\r\nHost: a\r\n\r\n");
        parar(hijo);
        COMPRUEBA(conectar_una_vez(puerto) < 0, "HTTP-032: deja de aceptar");
        COMPRUEBA(hasta_el_final(ociosa).ends_with("hola\n"), "HTTP-032: la conexión ociosa se cierra");
        COMPRUEBA(hasta_el_final(muda).empty(), "HTTP-032: y la que no pidió nada también");
        subida.mandar("mundo"sv.substr(0, 4));
        const auto eco = hasta_el_final(subida);
        COMPRUEBA(eco.contains("holamund") && eco.contains("Connection: close"),
                  "HTTP-032: el cuerpo a medias se termina de leer y se contesta");
        COMPRUEBA(hasta_el_final(lenta).contains("lenta\n"), "HTTP-032: la acción en marcha termina");
    }
    COMPRUEBA(hijo.codigo() == 0, "HTTP-032: sale con 0");
    close(hijo.errores);
}

PRUEBA(http_032_en_h2_termina_los_flujos_abiertos_y_rechaza_los_nuevos) {
    const auto puerto = static_cast<unsigned short>(base() + 2);
    const auto hijo = servidor(puerto);
    {
        prueba::Cliente ociosa{conectar(puerto)};
        ociosa.abrir_h2();
        prueba::Cliente c{conectar(puerto)};
        c.abrir_h2();
        auto pedido = prueba::get();
        pedido[0].second = "POST";
        pedido[2].second = "/eco";
        const auto cabeceras = http2::codificar(pedido);
        c.mandar(http2::Trama{http2::kHeaders, http2::kFinCabeceras, 1, cabeceras});
        c.mandar(http2::Trama{http2::kData, 0, 1, "hola"});
        parar(hijo);
        COMPRUEBA(ociosa.hasta(http2::kGoaway) && !ociosa.trama(), "HTTP-032: la ociosa recibe GOAWAY y se cierra");
        const auto adios = c.hasta(http2::kGoaway);
        COMPRUEBA(adios && http2::entero32(adios->carga, 0) == 1 && http2::entero32(adios->carga, 4) == 0,
                  "HTTP-032: GOAWAY NO_ERROR con el último flujo admitido");
        c.mandar(http2::Trama{http2::kHeaders, http2::kFinCabeceras | http2::kFinFlujo, 3, cabeceras});
        const auto corte = c.hasta(http2::kRstStream);
        COMPRUEBA(corte && corte->flujo == 3 && http2::entero32(corte->carga, 0) == 7,
                  "HTTP-032: el flujo nuevo se rechaza con REFUSED_STREAM");
        c.mandar(http2::Trama{http2::kData, http2::kFinFlujo, 1, "mundo"});
        const auto datos = c.hasta(http2::kData);
        COMPRUEBA(datos && datos->flujo == 1 && datos->carga == "holamundo", "HTTP-032: el flujo abierto termina");
    }
    COMPRUEBA(hijo.codigo() == 0, "HTTP-032: sale con 0");
    close(hijo.errores);
}

PRUEBA(http_032_pasado_el_margen_sale_con_0_aunque_quede_una_accion) {
    const auto puerto = static_cast<unsigned short>(base() + 3);
    const auto hijo = servidor(puerto, 500ms);
    prueba::Cliente c{conectar(puerto)};
    c.mandar("GET /eterna HTTP/1.1\r\nHost: a\r\n\r\n");
    const auto empezo = chrono::steady_clock::now();
    parar(hijo);
    COMPRUEBA(hijo.codigo() == 0, "HTTP-032: sale con 0");
    const auto tardo = chrono::steady_clock::now() - empezo;
    COMPRUEBA(tardo >= 600ms && tardo < 3s, "HTTP-032: al agotarse el margen, y no antes");
    close(hijo.errores);
}

PRUEBAS_MAIN
