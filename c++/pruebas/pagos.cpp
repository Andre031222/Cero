#include <atomic>
#include <chrono>
#include <cmath>
#include <ctime>
#include <memory>
#include <stdexcept>
#include <string>
#include <string_view>
#include <thread>
#include <utility>
#include <vector>

#include "cero/cripto.hpp"
#include "cero/pagos.hpp"
#include "cero/servidor.hpp"
#include "prueba.hpp"

using namespace std;
using namespace cero;

namespace {

constexpr string_view kSecreto = "secreto-de-prueba-de-pagos";

long long ahora() { return static_cast<long long>(time(nullptr)); }

string firma(long long t, string_view cuerpo, string_view secreto = kSecreto) {
    return "t=" + to_string(t) + ",v1=" + hex(hmac_sha256(secreto, to_string(t) + "." + string{cuerpo}));
}

Peticion pedir(string metodo, string destino, vector<pair<string, string>> cabeceras, string cuerpo = {}) {
    Peticion p{std::move(metodo), std::move(destino), "HTTP/1.1", {}, std::move(cuerpo), {}};
    p.anadir("host", "x");
    for (auto& [n, v] : cabeceras) p.anadir(minuscula(n), std::move(v));
    return p;
}

Peticion aviso(string cuerpo, optional<string> valor = nullopt) {
    const auto f = valor.value_or(firma(ahora(), cuerpo));
    return pedir("POST", "/aviso", {{"firma", f}}, std::move(cuerpo));
}

Peticion cobro(optional<string> clave, string cuerpo = R"({"monto":10})", string quien = "Bearer a") {
    vector<pair<string, string>> c{{"authorization", std::move(quien)}};
    if (clave) c.emplace_back("idempotency-key", *clave);
    return pedir("POST", "/cobro", std::move(c), std::move(cuerpo));
}

bool tiene(const Respuesta& r, string_view nombre) {
    for (const auto& [n, v] : r.extra)
        if (minuscula(n) == minuscula(nombre)) return true;
    return false;
}

struct Banco {
    shared_ptr<atomic<int>> veces = make_shared<atomic<int>>(0);
    Servidor s;

    explicit Banco(shared_ptr<Claves> claves = make_shared<ClavesEnMemoria>())
        : s(armar(veces, std::move(claves))) {}

    static Servidor armar(shared_ptr<atomic<int>> veces, shared_ptr<Claves> claves) {
        const auto correr = [veces](const Contexto& c) -> Json {
            const auto cuerpo = c.cuerpo_json();
            ++*veces;
            if (const auto* e = cuerpo.get("espera")) this_thread::sleep_for(chrono::milliseconds{e->entero().value_or(0)});
            if (const auto* f = cuerpo.get("falla"); f && f->booleano().value_or(false)) throw runtime_error("falló");
            if (const auto* f = cuerpo.get("caida"); f && f->booleano().value_or(false)) throw Fallo{503, "no"};
            if (const auto* f = cuerpo.get("rechaza"); f && f->booleano().value_or(false)) throw Fallo{403, "no"};
            if (const auto* f = cuerpo.get("nan"); f && f->booleano().value_or(false)) return Objeto{{"x", NAN}};
            if (const auto* f = cuerpo.get("grande"); f && f->booleano().value_or(false)) return string(kMaxGuardada + 1, 'x');
            return Objeto{{"veces", veces->load()}};
        };
        return Servidor{}
            .aviso("/aviso", string{kSecreto}, correr)
            .aviso("/avisos/{proveedor}", string{kSecreto}, correr, Firmado{"Stripe-Signature", 300s, 64})
            .post("/cobro", correr)
            .patch("/cobro", correr)
            .get("/cuenta", [](const Contexto&) { return "cuenta"; })
            .post("/sesion", [veces](const Contexto& c) {
                ++*veces;
                c.abrir_sesion();
                return "hecho";
            })
            .csrf({"/cobro", "/sesion"})
            .idempotente(std::move(claves));
    }

