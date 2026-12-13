use std::net::{TcpListener, TcpStream};
use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
use std::thread::sleep;
use std::time::{Duration, Instant};

const PASO: Duration = Duration::from_millis(50);

static PEDIDA: AtomicBool = AtomicBool::new(false);
static EN_MARCHA: AtomicUsize = AtomicUsize::new(0);

pub struct EnMarcha(());

impl EnMarcha {
    pub fn nueva() -> EnMarcha {
        EN_MARCHA.fetch_add(1, Ordering::SeqCst);
        EnMarcha(())
    }
}

impl Drop for EnMarcha {
    fn drop(&mut self) {
        EN_MARCHA.fetch_sub(1, Ordering::SeqCst);
    }
}

pub fn pedida() -> bool {
    PEDIDA.load(Ordering::SeqCst)
}

#[cfg(unix)]
pub fn atender_sigterm() {
    const SIGTERM: i32 = 15;

    unsafe extern "C" {
        fn signal(senal: i32, accion: extern "C" fn(i32)) -> usize;
    }

    extern "C" fn anotar(_: i32) {
        PEDIDA.store(true, Ordering::SeqCst);
    }

    unsafe { signal(SIGTERM, anotar) };
}

#[cfg(not(unix))]
pub fn atender_sigterm() {}

pub fn esperar(oyente: TcpListener, margen: Duration) {
    while !pedida() {
        sleep(PASO);
    }
    let limite = Instant::now() + margen;
    let _ = oyente.set_nonblocking(true);
    let _ = oyente.local_addr().and_then(|d| TcpStream::connect_timeout(&d, margen.min(Duration::from_secs(1))));
    drop(oyente);
    sleep(PASO);
    while EN_MARCHA.load(Ordering::SeqCst) > 0 && Instant::now() < limite {
        sleep(PASO);
    }
}
