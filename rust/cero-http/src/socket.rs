use std::io::{self, ErrorKind, Write};
use std::net::TcpStream;
use std::time::{Duration, Instant};

#[derive(Debug, Clone, Copy)]
pub struct Plazos {
    pub sin_avance: Duration,
    pub escritura: Duration,
    pub inactividad: Duration,
    pub apagado: Duration,
}

impl Default for Plazos {
    fn default() -> Plazos {
        Plazos {
            sin_avance: Duration::from_secs(30),
            escritura: Duration::from_secs(60),
            inactividad: Duration::from_secs(120),
            apagado: Duration::from_secs(10),
        }
    }
}

impl Plazos {
    pub fn validos(&self) -> bool {
        [self.sin_avance, self.escritura, self.inactividad, self.apagado].iter().all(|p| !p.is_zero())
    }
}

#[derive(Debug, Clone, Copy)]
pub struct Limites {
    pub en_vuelo: usize,
    pub cuerpo: usize,
}

impl Default for Limites {
    fn default() -> Limites {
        Limites { en_vuelo: 32 << 20, cuerpo: 10 << 20 }
    }
}

impl Limites {
    pub fn validos(&self) -> bool {
        self.en_vuelo > 0 && self.cuerpo > 0
    }
}

const TROZO: usize = 1 << 20;
const PIEZA: usize = 4 * 1024;

pub fn mandar_todo(socket: &mut TcpStream, datos: &[u8], plazos: &Plazos) -> io::Result<()> {
    mandar(socket, datos, plazos).inspect_err(|_| cortar_en_seco(socket))
}

#[cfg(unix)]
fn cortar_en_seco(socket: &TcpStream) {
    use std::os::fd::AsRawFd;

    const LINUX: bool = cfg!(any(target_os = "linux", target_os = "android"));
    const SOL_SOCKET: i32 = if LINUX { 1 } else { 0xffff };
    const SO_LINGER: i32 = if LINUX { 13 } else { 0x80 };

    unsafe extern "C" {
        fn setsockopt(descriptor: i32, nivel: i32, opcion: i32, valor: *const [i32; 2], largo: u32) -> i32;
    }

    unsafe { setsockopt(socket.as_raw_fd(), SOL_SOCKET, SO_LINGER, &[1, 0], 8) };
}

#[cfg(not(unix))]
fn cortar_en_seco(_: &TcpStream) {}

fn mandar(socket: &mut TcpStream, datos: &[u8], plazos: &Plazos) -> io::Result<()> {
    for trozo in datos.chunks(TROZO) {
        let hasta = Instant::now() + plazos.escritura;
        let mut resto = trozo;
        while !resto.is_empty() {
            let queda = hasta.saturating_duration_since(Instant::now());
            if queda < Duration::from_millis(1) {
                return Err(ErrorKind::TimedOut.into());
            }
            socket.set_write_timeout(Some(queda.min(plazos.sin_avance)))?;
            match socket.write(&resto[..resto.len().min(PIEZA)]) {
                Ok(0) => return Err(ErrorKind::WriteZero.into()),
                Ok(n) => resto = &resto[n..],
                Err(e) if e.kind() == ErrorKind::Interrupted => {}
                Err(e) => return Err(e),
            }
        }
    }
    Ok(())
}
