#![cfg(unix)]

use std::io::Write;
use std::net::{TcpListener, TcpStream};
use std::process::{id, Command};
use std::thread;
use std::time::{Duration, Instant};

use cero_http::{servidor, Plazos};

#[test]
fn http_032_agotado_el_margen_escuchar_vuelve_aunque_quede_trabajo() {
    let puerto = TcpListener::bind("127.0.0.1:0").unwrap().local_addr().unwrap().port();
    let plazos = Plazos { apagado: Duration::from_millis(600), ..Plazos::default() };
    let servicio = thread::spawn(move || servidor().get("/", |_| thread::sleep(Duration::from_secs(20))).plazos(plazos).puerto(puerto).escuchar());
    let mut c = (0..100)
        .find_map(|_| TcpStream::connect(("127.0.0.1", puerto)).ok().or_else(|| {
            thread::sleep(Duration::from_millis(50));
            None
        }))
        .expect("escucha");
    c.write_all(b"GET / HTTP/1.1\r\nHost: a\r\n\r\n").unwrap();
    thread::sleep(Duration::from_millis(200));
    let empezo = Instant::now();
    assert!(Command::new("kill").args(["-TERM", &id().to_string()]).status().unwrap().success());
    assert!(servicio.join().unwrap().is_ok(), "HTTP-032: parar no es un error");
    assert!(empezo.elapsed() >= Duration::from_millis(600), "HTTP-032: espera el margen");
    assert!(empezo.elapsed() < Duration::from_secs(5), "HTTP-032: y no más");
}
