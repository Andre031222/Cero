#include <chrono>
#include <optional>
#include <stdexcept>
#include <string>
#include <string_view>

#include "cero/observabilidad.hpp"
#include "prueba.hpp"

using namespace std;
using namespace cero;

namespace {

bool dice(const string& cuerpo, string_view que) {
    return cuerpo.find(que) != string::npos;
}

PRUEBA(obs_001_la_vida_no_depende_de_nadie) {
    Salud s;
    s.comprobacion("base", [] { return Comprobado::falla("caída"); });
    const auto v = s.vivo();
    COMPRUEBA(v.estado == 200, "OBS-001");
    COMPRUEBA(dice(v.cuerpo, "activo_s"), "OBS-001: e informa cuánto lleva en pie");
}

PRUEBA(obs_002_la_disponibilidad_nombra_lo_que_comprueba) {
    Salud s;
    s.comprobacion("base", [] { return Comprobado::va(); });
    s.comprobacion("cache", [] { return Comprobado::va(); });
    const auto l = s.listo();
    COMPRUEBA(l.estado == 200, "OBS-002");
    COMPRUEBA(dice(l.cuerpo, "base") && dice(l.cuerpo, "cache"), "OBS-002");
}

PRUEBA(obs_003_y_004_una_caida_no_toca_la_vida) {
    Salud s;
    s.comprobacion("base", [] { return Comprobado::falla("sin conexión"); });
    s.comprobacion("cache", [] { return Comprobado::va(); });

    COMPRUEBA(s.vivo().estado == 200, "OBS-003: la vida sigue en 200");
    const auto l = s.listo();
    COMPRUEBA(l.estado == 503, "OBS-003");
    COMPRUEBA(dice(l.cuerpo, "base") && dice(l.cuerpo, "sin conexión"), "OBS-004: dice cuál falló");
    COMPRUEBA(dice(l.cuerpo, "cache"), "OBS-004: sin ocultar las que sí van");
}

PRUEBA(obs_005_una_comprobacion_que_lanza_da_503) {
    Salud s;
    s.comprobacion("base", []() -> Comprobado { throw runtime_error("reventó"); });
    COMPRUEBA(s.listo().estado == 503, "OBS-005");
}

PRUEBA(obs_006_y_007_el_modo_publico) {
    Salud s;
    s.publico = true;
    s.comprobacion("base-de-datos-interna", [] { return Comprobado::falla("clave caducada"); });

    const auto mal = s.listo();
    COMPRUEBA(mal.estado == 503, "OBS-006: el código no cambia");
    COMPRUEBA(!dice(mal.cuerpo, "base-de-datos-interna"), "OBS-006: ni el nombre");
    COMPRUEBA(!dice(mal.cuerpo, "clave caducada"), "OBS-006: ni el motivo");

    Salud bien;
    bien.publico = true;
    bien.comprobacion("base", [] { return Comprobado::va(); });
    const auto l = bien.listo();
    COMPRUEBA(l.estado == 200 && dice(l.cuerpo, "listo"), "OBS-007");
    COMPRUEBA(!dice(l.cuerpo, "base"), "OBS-007: solo que está listo");
}

PRUEBA(obs_008_una_linea_lleva_nivel_origen_y_valores) {
    Log log{"cero", Nivel::Info};
    log.escribir(Nivel::Aviso, "la ruta {} tardó {}ms", {"/notas", "41"});
    const auto l = log.lineas().at(0);
    COMPRUEBA(dice(l, "Aviso"), "OBS-008: el nivel");
    COMPRUEBA(dice(l, "cero"), "OBS-008: el origen");
    COMPRUEBA(dice(l, "/notas") && dice(l, "41"), "OBS-008: y los valores interpolados");
}

PRUEBA(obs_009_el_nivel_filtra_y_hay_uno_que_calla_todo) {
    Log log{"cero", Nivel::Aviso};
    log.escribir(Nivel::Info, "por debajo");
    log.escribir(Nivel::Error, "por encima");
    COMPRUEBA(log.lineas().size() == 1, "OBS-009");
    COMPRUEBA(dice(log.lineas().at(0), "por encima"), "OBS-009");

    Log callado{"cero", Nivel::Nada};
    callado.escribir(Nivel::Error, "ni esto");
    COMPRUEBA(callado.lineas().empty(), "OBS-009: un nivel que calla todo");
}

PRUEBA(obs_010_un_error_lleva_su_tipo_y_su_mensaje) {
    Log log{"cero", Nivel::Info};
    log.con_error("la ruta {} no pudo responder", {"/notas"}, "FalloDeBase",
                  "la conexión se cayó");
    const auto l = log.lineas().at(0);
    COMPRUEBA(dice(l, "/notas"), "OBS-010: y sigue interpolando");
    COMPRUEBA(dice(l, "FalloDeBase"), "OBS-010: el tipo");
    COMPRUEBA(dice(l, "la conexión se cayó"), "OBS-010: y el mensaje");
}

PRUEBA(obs_011_interpolar_no_falla_nunca) {
    COMPRUEBA(interpolar("{} y {}", {"uno"}) == "uno y {}", "OBS-011: de menos");
    COMPRUEBA(interpolar("{}", {"uno", "dos"}) == "uno", "OBS-011: de más se ignoran");
    COMPRUEBA(interpolar("sin marcadores", {"uno"}) == "sin marcadores", "OBS-011");
    COMPRUEBA(interpolar("", {}).empty(), "OBS-011");
    COMPRUEBA(interpolar("{}{}{}", {"a", "b"}) == "ab{}", "OBS-011");
}

PRUEBA(obs_013_y_016_se_cuentan_las_peticiones_y_los_errores) {
    Metricas m;
    m.anotar("/a", 200, 1000us);
    m.anotar("/a", 500, 1000us);
    m.anotar("/a", 404, 1000us);
    COMPRUEBA(m.total() == 3, "OBS-013");
    COMPRUEBA(m.peticiones("/a") == 3, "OBS-013");
    COMPRUEBA(m.errores("/a") == 2, "OBS-016");
}

PRUEBA(obs_014_se_agrupa_por_patron_y_no_por_url) {
    Metricas m;
    for (int i = 0; i < 100; ++i) m.anotar("/usuarios/{id}", 200, 1000us);
    COMPRUEBA(m.patrones() == 1, "OBS-014");
    COMPRUEBA(m.peticiones("/usuarios/{id}") == 100, "OBS-014");
}

PRUEBA(obs_015_la_latencia_va_por_percentiles) {
    Metricas m;
    for (int i = 1; i <= 100; ++i) m.anotar("/a", 200, chrono::microseconds{i * 1000});
    COMPRUEBA(m.percentil("/a", 0.5) == 51'000, "OBS-015");
    COMPRUEBA(m.percentil("/a", 0.99) == 99'000, "OBS-015");
    COMPRUEBA(m.percentil("/a", 1.0) == 100'000, "OBS-015: y el tope es el peor caso de verdad");
    COMPRUEBA(!m.percentil("/sin-datos", 0.5).has_value(), "y sin datos no se inventa");
}

PRUEBA(obs_017_y_018_lo_ignorado_y_la_exposicion) {
    Metricas m;
    m.ignorar("/cero/vivo");
    m.anotar("/cero/vivo", 200, 1000us);
    m.anotar("/a", 200, 1000us);
    COMPRUEBA(m.total() == 1, "OBS-017");
    COMPRUEBA(m.peticiones("/cero/vivo") == 0, "OBS-017");

    const auto j = m.json();
    COMPRUEBA(dice(j, "\"total\":1"), "OBS-018");
    COMPRUEBA(dice(j, "/a") && !dice(j, "/cero/vivo"), "OBS-018: el detalle por ruta");
}

PRUEBA(obs_019_a_021_la_linea_de_acceso) {
    const auto l = linea_acceso("GET", "/notas?pagina=2", 200, nullopt, 41000us);
    COMPRUEBA(dice(l, "GET") && dice(l, "200"), "OBS-019");
    COMPRUEBA(dice(l, "/notas?pagina=2"), "OBS-020: la consulta se conserva");
    COMPRUEBA(dice(l, " - "), "OBS-021");
    COMPRUEBA(dice(linea_acceso("GET", "/a", 200, "ana", 1000us), "ana"),
              "y el identificado va con su nombre");
}

PRUEBA(obs_022_los_errores_tambien_se_registran) {
    const auto l = linea_acceso("POST", "/notas", 500, nullopt, 7000us);
    COMPRUEBA(dice(l, "500"), "OBS-022");
}


PRUEBA(el_registro_y_las_metricas_no_crecen_sin_fin) {
    Log log{"cero", Nivel::Info};
    Metricas m;
    for (int i = 0; i < 3'000; ++i) {
        const auto camino = "/" + to_string(i);
        log.escribir(Nivel::Info, "{}", {camino});
        m.anotar(camino, 404, chrono::microseconds{1});
        m.anotar("/0", 200, chrono::microseconds{i});
    }
    COMPRUEBA(log.lineas().size() == 1'000 && log.lineas().back().ends_with("/2999"), "quedan las últimas mil líneas");
    COMPRUEBA(m.patrones() == 1'001 && m.peticiones("otras") == 2'000, "los caminos de más se juntan");
    COMPRUEBA(m.peticiones("/0") == 3'001 && m.percentil("/0", 0) == 2'000, "las muestras son las últimas mil");
}

}

PRUEBAS_MAIN
