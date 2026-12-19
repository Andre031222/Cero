use std::io::{Read, Write};
use std::net::{TcpListener, TcpStream};
use std::thread;
use std::time::Duration;

use cero_http::http2::hpack::{Codificador, Decodificador};
use cero_http::http2::trama::{FIN_CABECERAS, FIN_FLUJO, HEADERS, SETTINGS};
use cero_http::http2::{Trama, PREAMBULO};
use cero_http::Respuesta;

const CASOS: [(&str, &str); 9] = [
    ("/admin", "403"),
    ("/admin/", "403"),
    ("//admin", "400"),
    ("admin", "400"),
    ("/admin//", "400"),
    ("http://x//admin", "400"),
    ("/libre", "200"),
    ("/libre/", "200"),
    ("/libre?a=//b", "200"),
];

fn escuchando() -> u16 {
    let puerto = TcpListener::bind("127.0.0.1:0").unwrap().local_addr().unwrap().port();
    thread::spawn(move || {
        cero_http::servidor()
            .get("/admin", |_| "secreto")
            .get("/libre", |_| "hola")
            .usar(|c, siguiente| {
                if c.peticion.camino().starts_with("/admin") {
                    Respuesta::texto("prohibido").estado(403)
                } else {
                    siguiente(c)
                }
            })
            .puerto(puerto)
            .escuchar()
    });
    puerto
}

fn conectar(puerto: u16) -> TcpStream {
    let c = (0..100)
        .find_map(|_| {
            TcpStream::connect(("127.0.0.1", puerto)).ok().or_else(|| {
                thread::sleep(Duration::from_millis(50));
                None
            })
        })
        .expect("escucha");
    c.set_read_timeout(Some(Duration::from_secs(5))).unwrap();
    c
}

#[test]
fn rut_038_en_http1_un_camino_con_barras_de_mas_no_esquiva_un_guardia() {
    let puerto = escuchando();
    for (camino, esperado) in CASOS.into_iter().chain([("*", "200")]) {
        let verbo = if camino == "*" { "OPTIONS" } else { "GET" };
        let mut c = conectar(puerto);
        c.write_all(format!("{verbo} {camino} HTTP/1.1\r\nHost: a\r\nConnection: close\r\n\r\n").as_bytes()).unwrap();
        let mut todo = String::new();
        c.read_to_string(&mut todo).unwrap();
        assert!(todo.starts_with(&format!("HTTP/1.1 {esperado}")), "RUT-038: {verbo} {camino} · {todo}");
    }
}

#[test]
fn rut_038_en_http2_un_camino_con_barras_de_mas_no_esquiva_un_guardia() {
    let mut c = conectar(escuchando());
    c.write_all(PREAMBULO).unwrap();
    Trama { tipo: SETTINGS, banderas: 0, flujo: 0, carga: Vec::new() }.escribir(&mut c).unwrap();
    let mut decodificador = Decodificador::nuevo(4096, 1 << 20);
    for (i, (camino, esperado)) in CASOS.into_iter().enumerate() {
        let flujo = 2 * i as u32 + 1;
        let cabeceras = [(":method", "GET"), (":scheme", "http"), (":path", camino), (":authority", "a")]
            .map(|(n, v)| (n.to_string(), v.to_string()));
        let carga = Codificador::codificar(&cabeceras);
        Trama { tipo: HEADERS, banderas: FIN_CABECERAS | FIN_FLUJO, flujo, carga }.escribir(&mut c).unwrap();
        let mut estado = String::new();
        while let Ok(t) = Trama::leer(&mut c, 1 << 24) {
            if t.flujo != flujo {
                continue;
            }
            if t.tipo == HEADERS {
                estado = decodificador.decodificar(&t.carga).unwrap()[0].1.clone();
            }
            if t.banderas & FIN_FLUJO != 0 {
                break;
            }
        }
        assert_eq!(estado, esperado, "RUT-038: el flujo {flujo} a {camino}");
    }
}
