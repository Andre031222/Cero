#include "cero/parada.hpp"

#include <fcntl.h>
#include <signal.h>
#include <unistd.h>

#include <atomic>
#include <cerrno>

using namespace std;

namespace cero {
namespace {

atomic<bool> pedida{false};
atomic<int> lectura{-1};
atomic<int> escritura{-1};
static_assert(atomic<bool>::is_always_lock_free && atomic<int>::is_always_lock_free);

extern "C" void anotar(int) {
    const int antes = errno;
    pedida = true;
    [[maybe_unused]] const auto escritos = write(escritura, "", 1);
    errno = antes;
}

bool instalar() {
    int tubo[2];
    if (pipe(tubo) != 0) return false;
    for (const int d : tubo) fcntl(d, F_SETFD, FD_CLOEXEC);
    fcntl(tubo[1], F_SETFL, O_NONBLOCK);
    lectura = tubo[0];
    escritura = tubo[1];
    struct sigaction accion{};
    accion.sa_handler = anotar;
    accion.sa_flags = SA_RESTART;
    sigemptyset(&accion.sa_mask);
    return sigaction(SIGTERM, &accion, nullptr) == 0;
}

}

bool atender_sigterm() {
    static const bool instalada = instalar();
    return instalada;
}

bool parada_pedida() { return pedida; }

int aviso_de_parada() { return lectura; }

}
