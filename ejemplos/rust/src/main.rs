use cero_http::{json, servidor};
use std::io;

fn main() -> io::Result<()> {
    servidor()
        .get("/", |_| json!({"hola": "mundo"}))
        .get("/saludo/{nombre}", |c| json!({"saludo": format!("hola, {}", c.variable("nombre"))}))
        .post("/eco", |c| c.cuerpo_json())
        .escuchar()
}
