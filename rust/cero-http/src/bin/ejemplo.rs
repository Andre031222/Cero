use cero_http::observabilidad::{Salud, Veredicto};
use cero_http::seguridad::{Cors, Origenes};
use cero_http::{json, servidor, Fallo, Respuesta};
use std::io;
use std::time::Duration;

fn main() -> io::Result<()> {
    servidor()
        .cors(Cors {
            origenes: Origenes::Lista(vec!["https://cero.ginit.dev".into()]),
            credenciales: true,
            metodos: vec!["GET".into(), "POST".into()],
            cabeceras: vec!["Content-Type".into(), "X-CSRF-Token".into()],
            max_age: 600,
        })
        .limitador(100, Duration::from_secs(60))
        .csrf(&["/hooks"])
        .salud(
            Salud::nueva()
                .comprobacion("memoria", || Veredicto::Bien)
                .comprobacion("disco", || Veredicto::Bien),
        )
        .get("/", |_| Respuesta::html("<h1>Cero</h1><p>El mismo framework, en Rust.</p>"))
        .get("/saludo/{nombre}", |c| format!("hola, {}", c.variable("nombre")))
        .get("/notas/{id}", |c| {
            let id = c.variable_como::<u32>("id")?;
            Ok(json!({"id": id, "titulo": format!("nota {id}")}))
        })
        .get("/entrar", |c| {
            let sesion = c.abrir_sesion().ok_or_else(|| Fallo::nuevo(500, "no se pudo abrir la sesión"))?;
            let mut g = sesion.lock().map_err(|_| Fallo::nuevo(500, "sesión envenenada"))?;
            let _ = g.poner("quien", &c.consulta("como").unwrap_or_else(|| "anónimo".into()));
            let _ = g.poner("csrf", "un-token-de-ejemplo");
            Ok("sesión abierta")
        })
        .get("/quien", |c| {
            let sesion = c.sesion().ok_or_else(|| Fallo::nuevo(401, "sin sesión"))?;
            let quien = sesion.lock().ok().and_then(|g| g.leer("quien").ok().flatten().cloned());
            Ok(quien.unwrap_or_else(|| "desconocido".into()))
        })
        .post("/notas", |c| {
            if c.cuerpo_texto().trim().is_empty() {
                return Err(Fallo::detallado(422, "cuerpo vacío", json!({"campos": {"cuerpo": "no puede estar vacío"}})));
            }
            let titulo = c
                .cuerpo_json()
                .ok()
                .and_then(|j| j.get("titulo").and_then(|t| t.texto().map(str::to_string)))
                .or_else(|| c.campo("titulo"))
                .unwrap_or_else(|| "sin título".into());
            Ok(json!({"creada": true, "titulo": titulo}))
        })
        .get("/metricas", |_| json!({}))
        .escuchar()
}
