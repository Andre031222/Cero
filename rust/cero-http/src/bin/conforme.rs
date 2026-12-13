use std::env;
use std::io::{self, Error, ErrorKind};
use std::time::Duration;

use cero_http::{servidor, Contexto, Plazos, Respuesta};

fn main() -> io::Result<()> {
    let mut args = env::args().skip(1);
    let puerto = args.next();
    let plazos = match args.next() {
        None => Plazos::default(),
        Some(ms) => {
            let ms: u64 = ms.parse().map_err(|_| Error::new(ErrorKind::InvalidInput, "plazo en ms"))?;
            let plazo = Duration::from_millis(ms);
            Plazos { sin_avance: plazo, escritura: plazo, inactividad: 2 * plazo, ..Plazos::default() }
        }
    };
    let eco = |c: &Contexto| Respuesta { cuerpo: c.peticion.cuerpo.clone(), ..Respuesta::texto("") };
    let conforme = servidor()
        .get("/", |_| "cero, conforme\n")
        .get("/eco", eco)
        .post("/eco", eco)
        .get("/grande", |_| "x".repeat(1 << 20))
        .get("/descarga", |_| "x".repeat(32 << 20))
        .plazos(plazos);
    match puerto {
        None => conforme.escuchar(),
        Some(p) => {
            let p = p.parse().map_err(|_| Error::new(ErrorKind::InvalidInput, "puerto"))?;
            conforme.puerto(p).escuchar()
        }
    }
}
