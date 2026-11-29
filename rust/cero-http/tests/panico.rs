use std::io::{Read, Write};
use std::net::{TcpListener, TcpStream};
use std::sync::Arc;
use std::thread;
use std::time::Duration;

use cero_http::http2::hpack::{Codificador, Decodificador};
use cero_http::http2::trama::{DATA, FIN_CABECERAS, FIN_FLUJO, HEADERS, SETTINGS};
use cero_http::http2::{Trama, PREAMBULO};
use cero_http::observabilidad::{Salud, SIN_RUTA};
use cero_http::{Almacen, Contexto, Peticion, Respuesta, Router, Servidor, Sesiones};

fn servidor() -> Servidor {
    let router = Router::nuevo()
        .ruta("GET", "/", "hola").unwrap()
        .ruta("GET", "/revienta/{id}", "revienta").unwrap();
    Servidor::nuevo(router)
        .accion("hola", |_| Respuesta::texto("hola"))
        .accion("revienta", |_| -> Respuesta { panic!("la clave es hunter2") })
        .direccion("127.0.0.1")
}

fn peticion(destino: &str) -> Peticion {
    Peticion {
        metodo: "GET".into(),
        destino: destino.into(),
        version: "HTTP/1.1".into(),
        cabeceras: [("host".to_string(), "x".to_string())].into_iter().collect(),
        cuerpo: Vec::new(),
    }
}

fn escuchando() -> TcpStream {
    let puerto = TcpListener::bind("127.0.0.1:0").unwrap().local_addr().unwrap().port();
    thread::spawn(move || servidor().escuchar(puerto));
    let c = (0..100)
        .find_map(|_| TcpStream::connect(("127.0.0.1", puerto)).ok().or_else(|| {
            thread::sleep(Duration::from_millis(50));
            None
        }))
        .expect("escucha");
    c.set_read_timeout(Some(Duration::from_secs(5))).unwrap();
    c
}

#[test]
fn rut_024_y_025_una_accion_que_entra_en_panico_responde_500() {
    let r = servidor().responder(&peticion("/revienta/7"), "x");
    let cuerpo = String::from_utf8_lossy(&r.cuerpo).into_owned();
    assert_eq!(r.estado, 500, "RUT-024: el pánico es un 500");
    assert!(!cuerpo.contains("hunter2"), "RUT-024: sin el mensaje interno · {cuerpo}");
    assert!(cuerpo.contains("/revienta/{id}"), "RUT-025: con la ruta · {cuerpo}");
}

#[test]
fn rut_024_en_http1_la_conexion_sigue_tras_el_panico() {
    let mut c = escuchando();
    let mut leido = [0u8; 1024];
    c.write_all(b"GET /revienta/1 HTTP/1.1\r\nHost: a\r\n\r\n").unwrap();
    let n = c.read(&mut leido).unwrap();
    let primera = String::from_utf8_lossy(&leido[..n]).into_owned();
    assert!(primera.starts_with("HTTP/1.1 500") && !primera.contains("hunter2"), "RUT-024: {primera}");
    c.write_all(b"GET / HTTP/1.1\r\nHost: a\r\n\r\n").unwrap();
    let n = c.read(&mut leido).unwrap();
    assert!(leido[..n].starts_with(b"HTTP/1.1 200"), "RUT-024: la misma conexión atiende la siguiente");
}

#[test]
fn rut_024_en_http2_el_flujo_recibe_su_500() {
    let mut c = escuchando();
    c.write_all(PREAMBULO).unwrap();
    Trama { tipo: SETTINGS, banderas: 0, flujo: 0, carga: Vec::new() }.escribir(&mut c).unwrap();
    let mut decodificador = Decodificador::nuevo(4096, 1 << 20);
    for (flujo, camino, esperado) in [(1, "/revienta/2", "500"), (3, "/", "200")] {
        let cabeceras = [(":method", "GET"), (":scheme", "http"), (":path", camino), (":authority", "a")]
            .map(|(n, v)| (n.to_string(), v.to_string()));
        let carga = Codificador::codificar(&cabeceras);
        Trama { tipo: HEADERS, banderas: FIN_CABECERAS | FIN_FLUJO, flujo, carga }.escribir(&mut c).unwrap();
        let mut estado = String::new();
        let mut cuerpo = Vec::new();
        while let Ok(t) = Trama::leer(&mut c, 1 << 24) {
            if t.flujo != flujo {
                continue;
            }
            if t.tipo == HEADERS {
                estado = decodificador.decodificar(&t.carga).unwrap()[0].1.clone();
            }
            if t.tipo == DATA {
                cuerpo.extend_from_slice(&t.carga);
            }
            if t.banderas & FIN_FLUJO != 0 {
                break;
            }
        }
        assert_eq!(estado, esperado, "RUT-024: el flujo {flujo} a {camino}");
        assert!(!String::from_utf8_lossy(&cuerpo).contains("hunter2"), "RUT-024: sin el mensaje interno");
    }
}

