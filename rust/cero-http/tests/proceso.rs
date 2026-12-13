#![cfg(unix)]

use std::io::{Read, Write};
use std::net::{TcpListener, TcpStream};
use std::process::{Child, Command, Stdio};
use std::sync::Mutex;
use std::thread;
use std::time::{Duration, Instant};

use cero_http::http2::hpack::Codificador;
use cero_http::http2::trama::{CONTINUATION, DATA, FIN_CABECERAS, FIN_FLUJO, GOAWAY, HEADERS, PREAMBULO, RST_STREAM, SETTINGS};
use cero_http::http2::{Error, Trama};

struct Proceso(Child);

impl Proceso {
    fn terminar(&self) {
        assert!(Command::new("kill").args(["-TERM", &self.0.id().to_string()]).status().unwrap().success());
        thread::sleep(Duration::from_millis(300));
    }

    fn sale_con_cero(&mut self) {
        let limite = Instant::now() + Duration::from_secs(5);
        loop {
            if let Some(estado) = self.0.try_wait().unwrap() {
                return assert_eq!(estado.code(), Some(0), "HTTP-032: sale con 0");
            }
            assert!(Instant::now() < limite, "HTTP-032: sale en cuanto acaba, sin gastar los 10 s");
            thread::sleep(Duration::from_millis(20));
        }
    }
}

impl Drop for Proceso {
    fn drop(&mut self) {
        let _ = self.0.kill();
        let _ = self.0.wait();
    }
}

fn puerto_libre() -> u16 {
    TcpListener::bind("127.0.0.1:0").unwrap().local_addr().unwrap().port()
}

static ARRANQUE: Mutex<()> = Mutex::new(());

fn arrancar() -> (Proceso, u16) {
    let _uno_a_uno = ARRANQUE.lock();
    let puerto = puerto_libre();
    let hijo = Command::new(env!("CARGO_BIN_EXE_conforme"))
        .env("PUERTO", puerto.to_string())
        .stdout(Stdio::null())
        .spawn()
        .unwrap();
    let proceso = Proceso(hijo);
    let limite = Instant::now() + Duration::from_secs(10);
    while TcpStream::connect(("127.0.0.1", puerto)).is_err() {
        assert!(Instant::now() < limite, "HTTP-031: sin argumentos escucha en PUERTO={puerto}");
        thread::sleep(Duration::from_millis(20));
    }
    (proceso, puerto)
}

#[test]
fn http_031_sin_puerto_escucha_en_el_de_puerto() {
    arrancar();
}

#[test]
fn http_031_un_puerto_que_no_es_un_numero_de_1_a_65535_no_arranca() {
    for malo in ["", "abc", "+8080", "-1", " 8080", "8080 ", "0", "65536", "99999999999999999999999", "٨٠٨٠"] {
        let salida = Command::new(env!("CARGO_BIN_EXE_conforme")).env("PUERTO", malo).output().unwrap();
        assert!(!salida.status.success(), "HTTP-031: PUERTO={malo:?} no arranca");
        assert!(String::from_utf8_lossy(&salida.stderr).contains("PUERTO"), "HTTP-031: y el error lo nombra");
    }
}

fn conectar(puerto: u16) -> TcpStream {
    let c = TcpStream::connect(("127.0.0.1", puerto)).unwrap();
    c.set_read_timeout(Some(Duration::from_secs(5))).unwrap();
    c
}

fn conectar_h2(puerto: u16) -> TcpStream {
    let mut c = conectar(puerto);
    c.write_all(PREAMBULO).unwrap();
    Trama { tipo: SETTINGS, banderas: 0, flujo: 0, carga: vec![0, 4, 0x7f, 0xff, 0xff, 0xff] }.escribir(&mut c).unwrap();
    Trama::ventana(0, 0x7fff_ffff - 65_535).escribir(&mut c).unwrap();
    c
}

fn pedir(c: &mut TcpStream, flujo: u32, metodo: &str, camino: &str, banderas: u8) {
    let cabeceras = [(":method", metodo), (":scheme", "http"), (":path", camino)].map(|(n, v)| (n.into(), v.into()));
    Trama { tipo: HEADERS, banderas: FIN_CABECERAS | banderas, flujo, carga: Codificador::codificar(&cabeceras) }
        .escribir(c)
        .unwrap();
}

fn datos(c: &mut TcpStream, banderas: u8, carga: &[u8]) {
    Trama { tipo: DATA, banderas, flujo: 1, carga: carga.to_vec() }.escribir(c).unwrap();
}

#[test]
fn http_032_sigterm_termina_la_peticion_a_medias_y_sale_con_cero() {
    let (mut proceso, puerto) = arrancar();
    let mut ociosa = conectar(puerto);
    ociosa.write_all(b"GET / HTTP/1.1\r\nHost: a\r\n\r\n").unwrap();
    assert!(ociosa.read(&mut [0; 512]).unwrap() > 0);
    let _callada = conectar(puerto);
    let mut c = conectar(puerto);
    c.write_all(b"POST /eco HTTP/1.1\r\nHost: a\r\nContent-Length: 10\r\n\r\nhola,").unwrap();
    thread::sleep(Duration::from_millis(200));
    proceso.terminar();
    assert!(TcpStream::connect(("127.0.0.1", puerto)).is_err(), "HTTP-032: deja de aceptar");
    c.write_all(b"adios").unwrap();
    let mut respuesta = String::new();
    c.read_to_string(&mut respuesta).unwrap();
    assert!(respuesta.starts_with("HTTP/1.1 200") && respuesta.ends_with("hola,adios"), "HTTP-032: {respuesta}");
    assert!(respuesta.contains("Connection: close"), "HTTP-032: y avisa de que cierra");
    proceso.sale_con_cero();
}

