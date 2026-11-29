use cero_http::json;
use cero_http::json::{leer, Json};

#[test]
fn escribe_los_tipos_basicos() {
    assert_eq!(Json::Nulo.escribir(), "null");
    assert_eq!(Json::Bool(true).escribir(), "true");
    assert_eq!(Json::Numero(42.0).escribir(), "42", "un entero no sale como 42.0");
    assert_eq!(Json::Numero(1.5).escribir(), "1.5");
    assert_eq!(Json::from("hola").escribir(), "\"hola\"");
}

#[test]
fn las_claves_salen_en_orden_estable() {
    let a = json!({"z": 1, "a": 2});
    let b = json!({"a": 2, "z": 1});
    assert_eq!(a.escribir(), b.escribir(), "mismo objeto, mismos bytes");
    assert_eq!(a.escribir(), "{\"a\":2,\"z\":1}");
}

#[test]
fn escapa_lo_que_rompe_una_pagina() {
    let s = Json::from("</script><img onerror=x>").escribir();
    assert!(!s.contains("</script"), "SEG: {s}");
    assert!(!s.contains('<') && !s.contains('>'), "ni < ni > sin escapar · {s}");
}

#[test]
fn escapa_los_controles() {
    let s = Json::from("a\u{0}b\nc").escribir();
    assert!(s.contains("\\u0000"), "el nulo va escapado · {s}");
    assert!(s.contains("\\n"), "{s}");
}

#[test]
fn nan_e_infinito_no_producen_un_documento_ilegible() {
    assert_eq!(Json::Numero(f64::NAN).escribir(), "null");
    assert_eq!(Json::Numero(f64::INFINITY).escribir(), "null");
}

#[test]
fn lee_lo_que_escribe() {
    let v = json!({
        "id": 7,
        "nombre": "andré",
        "activo": true,
        "notas": [1, 2],
        "sin": null,
    });
    let ida = v.escribir();
    let vuelta = leer(&ida).expect("se relee");
    assert_eq!(v, vuelta, "ida y vuelta conservan el valor");
    assert_eq!(vuelta.escribir(), ida, "y los bytes");
}

#[test]
fn entra_por_un_camino_del_arbol() {
    let v = leer(r#"{"usuario":{"direccion":{"calle":"Puno"}},"items":[{"id":9}]}"#).unwrap();
    assert_eq!(v.ruta("usuario.direccion.calle").and_then(Json::texto), Some("Puno"));
    assert_eq!(v.ruta("items.0.id").and_then(Json::entero), Some(9));
    assert!(v.ruta("usuario.no.existe").is_none());
}

#[test]
fn lee_escapes_unicode() {
    let v = leer(r#"{"x":"éA"}"#).unwrap();
    assert_eq!(v.get("x").and_then(Json::texto), Some("éA"));
}

#[test]
fn rechaza_lo_que_no_es_json() {
    for malo in [
        "",
        "{",
        "{\"a\"}",
        "{\"a\":}",
        "[1,]",
        "{'a':1}",
        "tru",
        "{\"a\":1} sobra",
    ] {
        assert!(leer(malo).is_err(), "debería rechazar: {malo:?}");
    }
}

#[test]
fn rechaza_un_control_sin_escapar_dentro_de_una_cadena() {
    assert!(leer("{\"a\":\"x\u{1}y\"}").is_err(), "RFC 8259 §7");
}

#[test]
fn un_documento_muy_anidado_no_desborda_la_pila() {
    let hondo = format!("{}{}", "[".repeat(5_000), "]".repeat(5_000));
    assert!(leer(&hondo).is_err(), "tiene que rechazarse, no colgarse");
}

#[test]
fn los_numeros_grandes_y_negativos() {
    assert_eq!(leer("-17").unwrap().entero(), Some(-17));
    assert_eq!(leer("1e3").unwrap().numero(), Some(1000.0));
    assert_eq!(leer("0.5").unwrap().numero(), Some(0.5));
}

#[test]
fn la_macro_anida_y_acepta_expresiones() {
    let nombre = "ana";
    let v = json!({
        "saludo": format!("hola, {nombre}"),
        "lista": [1, "dos", [3.5, false], {"x": null}, -4,],
        "vacios": [{}, []],
        "opcional": Some(2),
        "ninguno": None::<i64>,
        "de_un_vec": vec![1, 2],
    });
    assert_eq!(
        v.escribir(),
        r#"{"de_un_vec":[1,2],"lista":[1,"dos",[3.5,false],{"x":null},-4],"ninguno":null,"opcional":2,"saludo":"hola, ana","vacios":[{},[]]}"#
    );
    assert_eq!(json!(null), Json::Nulo);
    assert_eq!(json!("hola").escribir(), r#""hola""#);
    assert_eq!(json!(3).escribir(), "3");
}
