use std::io::ErrorKind;

use cero_http::{json, servidor, Fallo, Peticion, Respuesta, Servidor};

fn peticion(metodo: &str, destino: &str, cuerpo: &str) -> Peticion {
    Peticion {
        metodo: metodo.into(),
        destino: destino.into(),
        version: "HTTP/1.1".into(),
        cabeceras: [("host".to_string(), "x".to_string())].into_iter().collect(),
        cuerpo: cuerpo.as_bytes().to_vec(),
        repetidas: Vec::new(),
    }
}

fn pedir(s: &Servidor, metodo: &str, destino: &str, cuerpo: &str) -> (u16, String) {
    let r = s.responder(&peticion(metodo, destino, cuerpo), "x");
    (r.estado, String::from_utf8_lossy(&r.cuerpo).into_owned())
}

fn tipo(s: &Servidor, destino: &str) -> String {
    s.responder(&peticion("GET", destino, ""), "x").tipo
}

fn ejemplo() -> Servidor {
    servidor()
        .get("/", |_| json!({"hola": "mundo"}))
        .get("/saludo/{nombre}", |c| json!({"saludo": format!("hola, {}", c.variable("nombre"))}))
        .post("/eco", |c| c.cuerpo_json())
}

#[test]
fn una_llamada_registra_la_ruta_y_la_accion() {
    let s = ejemplo();
    assert_eq!(pedir(&s, "GET", "/", ""), (200, r#"{"hola":"mundo"}"#.into()));
    assert_eq!(pedir(&s, "GET", "/saludo/ana", ""), (200, r#"{"saludo":"hola, ana"}"#.into()));
    assert_eq!(pedir(&s, "POST", "/eco", r#"{"a":1}"#), (200, r#"{"a":1}"#.into()));
    assert_eq!(pedir(&s, "POST", "/eco", "no es json").0, 400);
    assert_eq!(pedir(&s, "DELETE", "/eco", "").0, 405);
}

#[test]
fn el_eco_devuelve_los_escalares_tal_cual() {
    let s = ejemplo();
    for cuerpo in [r#""hola""#, "null", "3", "true", "[1,2]"] {
        let r = s.responder(&peticion("POST", "/eco", cuerpo), "x");
        assert_eq!((r.estado, String::from_utf8_lossy(&r.cuerpo).into_owned()), (200, cuerpo.into()));
        assert!(r.tipo.starts_with("application/json"), "{cuerpo}: {}", r.tipo);
    }
}

#[test]
fn lo_que_devuelve_la_accion_decide_la_respuesta() {
    let s = servidor()
        .get("/json", |_| json!([1, 2]))
        .get("/str", |_| "hola")
        .get("/string", |c| format!("hola, {}", c.consulta("q").unwrap_or_default()))
        .get("/nada", |_| ())
        .get("/respuesta", |_| Respuesta::html("<p>hola</p>").estado(201))
        .get("/bien", |_| Ok("bien"))
        .get("/mal", |_| Err::<(), _>(Fallo::nuevo(409, "ya existe")));
    assert_eq!(pedir(&s, "GET", "/json", ""), (200, "[1,2]".into()));
    assert!(tipo(&s, "/json").starts_with("application/json"));
    assert_eq!(pedir(&s, "GET", "/str", ""), (200, "hola".into()));
    assert!(tipo(&s, "/str").starts_with("text/plain"));
    assert_eq!(pedir(&s, "GET", "/string?q=ana", ""), (200, "hola, ana".into()));
    assert_eq!(pedir(&s, "GET", "/nada", ""), (204, String::new()));
    assert_eq!(pedir(&s, "GET", "/respuesta", ""), (201, "<p>hola</p>".into()));
    assert!(tipo(&s, "/respuesta").starts_with("text/html"));
    assert_eq!(pedir(&s, "GET", "/bien", ""), (200, "bien".into()));
    assert_eq!(pedir(&s, "GET", "/mal", ""), (409, "ya existe".into()));
}

#[test]
fn pedir_una_variable_que_el_patron_no_tiene_es_500() {
    let s = servidor().get("/a/{id}", |c| c.variable("otra").to_string());
    assert_eq!(pedir(&s, "GET", "/a/1", "").0, 500);
}

#[test]
fn los_cinco_verbos() {
    let s = servidor()
        .get("/v", |_| "get")
        .post("/v", |_| "post")
        .put("/v", |_| "put")
        .delete("/v", |_| "delete")
        .patch("/v", |_| "patch");
    for verbo in ["GET", "POST", "PUT", "DELETE", "PATCH"] {
        assert_eq!(pedir(&s, verbo, "/v", ""), (200, verbo.to_ascii_lowercase()));
    }
}

#[test]
fn un_patron_mal_formado_hace_fallar_escuchar() {
    let error = servidor()
        .get("/bien", |_| "bien")
        .get("/mal/{abierta", |_| "mal")
        .puerto(0)
        .escuchar()
        .unwrap_err();
    assert_eq!(error.kind(), ErrorKind::InvalidInput);
    assert!(error.to_string().contains("/mal/{abierta"), "{error}");
}

#[test]
fn sin_socket_un_patron_mal_formado_es_500_y_lo_nombra() {
    let s = servidor()
        .get("/antes", |_| "antes")
        .get("/mal/{abierta", |_| "mal")
        .post("/otro}", |_| "otro");
    for camino in ["/antes", "/mal/x", "/no-hay"] {
        let (estado, cuerpo) = pedir(&s, "GET", camino, "");
        assert_eq!(estado, 500, "{camino}");
        assert!(cuerpo.contains("/mal/{abierta") && cuerpo.contains("/otro}"), "{cuerpo}");
    }
}

#[test]
fn head_sobre_una_ruta_corta_get() {
    let s = servidor().get("/", |_| "hola");
    assert_eq!(pedir(&s, "HEAD", "/", "").0, 200);
}

#[test]
fn http_033_una_cabecera_con_salto_de_linea_es_un_500() {
    let s = servidor().post("/c", |c| {
        Respuesta::texto("ok").cabecera("X-Valor", &String::from_utf8_lossy(&c.peticion.cuerpo))
    });
    for (valor, estado) in [("bien", 200), ("a\r\nX-Robo: 1", 500), ("a\nX-Robo: 1", 500), ("a\rb", 500), ("a\0b", 500)] {
        assert_eq!(pedir(&s, "POST", "/c", valor).0, estado, "{valor:?}");
    }
}
