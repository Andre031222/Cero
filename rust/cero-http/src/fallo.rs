use crate::contexto::Respuesta;
use crate::json::Json;
use std::error::Error;
use std::fmt;

const SIN_FORMA: &str = "la respuesta tiene un número que JSON no representa";

#[derive(Debug, Clone, PartialEq)]
pub struct Fallo {
    pub estado: u16,
    pub mensaje: String,
    pub detalle: Option<Json>,
}

impl Fallo {
    pub fn nuevo(estado: u16, mensaje: &str) -> Fallo {
        Fallo { estado, mensaje: mensaje.into(), detalle: None }
    }

    pub fn detallado(estado: u16, mensaje: &str, detalle: Json) -> Fallo {
        Fallo { detalle: Some(detalle), ..Fallo::nuevo(estado, mensaje) }
    }

    pub(crate) fn sin_forma(&self) -> bool {
        self.estado == 500 && self.mensaje == SIN_FORMA
    }

    pub(crate) fn contable(&self) -> bool {
        self.estado < 500
    }
}

impl fmt::Display for Fallo {
    fn fmt(&self, f: &mut fmt::Formatter) -> fmt::Result {
        write!(f, "{} ({})", self.mensaje, self.estado)
    }
}

impl Error for Fallo {}

pub trait EnRespuesta {
    fn en_respuesta(self) -> Result<Respuesta, Fallo>;
}

impl EnRespuesta for Respuesta {
    fn en_respuesta(self) -> Result<Respuesta, Fallo> {
        Ok(self)
    }
}

impl EnRespuesta for Json {
    fn en_respuesta(self) -> Result<Respuesta, Fallo> {
        if !self.representable() {
            return Err(Fallo::nuevo(500, SIN_FORMA));
        }
        Ok(Respuesta::json(self))
    }
}

impl EnRespuesta for &str {
    fn en_respuesta(self) -> Result<Respuesta, Fallo> {
        Ok(Respuesta::texto(self))
    }
}

impl EnRespuesta for String {
    fn en_respuesta(self) -> Result<Respuesta, Fallo> {
        Ok(Respuesta::texto(self))
    }
}

impl EnRespuesta for () {
    fn en_respuesta(self) -> Result<Respuesta, Fallo> {
        Ok(Respuesta::nada())
    }
}

impl<T: EnRespuesta> EnRespuesta for Result<T, Fallo> {
    fn en_respuesta(self) -> Result<Respuesta, Fallo> {
        self?.en_respuesta()
    }
}