#[test]
fn obs_014_los_caminos_sin_ruta_van_a_una_sola_serie() {
    let s = servidor();
    for i in 0..500 {
        s.responder(&peticion(&format!("/no/existe/{i}")), "x");
    }
    s.responder(&peticion("/"), "x");
    let mut verbo_ajeno = peticion("/");
    verbo_ajeno.metodo = "DELETE".into();
    assert_eq!(s.responder(&verbo_ajeno, "x").estado, 405);
    let m = s.metricas();
    assert_eq!(m.patrones(), 2, "OBS-014: 500 caminos al azar no abren 500 series");
    assert_eq!(m.peticiones(SIN_RUTA), 501, "OBS-014: van todos a {SIN_RUTA}, también el 405");
    assert_eq!(m.errores(SIN_RUTA), 501, "OBS-016: y cuentan como error");
    assert_eq!(m.peticiones("/"), 1, "OBS-014: la ruta que casó tiene su serie");
}

#[test]
fn obs_017_las_sondas_de_salud_se_pueden_ignorar() {
    let s = servidor().salud(Salud::nueva());
    s.metricas().ignorar("/cero/vivo");
    assert_eq!(s.responder(&peticion("/cero/vivo"), "x").estado, 200);
    assert_eq!(s.responder(&peticion("/cero/listo"), "x").estado, 200);
    let m = s.metricas();
    assert_eq!(m.peticiones("/cero/vivo"), 0, "OBS-017: la sonda ignorada no se cuenta");
    assert_eq!(m.peticiones("/cero/listo"), 1, "OBS-014: la otra va con su camino, no a {SIN_RUTA}");
    assert_eq!(m.peticiones(SIN_RUTA), 0);
}

#[test]
fn obs_015_la_latencia_guarda_un_numero_fijo_de_muestras() {
    let s = servidor();
    for _ in 0..5_000 {
        s.responder(&peticion("/"), "x");
    }
    let m = s.metricas();
    assert_eq!(m.peticiones("/"), 5_000, "OBS-013: se cuentan todas");
    assert_eq!(m.muestras("/"), 1024, "OBS-015: los percentiles salen de las últimas 1024");
    assert!(m.percentil("/", 0.99).is_some(), "OBS-015");
}

#[test]
fn rut_024_un_panico_dentro_de_al_fallar_tambien_es_un_500() {
    let s = servidor().al_fallar(|_, _| panic!("el manejador también revienta"));
    let r = s.responder(&peticion("/revienta/3"), "x");
    assert_eq!(r.estado, 500, "RUT-024");
    assert!(!String::from_utf8_lossy(&r.cuerpo).contains("revienta"), "RUT-024: sin el mensaje interno");
    assert_eq!(s.responder(&peticion("/"), "x").estado, 200, "RUT-024: y el servidor sigue");
}

#[test]
fn rut_024_un_panico_con_la_sesion_cogida_no_la_deja_envenenada() {
    let almacen = Arc::new(Almacen::nuevo(Duration::from_secs(600), None));
    let router = Router::nuevo()
        .ruta("GET", "/entrar", "entrar").unwrap()
        .ruta("GET", "/rompe", "rompe").unwrap();
    let s = Servidor::nuevo(router)
        .sesiones(Arc::clone(&almacen) as Arc<dyn Sesiones>)
        .accion("entrar", |c: &Contexto| {
            c.abrir_sesion();
            Respuesta::texto("dentro")
        })
        .accion("rompe", |c: &Contexto| -> Respuesta {
            let _cogida = c.sesion().map(|s| s.lock());
            panic!("con la sesión cogida")
        });
    let galleta = |r: &Respuesta| {
        let (_, v) = r.extra.iter().find(|(k, _)| k == "Set-Cookie").expect("Set-Cookie");
        v.split(';').next().unwrap().to_string()
    };
    let con = |destino: &str, cookie: &str| {
        let mut p = peticion(destino);
        p.cabeceras.insert("cookie".into(), cookie.into());
        p
    };
    let primera = galleta(&s.responder(&peticion("/entrar"), "x"));
    assert_eq!(s.responder(&con("/rompe", &primera), "x").estado, 500, "RUT-024");
    let segunda = galleta(&s.responder(&con("/entrar", &primera), "x"));
    assert_ne!(segunda, primera, "RUT-024: la sesión envenenada se descarta y se abre otra");
    assert_eq!(almacen.cuantas(), 1, "RUT-024: y no se queda en el almacén");
}
