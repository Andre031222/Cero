#include <netinet/in.h>
#include <signal.h>
#include <sys/socket.h>
#include <sys/wait.h>
#include <unistd.h>

#include <chrono>
#include <cstdio>
#include <cstdlib>
#include <string>
#include <thread>

#include "cero/formato.hpp"
#include "cero/servidor.hpp"
#include "cliente_h2.hpp"
#include "prueba.hpp"

using namespace std;
using namespace cero;

namespace {

unsigned short base() { return static_cast<unsigned short>(47'500 + getpid() % 490); }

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

PRUEBAS_MAIN
