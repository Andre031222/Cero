#include <cctype>
#include <string>
#include <string_view>

#include "cero/cripto.hpp"
#include "prueba.hpp"

using namespace std;
using namespace cero;

namespace {

PRUEBA(sha256_cumple_los_vectores_de_fips_180_4) {
    COMPRUEBA(hex(sha256("")) == "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855", "vacío");
    COMPRUEBA(hex(sha256("abc")) == "ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad", "abc");
    COMPRUEBA(hex(sha256("abcdbcdecdefdefgefghfghighijhijkijkljklmklmnlmnomnopnopq")) ==
                  "248d6a61d20638b8e5c026930c3e6039a33ce45964ff2167f6ecedd419db06c1", "dos bloques");
    COMPRUEBA(hex(sha256(string(1000000, 'a'))) ==
                  "cdc76e5c9914fb9281a1c7e284d73e67f1809a48a497200e046d39ccc7112cd0", "un millón de a");
}

PRUEBA(hmac_sha256_cumple_los_vectores_de_rfc_4231) {
    COMPRUEBA(hex(hmac_sha256(string(20, '\x0b'), "Hi There")) ==
                  "b0344c61d8db38535ca8afceaf0bf12b881dc200c9833da726e9376c2e32cff7", "caso 1");
    COMPRUEBA(hex(hmac_sha256("Jefe", "what do ya want for nothing?")) ==
                  "5bdcc146bf60754e6a042426089575c75a003f089d2739839dec58b964ec3843", "caso 2");
    COMPRUEBA(hex(hmac_sha256(string(20, '\xaa'), string(50, '\xdd'))) ==
                  "773ea91e36800e46854db8ebd09181a72959098b3ef8c122d9635514ced565fe", "caso 3");
    COMPRUEBA(hex(hmac_sha256(string(131, '\xaa'), "Test Using Larger Than Block-Size Key - Hash Key First")) ==
                  "60e431591ee0b67f0d8a26aacbf5b77f8e0bc6213728c5140546040f0ee37f54", "caso 6");
    COMPRUEBA(hex(hmac_sha256(string(131, '\xaa'),
                              "This is a test using a larger than block-size key and a larger than block-size data. "
                              "The key needs to be hashed before being used by the HMAC algorithm.")) ==
                  "9b09ffa71b942fcb27635fbcd5b0e944bfdc63644f0713938a7f51535c3a35e2", "caso 7");
}

string firmar(string_view secreto, long long t, string_view cuerpo) {
    return "t=" + to_string(t) + ",v1=" + hex(hmac_sha256(secreto, to_string(t) + "." + string(cuerpo)));
}

constexpr string_view secreto = "secreto-de-prueba-largo";

PRUEBA(pag_002_y_pag_005_la_firma_cubre_los_octetos_tal_como_llegan) {
    const string cuerpo = R"({ "b":1,  "a":"\u00e9" })";
    COMPRUEBA(verificar_firma(firmar(secreto, 1000, cuerpo), secreto, cuerpo, 1000, 300) == Firma::valida, "cuerpo crudo");
    COMPRUEBA(verificar_firma(firmar(secreto, 1000, cuerpo), secreto, cuerpo + " ", 1000, 300) == Firma::mala, "un octeto más");
    COMPRUEBA(verificar_firma(firmar("otro-secreto-de-prueba", 1000, cuerpo), secreto, cuerpo, 1000, 300) == Firma::mala, "otro secreto");
}

PRUEBA(pag_004_una_cabecera_ilegible_no_es_un_aviso_firmado) {
    for (const string_view c : {"", "v1=ab", "t=1000", "t=12a,v1=ab", "t=-1,v1=ab", "t=1,t=2,v1=ab"})
        COMPRUEBA(verificar_firma(c, secreto, "{}", 1000, 300) == Firma::ilegible, c);
}

PRUEBA(pag_006_basta_un_v1_y_los_otros_esquemas_se_ignoran) {
    const auto buena = firmar(secreto, 1000, "{}");
    const auto hexa = buena.substr(buena.find("v1=") + 3);
    COMPRUEBA(verificar_firma("t=1000,v1=00,v1=" + hexa, secreto, "{}", 1000, 300) == Firma::valida, "rotación");
    COMPRUEBA(verificar_firma("t=1000,v0=" + hexa + ",v1=00", secreto, "{}", 1000, 300) == Firma::mala, "v0 no cuenta");
}

PRUEBA(pag_007_se_comparan_los_octetos_decodificados) {
    const auto buena = firmar(secreto, 1000, "{}");
    string mayusculas = buena;
    for (auto i = buena.find("v1=") + 3; i < mayusculas.size(); ++i) mayusculas[i] = char(toupper(mayusculas[i]));
    COMPRUEBA(verificar_firma(mayusculas, secreto, "{}", 1000, 300) == Firma::valida, "hex en mayúsculas");
    COMPRUEBA(verificar_firma(buena + "00", secreto, "{}", 1000, 300) == Firma::mala, "más larga");
}

PRUEBA(pag_008_la_tolerancia_vale_hacia_atras_y_hacia_delante) {
    COMPRUEBA(verificar_firma(firmar(secreto, 1000, "{}"), secreto, "{}", 1300, 300) == Firma::valida, "en el borde");
    COMPRUEBA(verificar_firma(firmar(secreto, 1000, "{}"), secreto, "{}", 1301, 300) == Firma::mala, "vieja");
    COMPRUEBA(verificar_firma(firmar(secreto, 1000, "{}"), secreto, "{}", 699, 300) == Firma::mala, "futura");
}

PRUEBA(la_comparacion_no_corta_y_distingue_largos) {
    COMPRUEBA(iguales_en_tiempo_constante("abc", "abc"), "iguales");
    COMPRUEBA(!iguales_en_tiempo_constante("abc", "abd"), "distinto al final");
    COMPRUEBA(!iguales_en_tiempo_constante("abc", "abcd"), "distinto largo");
    COMPRUEBA(!iguales_en_tiempo_constante("", "a"), "vacío contra uno");
    COMPRUEBA(iguales_en_tiempo_constante("", ""), "dos vacíos");
}

}

PRUEBAS_MAIN