    Respuesta operator()(const Peticion& p) const { return s.responder(p); }
};

PRUEBA(pag_001_y_pag_005_sin_firma_valida_la_accion_no_corre) {
    Banco b;
    COMPRUEBA(b(aviso(R"({"id":1})")).estado == 200, "PAG-001: firmado y vigente pasa");
    const auto mala = b(aviso(R"({"id":2})", "t=" + to_string(ahora()) + ",v1=" + string(64, '0')));
    COMPRUEBA(mala.estado == 401, "PAG-005: firma que no coincide");
    COMPRUEBA(tiene(mala, "WWW-Authenticate"), "PAG-005: con WWW-Authenticate");
    auto alterado = aviso(R"({"id":3})");
    alterado.cuerpo = R"({"id":4})";
    COMPRUEBA(b(alterado).estado == 401, "PAG-005: un octeto cambiado");
    COMPRUEBA(*b.veces == 1, "PAG-001: la acción solo vio el auténtico");
}

PRUEBA(pag_002_se_firma_el_cuerpo_crudo) {
    Banco b;
    COMPRUEBA(b(aviso("{ \"b\" :1,\t\"a\":\"\\u00e9\" }")).estado == 200, "PAG-002");
}

PRUEBA(pag_003_un_aviso_en_trozos_verifica_igual) {
    const string cuerpo = R"({"id":"trozos"})";
    const auto texto = "POST /aviso HTTP/1.1\r\nHost: x\r\nFirma: " + firma(ahora(), cuerpo) +
                       "\r\nTransfer-Encoding: chunked\r\n\r\n5\r\n" + cuerpo.substr(0, 5) + "\r\n" +
                       formato("{:x}", cuerpo.size() - 5) + "\r\n" + cuerpo.substr(5) + "\r\n0\r\n\r\n";
    DesdeTexto lector{texto};
    const auto p = leer(lector);
    Banco b;
    COMPRUEBA(p && b(*p).estado == 200, "PAG-003");
}

PRUEBA(pag_004_sin_cabecera_o_con_dos_es_400) {
    Banco b;
    const string cuerpo = R"({"id":5})";
    COMPRUEBA(b(pedir("POST", "/aviso", {}, cuerpo)).estado == 400, "PAG-004: sin cabecera");
    COMPRUEBA(b(aviso(cuerpo, "basura")).estado == 400, "PAG-004: ilegible");
    COMPRUEBA(b(aviso(cuerpo, "t=12x,v1=00")).estado == 400, "PAG-004: t con letras");
    const auto f = firma(ahora(), cuerpo);
    COMPRUEBA(b(pedir("POST", "/aviso", {{"firma", f}, {"firma", "v1=00"}}, cuerpo)).estado == 400,
              "PAG-004: dos cabeceras, aunque se junten");
    COMPRUEBA(*b.veces == 0, "PAG-004: la acción no corrió");
}

PRUEBA(pag_006_basta_un_v1) {
    Banco b;
    const string cuerpo = R"({"id":6})";
    const auto t = ahora();
    const auto buena = firma(t, cuerpo).substr(firma(t, cuerpo).find("v1="));
    COMPRUEBA(b(aviso(cuerpo, "t=" + to_string(t) + ",v1=" + string(64, '0') + ",v0=00," + buena)).estado == 200,
              "PAG-006");
}

PRUEBA(pag_007_la_comparacion_es_de_octetos_y_de_tiempo_constante) {
    COMPRUEBA(!iguales_en_tiempo_constante(string(32, 'a'), string(31, 'a')), "PAG-007: largo distinto");
    COMPRUEBA(de_hex("AbCd") == string{"\xab\xcd"}, "PAG-007: se decodifica el hexadecimal");
    COMPRUEBA(!de_hex("zz") && !de_hex("abc"), "PAG-007: hexadecimal roto no compara");
}

PRUEBA(pag_008_fuera_de_tolerancia_es_401) {
    Banco b;
    const string cuerpo = R"({"id":8})";
    COMPRUEBA(b(aviso(cuerpo, firma(ahora() - 600, cuerpo))).estado == 401, "PAG-008: vieja");
    COMPRUEBA(b(aviso(cuerpo, firma(ahora() + 600, cuerpo))).estado == 401, "PAG-008: futura");
    COMPRUEBA(b(aviso(cuerpo, firma(ahora() - 240, cuerpo))).estado == 200, "PAG-008: dentro");
}

PRUEBA(pag_009_la_repeticion_no_vuelve_a_correr) {
    Banco b;
    const string cuerpo = R"({"id":9})";
    const auto f = firma(ahora(), cuerpo);
    COMPRUEBA(b(aviso(cuerpo, f)).estado == 200, "PAG-009: primero");
    const auto otra = b(aviso(cuerpo, f));
    COMPRUEBA(otra.estado >= 200 && otra.estado < 300, "PAG-009: repetido, 2xx");
    COMPRUEBA(*b.veces == 1, "PAG-009: una vez");
}

PRUEBA(pag_009_el_duplicado_en_curso_recibe_409) {
    Banco b;
    const string cuerpo = R"({"id":"lento","espera":600})";
    const auto f = firma(ahora(), cuerpo);
    unsigned primero = 0;
    thread h{[&] { primero = b(aviso(cuerpo, f)).estado; }};
    this_thread::sleep_for(200ms);
    const auto duplicado = b(aviso(cuerpo, f)).estado;
    h.join();
    COMPRUEBA(primero == 200 && duplicado == 409, "PAG-009: 409 mientras corre");
    const string falla = R"({"id":"cae","falla":true})";
    const auto g = firma(ahora(), falla);
    COMPRUEBA(b(aviso(falla, g)).estado == 500, "PAG-009: el que falla");
    COMPRUEBA(b(aviso(falla, g)).estado == 500, "PAG-009: no cuenta como visto");
}

PRUEBA(pag_010_la_memoria_de_avisos_olvida_lo_vencido_pero_no_lo_en_curso) {
    Vistos v;
    COMPRUEBA(v.reservar("h") == Vistos::Estado::nuevo, "PAG-010");
    COMPRUEBA(v.reservar("h") == Vistos::Estado::en_curso, "PAG-009: en curso no vence");
    v.cerrar("h", 0s);
    COMPRUEBA(v.reservar("h") == Vistos::Estado::nuevo, "PAG-010: visto y vencido, se olvida");
    v.cerrar("h", 60s);
    COMPRUEBA(v.reservar("h") == Vistos::Estado::visto, "PAG-009: visto y vigente");
    v.cerrar("h", nullopt);
    COMPRUEBA(v.reservar("h") == Vistos::Estado::visto, "PAG-009: cerrar no toca lo que ya no está en curso");
}

PRUEBA(pag_011_el_tope_vale_por_patron_y_antes_de_leer) {
    Banco b;
    const string grande(100, ' ');
    const auto t = ahora();
    const auto p = pedir("POST", "/avisos/stripe", {{"stripe-signature", firma(t, "{}" + grande)}}, "{}" + grande);
    COMPRUEBA(b(p).estado == 413, "PAG-011: por patrón");
    const string cuerpo(2 << 20, 'a');
    COMPRUEBA(b(aviso(cuerpo)).estado == 413, "PAG-011: más de 1 MiB");
    DesdeTexto lector{"POST /aviso HTTP/1.1\r\nHost: x\r\nContent-Length: 1048577\r\n\r\n"};
    const auto leido = leer(lector, [](const Peticion&) { return size_t{1} << 20; });
    COMPRUEBA(!leido && leido.error() == Rechazo::CuerpoGrande, "PAG-011: sin esperar el cuerpo");
}

PRUEBA(pag_012_firmado_pero_no_json) {
    Banco b;
    COMPRUEBA(b(aviso("tipo=pago")).estado == 400, "PAG-012");
    COMPRUEBA(*b.veces == 0, "PAG-012: sin acción");
}

PRUEBA(pag_013_la_accion_que_falla_da_500_y_se_reintenta) {
    Banco b;
    const string cuerpo = R"({"falla":true})";
    const auto f = firma(ahora(), cuerpo);
    COMPRUEBA(b(aviso(cuerpo, f)).estado == 500 && b(aviso(cuerpo, f)).estado == 500, "PAG-013");
    COMPRUEBA(*b.veces == 2, "PAG-013: el reintento corre");
}

PRUEBA(pag_013_un_2xx_que_no_se_puede_enviar_no_cuenta_como_visto) {
    auto veces = make_shared<atomic<int>>(0);
    const auto s = Servidor{}.aviso("/aviso", string{kSecreto}, [veces](const Contexto& c) -> Respuesta {
        ++*veces;
        if (c.cuerpo_json().get("estado")) return Respuesta::codigo(999);
        return Respuesta::texto("ok").cabecera("X-Mala", "a\r\nb");
    });
    for (const string cuerpo : {R"({"cabecera":1})", R"({"estado":1})"}) {
        const auto antes = veces->load();
        const auto f = firma(ahora(), cuerpo);
        const auto a = s.responder(aviso(cuerpo, f)).estado;
        const auto b = s.responder(aviso(cuerpo, f)).estado;
        COMPRUEBA(a == 500 && b == 500 && *veces == antes + 2,
                  formato("PAG-013: {}: {} y {}, {} veces", cuerpo, a, b, *veces - antes));
    }
}

PRUEBA(pag_014_sin_csrf_ni_set_cookie) {
    Banco b;
    const auto r = b(aviso(R"({"id":14})"));
    COMPRUEBA(r.estado == 200 && !tiene(r, "Set-Cookie"), "PAG-014");
}

PRUEBA(pag_015_un_secreto_corto_falla_al_arrancar) {
    const auto s = Servidor{}.aviso("/a", "corto", [](const Contexto&) { return "x"; });
    COMPRUEBA(s.escuchar(54999) == 1, "PAG-015: no arranca");
    const auto mal = Servidor{}.aviso("/a", string{kSecreto}, [](const Contexto&) { return "x"; },
                                      Firmado{"Mal Nombre", 300s, 1 << 20});
    COMPRUEBA(mal.escuchar(54999) == 1, "PAG-015: la cabecera tiene que ser un token");
}

PRUEBA(pag_016_y_pag_029_los_401_no_dan_pistas) {
    Banco b;
    const string cuerpo = R"({"id":16})";
    const auto t = ahora();
    const auto esperada = firma(t, cuerpo).substr(firma(t, cuerpo).find("v1=") + 3);
    const auto uno = b(aviso(cuerpo, "t=" + to_string(t) + ",v1=" + string(64, '0')));
    const auto dos = b(aviso(cuerpo, firma(t - 900, cuerpo)));
    COMPRUEBA(uno.estado == 401 && dos.estado == 401 && uno.cuerpo == dos.cuerpo, "PAG-016: dicen lo mismo");
    COMPRUEBA(!uno.cuerpo.contains(esperada) && !uno.cuerpo.contains(kSecreto), "PAG-016 y PAG-029");
    const auto falla = b(aviso(R"({"falla":true})"));
    COMPRUEBA(!falla.cuerpo.contains(kSecreto), "PAG-029: tampoco cuando la acción falla");
}

PRUEBA(pag_017_y_pag_018_metodos_seguros_y_sin_clave) {
    Banco b;
    COMPRUEBA(b(pedir("GET", "/cuenta", {{"idempotency-key", "no vale"}})).estado == 200, "PAG-017");
    COMPRUEBA(b(cobro(nullopt)).estado == 200 && b(cobro(nullopt)).estado == 200, "PAG-018");
    COMPRUEBA(*b.veces == 2, "PAG-018: corre cada vez");
}

PRUEBA(pag_019_claves_mal_formadas_son_400) {
    Banco b;
    for (const auto& k : {string{}, string(256, 'a'), string{"con espacio"}, string{"ñ"}, string{"a/b"}})
        COMPRUEBA(b(cobro(k)).estado == 400, "PAG-019: " + k.substr(0, 20));
    auto dos = cobro("una");
    dos.anadir("idempotency-key", "una");
    COMPRUEBA(b(dos).estado == 400, "PAG-019: repetida");
    COMPRUEBA(*b.veces == 0, "PAG-019: sin acción");
    COMPRUEBA(b(cobro(string(255, 'a'))).estado == 200, "PAG-019: 255 vale");
    const auto con = b(cobro("\"comillas\""));
    const auto sin = b(cobro("comillas"));
    COMPRUEBA(con.cuerpo == sin.cuerpo && tiene(sin, "Idempotent-Replayed"), "PAG-019: comillas, misma clave");
}

PRUEBA(pag_020_la_misma_clave_repite_la_respuesta) {
    Banco b;
    const auto a = b(cobro("k20"));
    const auto c = b(cobro("k20"));
    COMPRUEBA(!tiene(a, "Idempotent-Replayed") && tiene(c, "Idempotent-Replayed"), "PAG-020: solo la segunda");
    COMPRUEBA(a.estado == c.estado && a.cuerpo == c.cuerpo && a.tipo == c.tipo, "PAG-020: la misma");
    COMPRUEBA(*b.veces == 1, "PAG-020: una vez");
}

PRUEBA(pag_021_otra_huella_es_422) {
    Banco b;
    const auto a = b(cobro("k21"));
    COMPRUEBA(b(cobro("k21", R"({"monto":11})")).estado == 422, "PAG-021");
    COMPRUEBA(b(cobro("k21")).cuerpo == a.cuerpo, "PAG-021: lo guardado sigue");
    auto q = cobro("k21b");
    q.destino = "/cobro?a=1";
    auto r = cobro("k21b");
    r.destino = "/cobro%3Fa=1";
    COMPRUEBA(huella_de(q) != huella_de(r), "PAG-021: sin ambigüedad entre camino y consulta");
}

PRUEBA(pag_022_en_paralelo_una_sola_vez) {
    Banco b;
    const string cuerpo = R"({"espera":600})";
    unsigned primero = 0;
    thread h{[&] { primero = b(cobro("k22", cuerpo)).estado; }};
    this_thread::sleep_for(200ms);
    const auto otra = b(cobro("k22", cuerpo)).estado;
    h.join();
    COMPRUEBA(primero == 200 && otra == 409 && *b.veces == 1, "PAG-022");
}

PRUEBA(pag_023_la_identidad_separa_claves) {
    Banco b;
    COMPRUEBA(b(cobro("k23", R"({"monto":1})", "Bearer a")).cuerpo != b(cobro("k23", R"({"monto":1})", "Bearer b")).cuerpo,
              "PAG-023: otro Authorization");
    auto una = cobro("k23c");
    una.anadir("cookie", "preferencia=1");
    una.anadir("cookie", "cero_sid=uno");
    auto otra = cobro("k23c");
    otra.anadir("cookie", "preferencia=1");
    otra.anadir("cookie", "cero_sid=dos");
    COMPRUEBA(una.cabecera("cookie") == "preferencia=1; cero_sid=uno", "PAG-023: las cookies se unen con «; »");
    COMPRUEBA(identidad_de(una, "k") != identidad_de(otra, "k"), "PAG-023: cookies partidas");
}

PRUEBA(pag_024_si_la_accion_empezo_la_clave_se_gasto) {
    Banco b;
    int corridas = 0;
    for (const auto& [cuerpo, estado] : vector<pair<string, unsigned>>{
             {R"({"falla":true})", 500}, {R"({"caida":true})", 503}, {R"({"rechaza":true})", 403}}) {
        const auto primera = b(cobro("k24" + cuerpo.substr(2, 5), cuerpo));
        const auto segunda = b(cobro("k24" + cuerpo.substr(2, 5), cuerpo));
        COMPRUEBA(primera.estado == estado && segunda.estado == estado && primera.cuerpo == segunda.cuerpo &&
                      !tiene(primera, "Idempotent-Replayed") && tiene(segunda, "Idempotent-Replayed") &&
                      *b.veces == ++corridas,
                  formato("PAG-024: {}: {} y {}, {} veces", cuerpo, primera.estado, segunda.estado, b.veces->load()));
    }
    COMPRUEBA(b(cobro("k24c", "{roto")).estado == 400 && tiene(b(cobro("k24c", "{roto")), "Idempotent-Replayed"),
              "PAG-024: el 400 del JSON es de la acción");
}

PRUEBA(pag_020_una_redireccion_se_repite_con_su_location) {
    const auto s = Servidor{}.post("/cobro", [](const Contexto&) { return Respuesta::redirigir("/recibo"); }).idempotente();
    s.responder(cobro("k20r"));
    const auto r = s.responder(cobro("k20r"));
    COMPRUEBA(r.estado == 302 && tiene(r, "Location") && tiene(r, "Idempotent-Replayed"), "PAG-020");
}

string ficha(const Reserva& r) { return get<Nueva>(r).ficha; }

bool en_curso(const Reserva& r) {
    const auto* a = get_if<Anterior>(&r);
    return a != nullptr && a->en_curso;
}

PRUEBA(pag_025_pasada_la_retencion_la_clave_es_nueva) {
    ClavesEnMemoria c{10, 64 << 20, 0s};
    const auto f = ficha(c.reservar("k", "h"));
    c.cerrar("k", f, Respuesta::texto("ok"));
    COMPRUEBA(holds_alternative<Nueva>(c.reservar("k", "h")), "PAG-025");
}

PRUEBA(pag_026_reservar_es_insertar_si_no_existe_y_solo_se_toca_la_propia) {
    ClavesEnMemoria c{10, 64 << 20, 0s};
    const auto primera = ficha(c.reservar("k", "h"));
    COMPRUEBA(en_curso(c.reservar("k", "h")), "PAG-026: insertar si no existe");
    c.cerrar("k", primera, nullopt);
    const auto segunda = ficha(c.reservar("k", "h"));
    c.cerrar("k", primera, Respuesta::texto("tarde"));
    COMPRUEBA(en_curso(c.reservar("k", "h")), "PAG-026: la que termina tarde no pisa la nueva");
    c.cerrar("k", segunda, nullopt);
    COMPRUEBA(holds_alternative<Nueva>(c.reservar("k", "h")), "PAG-026: la propia sí");
}

PRUEBA(pag_026_la_marca_en_curso_no_caduca_con_la_accion_corriendo) {
    auto veces = make_shared<atomic<int>>(0);
    const auto s = Servidor{}
                       .post("/cobro", [veces](const Contexto&) {
                           ++*veces;
                           this_thread::sleep_for(600ms);
                           return "hecho";
                       })
                       .plazos(Plazos{50ms, 50ms, 50ms, 50ms})
                       .idempotente();
    thread h{[&] { s.responder(cobro("k26")); }};
    this_thread::sleep_for(300ms);
    const auto otra = s.responder(cobro("k26")).estado;
    h.join();
    COMPRUEBA(otra == 409 && *veces == 1, formato("PAG-026: más allá de todo plazo, {} y {} cobros", otra, veces->load()));
}

class Arrendadas final : public Claves {
public:
    Reserva reservar(const string& clave, const string& huella) override {
        const lock_guard tomado{m_};
        const auto ahora = chrono::steady_clock::now();
        if (const auto i = e_.find(clave); i != e_.end() && (!i->second.en_curso || i->second.vence > ahora))
            return Anterior{i->second.huella, i->second.en_curso, i->second.respuesta};
        const auto f = to_string(++n_);
        e_.insert_or_assign(clave, E{huella, f, true, ahora + arriendo_, nullopt});
        return Nueva{f};
    }
    void cerrar(const string& clave, const string& f, optional<Respuesta> r) override {
        const lock_guard tomado{m_};
        if (const auto i = e_.find(clave); i != e_.end() && i->second.ficha == f) {
            i->second.en_curso = false;
            i->second.respuesta = std::move(r);
        }
    }
    optional<chrono::milliseconds> arriendo() const override { return arriendo_; }
    void renovar(const string& clave, const string& f) override {
        const lock_guard tomado{m_};
        if (const auto i = e_.find(clave); i != e_.end() && i->second.ficha == f)
            i->second.vence = chrono::steady_clock::now() + arriendo_;
    }

private:
    struct E {
        string huella;
        string ficha;
        bool en_curso;
        chrono::steady_clock::time_point vence;
        optional<Respuesta> respuesta;
    };
    mutex m_;
    PorNombre<E> e_;
    int n_ = 0;
    chrono::milliseconds arriendo_{100};
};

PRUEBA(pag_026_un_almacen_compartido_renueva_el_arriendo_mientras_corre) {
    Banco b{make_shared<Arrendadas>()};
    const string cuerpo = R"({"espera":600})";
    thread h{[&] { b(cobro("k26c", cuerpo)); }};
    this_thread::sleep_for(350ms);
    const auto otra = b(cobro("k26c", cuerpo)).estado;
    h.join();
    COMPRUEBA(otra == 409 && *b.veces == 1, formato("PAG-026: con arriendo de 100 ms, {} y {} cobros", otra, b.veces->load()));
}

PRUEBA(pag_027_lleno_es_503_antes_de_la_accion) {
    Banco b{make_shared<ClavesEnMemoria>(1)};
    COMPRUEBA(b(cobro("k27a")).estado == 200, "PAG-027: cabe una");
    const auto r = b(cobro("k27b"));
    COMPRUEBA(r.estado == 503 && tiene(r, "Retry-After") && *b.veces == 1, "PAG-027: 503 sin acción");
    COMPRUEBA(tiene(b(cobro("k27a")), "Idempotent-Replayed"), "PAG-027: no olvida la que vale");
    Banco poco{make_shared<ClavesEnMemoria>(100, kMaxGuardada)};
    COMPRUEBA(poco(cobro("k27c")).estado == 503, "PAG-027: también por octetos");
}

PRUEBA(pag_027_lo_en_vuelo_y_las_cabeceras_cuentan_en_los_octetos) {
    ClavesEnMemoria vuelo;
    int caben = 0;
    while (caben < 5000 && holds_alternative<Nueva>(vuelo.reservar(formato("{:064}", caben), string(64, 'h')))) ++caben;
    COMPRUEBA(caben >= 4000 && caben < 4096, formato("PAG-027: caben {} en vuelo", caben));
    ClavesEnMemoria cabeceras{10, kMaxGuardada * 2};
    auto r = Respuesta::texto("corto");
    r.extra.emplace_back("X-Grande", string(kMaxGuardada, 'x'));
    cabeceras.cerrar("a", ficha(cabeceras.reservar("a", "h")), r);
    COMPRUEBA(holds_alternative<Lleno>(cabeceras.reservar("b", "h")), "PAG-027: las cabeceras pesan");
}

class Rotas final : public Claves {
public:
    explicit Rotas(bool al_reservar) : al_reservar_(al_reservar) {}
    Reserva reservar(const string&, const string&) override {
        if (al_reservar_) throw runtime_error("sin conexión");
        return Nueva{"1"};
    }
    void cerrar(const string&, const string&, optional<Respuesta>) override { throw runtime_error("sin conexión"); }

private:
    bool al_reservar_;
};

PRUEBA(pag_027_un_almacen_que_falla_antes_da_503_y_despues_entrega) {
    Banco antes{make_shared<Rotas>(true)};
    const auto r = antes(cobro("k27r"));
    COMPRUEBA(r.estado == 503 && tiene(r, "Retry-After") && *antes.veces == 0, "PAG-027: antes de la acción, 503");
    Banco despues{make_shared<Rotas>(false)};
    COMPRUEBA(despues(cobro("k27s")).estado == 200 && *despues.veces == 1, "PAG-027: después, la respuesta llega");
    bool anotado = false;
    for (const auto& l : despues.s.log().lineas()) anotado = anotado || l.contains("almacén de claves");
    COMPRUEBA(anotado, "PAG-027: y el fallo se anota");
}

PRUEBA(pag_028_ni_cabeceras_ni_cuerpos_en_el_log) {
    Banco b;
    b(aviso(R"({"id":"privado-28"})"));
    b(cobro("k28", R"({"falla":true,"tarjeta":"privado-28"})", "Bearer privado-28"));
    for (const auto& l : b.s.log().lineas()) {
        COMPRUEBA(!l.contains("privado-28") && !l.contains("v1="), "PAG-028: " + l);
    }
}

PRUEBA(pag_030_una_respuesta_que_no_cabe_no_se_guarda) {
    Banco b;
    COMPRUEBA(b(cobro("k30", R"({"grande":true})")).cuerpo.size() > kMaxGuardada, "PAG-030: se entrega");
    COMPRUEBA(b(cobro("k30", R"({"grande":true})")).estado == 409 && *b.veces == 1, "PAG-030: y queda usada");
    bool anotado = false;
    for (const auto& l : b.s.log().lineas()) anotado = anotado || l.contains("64 KiB");
    COMPRUEBA(anotado, "PAG-030: aviso en el log");
}

PRUEBA(pag_024_una_variable_leida_despues_de_cobrar_no_cobra_otra_vez) {
    auto veces = make_shared<atomic<int>>(0);
    const auto s = Servidor{}
                       .post("/cobro/{n}", [veces](const Contexto& c) {
                           ++*veces;
                           return Json{c.variable_como<int>("n")};
                       })
                       .idempotente();
    auto mal = cobro("k24e");
    mal.destino = "/cobro/x";
    COMPRUEBA(s.responder(mal).estado == 400, "PAG-024: 400");
    const auto otra = s.responder(mal);
    COMPRUEBA(otra.estado == 400 && tiene(otra, "Idempotent-Replayed") && *veces == 1,
              formato("PAG-024: {} cobros", veces->load()));
}

PRUEBA(pag_031_lo_que_cero_no_puede_formar_es_un_500_que_se_repite) {
    auto veces = make_shared<atomic<int>>(0);
    const auto s = Servidor{}
                       .post("/cobro", [veces](const Contexto& c) -> Respuesta {
                           ++*veces;
                           const auto& caso = c.peticion.cuerpo;
                           if (caso == "nan") return Respuesta::json(Json{NAN});
                           if (caso == "estado") return Respuesta::codigo(999);
                           if (caso == "detalle") throw Fallo{409, "ya cobrado", Json{NAN}};
                           return Respuesta::texto("ok").cabecera("X-Mala", "a\r\nb");
                       })
                       .idempotente();
    for (const string caso : {"nan", "estado", "detalle", "cabecera"}) {
        const auto antes = veces->load();
        const auto a = s.responder(cobro("k31-" + caso, caso));
        const auto b = s.responder(cobro("k31-" + caso, caso));
        COMPRUEBA(a.estado == 500 && b.estado == 500 && a.cuerpo == b.cuerpo && tiene(b, "Idempotent-Replayed") &&
                      *veces == antes + 1,
                  formato("PAG-031: {}: {} {} y {} {}", caso, a.estado, a.cuerpo, b.estado, b.cuerpo));
    }
}

PRUEBA(pag_030_el_tope_es_64_kib_con_cabeceras) {
    auto r = Respuesta::texto({});
    r.extra.emplace_back("X", "1234");
    r.cuerpo = string((size_t{64} << 10) - r.tipo.size() - 5, 'x');
    COMPRUEBA(para_guardar(r).has_value(), "PAG-030: 64 KiB justos se guardan");
    r.extra[0].second += "5";
    COMPRUEBA(!para_guardar(r), "PAG-030: un octeto más en una cabecera, no");
}

PRUEBA(pag_023_solo_cuenta_el_valor_de_la_cookie_de_sesion) {
    auto una = cobro("k");
    una.anadir("cookie", "tema=claro; cero_sid=s1");
    auto otra = cobro("k");
    otra.anadir("cookie", "cero_sid=s1");
    otra.anadir("cookie", "idioma=es");
    COMPRUEBA(identidad_de(una, "k") == identidad_de(otra, "k"), "PAG-023: otras cookies u otro orden no cambian");
    COMPRUEBA(identidad_de(cobro("k"), "k") != identidad_de(otra, "k"), "PAG-023: sin sesión es otra identidad");
}

PRUEBA(pag_032_el_aviso_es_la_ruta_resuelta_no_el_camino) {
    auto veces = make_shared<atomic<int>>(0);
    const auto s = Servidor{}
                       .aviso("/aviso", string{kSecreto}, [](const Contexto&) { return "aviso"; })
                       .patch("/aviso", [veces](const Contexto&) {
                           ++*veces;
                           return "parche";
                       })
                       .idempotente();
    auto p = pedir("PATCH", "/aviso", {{"idempotency-key", "k32p"}});
    s.responder(p);
    const auto r = s.responder(p);
    COMPRUEBA(tiene(r, "Idempotent-Replayed") && *veces == 1, "PAG-032: un PATCH en el mismo camino pasa por idempotente()");
}

PRUEBA(pag_032_los_avisos_no_pasan_por_idempotente) {
    Banco b;
    const string cuerpo = R"({"id":32})";
    auto mala = aviso(cuerpo, "t=" + to_string(ahora()) + ",v1=" + string(64, '0'));
    mala.anadir("idempotency-key", "k32");
    auto buena = aviso(cuerpo);
    buena.anadir("idempotency-key", "k32");
    COMPRUEBA(b(mala).estado == 401, "PAG-032: 401");
    const auto r = b(buena);
    COMPRUEBA(r.estado == 200 && !tiene(r, "Idempotent-Replayed"), "PAG-032: el 401 no se guardó");
}

PRUEBA(pag_033_set_cookie_no_se_repite) {
    Banco b;
    const auto a = b(pedir("POST", "/sesion", {{"idempotency-key", "k33"}}));
    const auto c = b(pedir("POST", "/sesion", {{"idempotency-key", "k33"}}));
    COMPRUEBA(tiene(a, "Set-Cookie") && !tiene(c, "Set-Cookie") && tiene(c, "Idempotent-Replayed"), "PAG-033");
}

PRUEBA(pag_024_la_accion_sin_ruta_pasa_por_las_mismas_guardas) {
    auto veces = make_shared<atomic<int>>(0);
    const auto cobrar = [veces](const Contexto&) { return Json{Objeto{{"cobro", ++*veces}}}; };
    const auto s = Servidor{}.por_defecto(cobrar).idempotente();
    for (int i = 0; i < 2; ++i) s.responder(pedir("POST", "/nada", {{"idempotency-key", "k24"}}));
    COMPRUEBA(*veces == 1, "PAG-024: sin ruta, la clave también vale");
    const auto g = Servidor{}.por_defecto(cobrar).csrf({});
    COMPRUEBA(g.responder(pedir("POST", "/nada", {})).estado == 403 && *veces == 1, "SEG-016: sin ruta y sin token, 403");
    COMPRUEBA(g.responder(pedir("GET", "/nada", {})).estado == 200, "SEG-015: un GET sin ruta pasa");
}

}

PRUEBAS_MAIN
