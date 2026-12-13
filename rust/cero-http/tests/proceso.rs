use std::net::{TcpListener, TcpStream};
use std::process::{Child, Command, Stdio};
use std::thread;
use std::time::{Duration, Instant};

struct Proceso(Child);

impl Drop for Proceso {
    fn drop(&mut self) {
        let _ = self.0.kill();
        let _ = self.0.wait();
    }
}

fn puerto_libre() -> u16 {
    TcpListener::bind("127.0.0.1:0").unwrap().local_addr().unwrap().port()
}

fn arrancar() -> (Proceso, u16) {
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
