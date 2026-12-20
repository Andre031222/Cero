use std::env;
use std::io::{self, Error, ErrorKind};
use std::sync::atomic::{AtomicU64, Ordering};
use std::sync::Arc;
use std::thread;
use std::time::Duration;

use cero_http::{json, servidor, Contexto, Fallo, Plazos, Respuesta};

const SECRETO: &str = "cero-conformidad-pagos-no-es-un-secreto";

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
    let avisos = Arc::new(AtomicU64::new(0));
    let cobros = Arc::new(AtomicU64::new(0));
    let (a, b, ca, cb) = (Arc::clone(&avisos), Arc::clone(&cobros), Arc::clone(&avisos), Arc::clone(&cobros));
    let conforme = servidor()
        .get("/", |_| "cero, conforme\n")
        .get("/eco", eco)
        .post("/eco", eco)
        .post("/cabecera", |c| Respuesta::texto("ok").cabecera("X-Valor", &String::from_utf8_lossy(&c.peticion.cuerpo)))
        .get("/grande", |_| "x".repeat(1 << 20))
        .get("/descarga", |_| "x".repeat(32 << 20))
        .aviso("/pagos/aviso", SECRETO, move |c| {
            let evento = c.cuerpo_json()?;
            if evento.get("tipo").and_then(|t| t.texto()) == Some("falla") {
                return Err(Fallo::nuevo(500, "el aviso pidió fallar"));
            }
            if let Some(ms) = evento.get("espera").and_then(|e| e.entero()) {
                thread::sleep(Duration::from_millis(ms.clamp(0, 5000) as u64));
            }
            a.fetch_add(1, Ordering::SeqCst);
            Ok(json!({"id": evento.get("id").and_then(|i| i.texto()).unwrap_or("")}))
        })
        .post("/pagos/cobro", move |c| {
            let pedido = c.cuerpo_json()?;
            let n = b.fetch_add(1, Ordering::SeqCst) + 1;
            if let Some(ms) = pedido.get("espera").and_then(|e| e.entero()) {
                thread::sleep(Duration::from_millis(ms.clamp(0, 5000) as u64));
            }
            if pedido.get("falla").and_then(|f| f.bool()) == Some(true) {
                return Err(Fallo::nuevo(500, "el cobro pidió fallar"));
            }
            if pedido.get("irrepresentable").and_then(|f| f.bool()) == Some(true) {
                return Ok(json!({"cobro": n, "monto": f64::NAN}));
            }
            let monto = pedido.get("monto").and_then(|m| m.numero());
            Ok(match pedido.get("relleno").and_then(|r| r.entero()) {
                Some(largo) => json!({"cobro": n, "monto": monto, "relleno": "a".repeat(largo.clamp(0, 1 << 20) as usize)}),
                None => json!({"cobro": n, "monto": monto}),
            })
        })
        .post("/pagos/protegido", |_| "protegido")
        .usar(|c, siguiente| {
            if c.peticion.camino() == "/pagos/protegido" {
                c.token_csrf();
            }
            siguiente(c)
        })
        .get("/pagos/cuenta", move |_| json!({"avisos": ca.load(Ordering::SeqCst), "cobros": cb.load(Ordering::SeqCst)}))
        .csrf(&["/eco", "/cabecera", "/pagos/cobro"])
        .idempotente()
        .plazos(plazos);
    match puerto {
        None => conforme.escuchar(),
        Some(p) => {
            let p = p.parse().map_err(|_| Error::new(ErrorKind::InvalidInput, "puerto"))?;
            conforme.puerto(p).escuchar()
        }
    }
}