#[test]
fn http_032_sin_trabajo_sigterm_sale_enseguida() {
    let (mut proceso, puerto) = arrancar();
    let _callada = conectar(puerto);
    let _callada_h2 = conectar_h2(puerto);
    proceso.terminar();
    proceso.sale_con_cero();
}

#[test]
fn http_032_en_http2_se_despide_termina_lo_empezado_y_rechaza_lo_nuevo() {
    let (mut proceso, puerto) = arrancar();
    let mut c = conectar_h2(puerto);
    pedir(&mut c, 1, "POST", "/eco", 0);
    datos(&mut c, 0, b"hola,");
    thread::sleep(Duration::from_millis(200));
    proceso.terminar();
    pedir(&mut c, 3, "GET", "/", FIN_FLUJO);
    datos(&mut c, FIN_FLUJO, b"adios");
    let (mut eco, mut adios, mut rechazo) = (Vec::new(), None, None);
    while let Ok(t) = Trama::leer(&mut c, 1 << 24) {
        match (t.tipo, t.flujo) {
            (DATA, 1) => eco.extend(t.carga),
            (GOAWAY, _) => adios = adios.or(Some(t.carga)),
            (RST_STREAM, 3) => rechazo = Some(t.carga),
            _ => {}
        }
    }
    assert_eq!(eco, b"hola,adios", "HTTP-032: lo que ya llegaba se termina");
    assert_eq!(adios.as_deref(), Some(&[0, 0, 0, 1, 0, 0, 0, 0][..]), "HTTP-032: GOAWAY NO_ERROR con el último flujo");
    assert_eq!(rechazo, Some((Error::Rechazado as u32).to_be_bytes().to_vec()), "HTTP-032: lo nuevo, REFUSED_STREAM");
    proceso.sale_con_cero();
}

#[test]
fn http_032_una_descarga_de_http2_llega_entera() {
    let (mut proceso, puerto) = arrancar();
    let mut c = conectar_h2(puerto);
    pedir(&mut c, 1, "GET", "/descarga", FIN_FLUJO);
    while Trama::leer(&mut c, 1 << 24).unwrap().tipo != HEADERS {}
    proceso.terminar();
    let mut recibidos = 0;
    while let Ok(t) = Trama::leer(&mut c, 1 << 24) {
        if t.tipo == DATA {
            recibidos += t.carga.len();
        }
    }
    assert_eq!(recibidos, 32 << 20, "HTTP-032: los 32 MiB");
    proceso.sale_con_cero();
}

#[test]
fn http_032_las_peticiones_encadenadas_que_ya_llegaron_se_contestan() {
    for largo in [10, 100_000] {
        let (mut proceso, puerto) = arrancar();
        let mut c = conectar(puerto);
        write!(c, "POST /eco HTTP/1.1\r\nHost: a\r\nContent-Length: {largo}\r\n\r\n").unwrap();
        thread::sleep(Duration::from_millis(200));
        proceso.terminar();
        let resto = "x".repeat(largo) + &"GET / HTTP/1.1\r\nHost: a\r\n\r\n".repeat(2);
        c.write_all(resto.as_bytes()).unwrap();
        let mut todo = String::new();
        c.read_to_string(&mut todo).unwrap();
        assert_eq!(todo.matches("HTTP/1.1 200").count(), 3, "HTTP-032: las tres, tras un cuerpo de {largo}");
        assert_eq!(todo.matches("Connection: close").count(), 1, "HTTP-032: y solo la última cierra");
        proceso.sale_con_cero();
    }
}

#[test]
fn http_032_unas_cabeceras_de_http2_a_medias_no_se_pierden() {
    let cabeceras = [(":method", "GET"), (":scheme", "http"), (":path", "/")].map(|(n, v)| (n.into(), v.into()));
    let bloque = Codificador::codificar(&cabeceras);
    let mut entera = Vec::new();
    Trama { tipo: HEADERS, banderas: FIN_CABECERAS | FIN_FLUJO, flujo: 1, carga: bloque.clone() }.escribir(&mut entera).unwrap();
    let mut partida = Vec::new();
    Trama { tipo: HEADERS, banderas: FIN_FLUJO, flujo: 1, carga: bloque[..1].to_vec() }.escribir(&mut partida).unwrap();
    let corte = partida.len();
    Trama { tipo: CONTINUATION, banderas: FIN_CABECERAS, flujo: 1, carga: bloque[1..].to_vec() }.escribir(&mut partida).unwrap();
    for (octetos, corte) in [(&entera, 5), (&entera, 10), (&partida, corte)] {
        let (mut proceso, puerto) = arrancar();
        let mut c = conectar_h2(puerto);
        thread::sleep(Duration::from_millis(200));
        c.write_all(&octetos[..corte]).unwrap();
        thread::sleep(Duration::from_millis(200));
        proceso.terminar();
        c.write_all(&octetos[corte..]).unwrap();
        let mut cuerpo = Vec::new();
        while let Ok(t) = Trama::leer(&mut c, 1 << 24) {
            if t.tipo == DATA {
                cuerpo.extend(t.carga);
            }
        }
        assert_eq!(cuerpo, b"cero, conforme\n", "HTTP-032: cortada en el octeto {corte}");
        proceso.sale_con_cero();
    }
}
