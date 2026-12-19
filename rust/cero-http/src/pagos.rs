use crate::contexto::{Contexto, Respuesta};
use crate::cripto::{de_hex, hex, hmac_sha256, iguales, sha256};
use crate::fallo::{EnRespuesta, Fallo};
use crate::json;
use crate::observabilidad::{Log, Nivel};
use crate::peticion::{es_token, Peticion};
use crate::sesion;
use std::collections::HashMap;
use std::panic::{catch_unwind, AssertUnwindSafe};
use std::sync::mpsc::{self, RecvTimeoutError};
use std::sync::Mutex;
use std::thread;
use std::time::{Duration, Instant, SystemTime, UNIX_EPOCH};

pub const SECRETO_MINIMO: usize = 16;
pub const TOPE_GUARDADA: usize = 1 << 20;
pub const TOPE_AVISO: usize = 1 << 20;
const PURGA: Duration = Duration::from_secs(1);
const RETENCION: Duration = Duration::from_secs(24 * 3600);
const RECHAZADA: &str = "firma inválida";

#[derive(Clone)]
pub struct Firma {
    secreto: Vec<u8>,
    cabecera: String,
    tolerancia: Duration,
}

impl Firma {
    pub fn nueva(secreto: &str) -> Firma {
        Firma {
            secreto: secreto.as_bytes().to_vec(),
            cabecera: "Firma".into(),
            tolerancia: Duration::from_secs(300),
        }
    }

    pub fn cabecera(mut self, nombre: &str) -> Firma {
        self.cabecera = nombre.into();
        self
    }

    pub fn tolerancia(mut self, t: Duration) -> Firma {
        self.tolerancia = t;
        self
    }

    pub(crate) fn valida(&self) -> bool {
        self.secreto.len() >= SECRETO_MINIMO && !self.cabecera.is_empty() && self.cabecera.bytes().all(es_token)
    }

    pub fn firmar(&self, t: u64, cuerpo: &[u8]) -> String {
        hex(&hmac_sha256(&self.secreto, &[t.to_string().as_bytes(), b".", cuerpo]))
    }
}

impl From<&str> for Firma {
    fn from(secreto: &str) -> Firma {
        Firma::nueva(secreto)
    }
}

impl From<&String> for Firma {
    fn from(secreto: &String) -> Firma {
        Firma::nueva(secreto)
    }
}

impl From<String> for Firma {
    fn from(secreto: String) -> Firma {
        Firma::nueva(&secreto)
    }
}

pub(crate) struct Aviso {
    firma: Firma,
    vistos: Mutex<HashMap<[u8; 32], (u64, bool)>>,
}

type Accion = Box<dyn Fn(&Contexto) -> Result<Respuesta, Fallo> + Send + Sync>;

impl Aviso {
    pub(crate) fn nuevo(firma: Firma) -> Aviso {
        Aviso { firma, vistos: Mutex::new(HashMap::new()) }
    }

    pub(crate) fn envolver<R: EnRespuesta>(
        self,
        f: impl Fn(&Contexto) -> R + Send + Sync + 'static,
    ) -> Accion {
        Box::new(move |c| self.atender(c, &f))
    }

    fn atender<R: EnRespuesta>(&self, c: &Contexto, f: &impl Fn(&Contexto) -> R) -> Result<Respuesta, Fallo> {
        let p = c.peticion;
        if p.cuerpo.len() > TOPE_AVISO {
            return Ok(Respuesta::texto("cuerpo demasiado grande").estado(413));
        }
        let nombre = self.firma.cabecera.to_ascii_lowercase();
        let valor = p.cabecera(&nombre).filter(|_| !p.repetidas.contains(&nombre));
        let Some((t, texto_t, firmas)) = leer_firma(valor) else {
            return Ok(Respuesta::texto("falta una firma legible").estado(400));
        };
        let ahora = ahora();
        let tolerancia = self.firma.tolerancia.as_secs();
        let esperada = hmac_sha256(&self.firma.secreto, &[texto_t.as_bytes(), b".", &p.cuerpo]);
        let coincide = firmas.iter().fold(false, |ya, v| {
            let una = de_hex(v).is_some_and(|o| iguales(&o, &esperada));
            ya | una
        });
        if ahora.abs_diff(t) > tolerancia || !coincide {
            return Ok(Respuesta::texto(RECHAZADA).estado(401).cabecera("WWW-Authenticate", "Firma"));
        }
        {
            let mut vistos = self.vistos.lock().map_err(|_| Fallo::nuevo(500, "avisos envenenados"))?;
            vistos.retain(|_, (visto, hecho)| !*hecho || ahora.abs_diff(*visto) <= tolerancia);
            match vistos.get(&esperada) {
                Some((_, true)) => return Ok(Respuesta::nada()),
                Some((_, false)) => return Ok(Respuesta::texto("el mismo aviso sigue en curso").estado(409)),
                None => {}
            }
            if std::str::from_utf8(&p.cuerpo).ok().and_then(|s| json::leer(s).ok()).is_none() {
                return Ok(Respuesta::texto("el cuerpo no es JSON válido").estado(400));
            }
            vistos.insert(esperada, (t, false));
        }
        let hecho = catch_unwind(AssertUnwindSafe(|| f(c).en_respuesta()));
        let fallo = match hecho {
            Ok(Ok(r)) if (200..300).contains(&r.estado) => {
                if let Ok(mut vistos) = self.vistos.lock() {
                    vistos.insert(esperada, (t, true));
                }
                return Ok(r);
            }
            Ok(Ok(r)) => Fallo::nuevo(500, &format!("la acción del aviso respondió {}", r.estado)),
            Ok(Err(f)) => Fallo::nuevo(500, &f.mensaje),
            Err(_) => Fallo::nuevo(500, "pánico en la acción del aviso"),
        };
        if let Ok(mut vistos) = self.vistos.lock() {
            vistos.remove(&esperada);
        }
        Err(fallo)
    }
}

fn ahora() -> u64 {
    SystemTime::now().duration_since(UNIX_EPOCH).map_or(0, |d| d.as_secs())
}

fn leer_firma(valor: Option<&str>) -> Option<(u64, &str, Vec<&str>)> {
    let mut t = None;
    let mut firmas = Vec::new();
    for parte in valor?.split(',') {
        let (k, v) = parte.trim().split_once('=')?;
        match k {
            "t" if t.is_none() && !v.is_empty() && v.bytes().all(|b| b.is_ascii_digit()) => {
                t = Some((v.parse().ok()?, v));
            }
            "t" => return None,
            "v1" => firmas.push(v),
            _ => {}
        }
    }
    let (t, texto) = t?;
    (!firmas.is_empty()).then_some((t, texto, firmas))
}

#[derive(Clone, Debug, PartialEq)]
pub struct Guardada {
    pub estado: u16,
    pub tipo: String,
    pub cuerpo: Vec<u8>,
    pub extra: Vec<(String, String)>,
}

#[derive(Clone, Debug, PartialEq)]
pub enum Desenlace {
    Guardada(Guardada),
    NoCabe,
    Libre,
}

#[derive(Debug, PartialEq)]
pub enum Reserva {
    Nueva(u64),
    EnCurso,
    OtraHuella,
    Hecha(Guardada),
    NoCabe,
    Lleno,
}

pub trait Operaciones: Send + Sync {
    fn reservar(&self, llave: &str, huella: &str) -> Result<Reserva, String>;
    fn terminar(&self, llave: &str, ficha: u64, desenlace: Desenlace) -> Result<(), String>;

    fn arriendo(&self) -> Option<Duration> {
        None
    }

    fn renovar(&self, _llave: &str, _ficha: u64) -> Result<(), String> {
        Ok(())
    }
}

impl Guardada {
    fn octetos(&self) -> usize {
        self.tipo.len() + self.cuerpo.len() + self.extra.iter().map(|(n, v)| n.len() + v.len()).sum::<usize>()
    }
}

struct Entrada {
    huella: String,
    ficha: u64,
    hecha: Option<(Desenlace, Instant)>,
}

impl Entrada {
    fn octetos(&self) -> usize {
        match &self.hecha {
            None => TOPE_GUARDADA,
            Some((Desenlace::Guardada(g), _)) => g.octetos(),
            Some(_) => 0,
        }
    }
}

struct Estado {
    entradas: HashMap<String, Entrada>,
    octetos: usize,
    fichas: u64,
    purgado: Instant,
}

impl Estado {
    fn quitar(&mut self, llave: &str) {
        if let Some(e) = self.entradas.remove(llave) {
            self.octetos -= e.octetos();
        }
    }
}

pub struct Memoria {
    estado: Mutex<Estado>,
    max_entradas: usize,
    max_octetos: usize,
    retencion: Duration,
}

impl Memoria {
    pub fn nueva(max_entradas: usize, max_octetos: usize, retencion: Duration) -> Memoria {
        let estado = Estado { entradas: HashMap::new(), octetos: 0, fichas: 0, purgado: Instant::now() };
        Memoria { estado: Mutex::new(estado), max_entradas, max_octetos, retencion }
    }

    fn vencida(&self, e: &Entrada) -> bool {
        e.hecha.as_ref().is_some_and(|(_, cuando)| cuando.elapsed() > self.retencion)
    }

    fn lleno(&self, e: &Estado) -> bool {
        e.entradas.len() >= self.max_entradas || e.octetos + TOPE_GUARDADA > self.max_octetos
    }
}

impl Default for Memoria {
    fn default() -> Memoria {
        Memoria::nueva(100_000, 256 << 20, RETENCION)
    }
}

impl Operaciones for Memoria {
    fn reservar(&self, llave: &str, huella: &str) -> Result<Reserva, String> {
        let mut estado = self.estado.lock().map_err(|_| "almacén envenenado")?;
        if estado.entradas.get(llave).is_some_and(|e| self.vencida(e)) {
            estado.quitar(llave);
        }
        if let Some(e) = estado.entradas.get(llave) {
            return Ok(match &e.hecha {
                _ if e.huella != huella => Reserva::OtraHuella,
                Some((Desenlace::Guardada(g), _)) => Reserva::Hecha(g.clone()),
                Some(_) => Reserva::NoCabe,
                None => Reserva::EnCurso,
            });
        }
        if self.lleno(&estado) && estado.purgado.elapsed() >= PURGA {
            estado.purgado = Instant::now();
            let vencidas: Vec<String> =
                estado.entradas.iter().filter(|(_, e)| self.vencida(e)).map(|(k, _)| k.clone()).collect();
            for k in vencidas {
                estado.quitar(&k);
            }
        }
        if self.lleno(&estado) {
            return Ok(Reserva::Lleno);
        }
        estado.fichas += 1;
        let ficha = estado.fichas;
        estado.octetos += TOPE_GUARDADA;
        estado.entradas.insert(llave.into(), Entrada { huella: huella.into(), ficha, hecha: None });
        Ok(Reserva::Nueva(ficha))
    }

    fn terminar(&self, llave: &str, ficha: u64, desenlace: Desenlace) -> Result<(), String> {
        let mut estado = self.estado.lock().map_err(|_| "almacén envenenado")?;
        let Some(e) = estado.entradas.get_mut(llave).filter(|e| e.ficha == ficha && e.hecha.is_none()) else {
            return Ok(());
        };
        if desenlace == Desenlace::Libre {
            estado.quitar(llave);
            return Ok(());
        }
        e.hecha = Some((desenlace, Instant::now()));
        let despues = e.octetos();
        estado.octetos = estado.octetos - TOPE_GUARDADA + despues;
        Ok(())
    }
}

struct Pendiente<'a> {
    almacen: &'a dyn Operaciones,
    llave: &'a str,
    ficha: u64,
    log: &'a Log,
}

impl Pendiente<'_> {
    fn terminar(self, desenlace: Desenlace) {
        if let Err(e) = self.almacen.terminar(self.llave, self.ficha, desenlace) {
            self.log.escribir(Nivel::Error, "el almacén de idempotencia no pudo terminar: {}", &[&e]);
        }
        std::mem::forget(self);
    }
}

impl Drop for Pendiente<'_> {
    fn drop(&mut self) {
        let _ = self.almacen.terminar(self.llave, self.ficha, Desenlace::Libre);
    }
}

pub(crate) fn idempotente(
    almacen: &dyn Operaciones,
    p: &Peticion,
    log: &Log,
    correr: impl FnOnce() -> (Respuesta, bool),
) -> Respuesta {
    if p.metodo != "POST" && p.metodo != "PATCH" {
        return correr().0;
    }
    let Some(valor) = p.cabecera("idempotency-key") else { return correr().0 };
    let Some(clave) = clave_valida(valor) else {
        return Respuesta::texto("Idempotency-Key inválida").estado(400);
    };
    let autorizacion = p.cabecera("authorization").unwrap_or("");
    let sesion = sesion::id_de_cookie(p.cabecera("cookie")).unwrap_or("");
    let llave = hex(&sha256(&[autorizacion.as_bytes(), b"\n", sesion.as_bytes(), b"\n", clave.as_bytes()]));
    let huella = hex(&sha256(&[p.metodo.as_bytes(), b" ", p.destino.as_bytes(), b"\n", &sha256(&[&p.cuerpo])]));
    let ficha = match almacen.reservar(&llave, &huella) {
        Ok(Reserva::Nueva(ficha)) => ficha,
        Ok(Reserva::EnCurso) => return Respuesta::texto("la operación sigue en curso").estado(409),
        Ok(Reserva::NoCabe) => {
            return Respuesta::texto("la primera respuesta no se pudo guardar; la operación no se repite").estado(409)
        }
        Ok(Reserva::OtraHuella) => {
            return Respuesta::texto("la Idempotency-Key ya se usó con otra petición").estado(422)
        }
        Ok(Reserva::Hecha(g)) => {
            let mut r = Respuesta { estado: g.estado, tipo: g.tipo, cuerpo: g.cuerpo, extra: g.extra };
            r.extra.push(("Idempotent-Replayed".into(), "true".into()));
            return r;
        }
        Ok(Reserva::Lleno) => return lleno(),
        Err(e) => {
            log.escribir(Nivel::Error, "el almacén de idempotencia no pudo reservar: {}", &[&e]);
            return lleno();
        }
    };
    let pendiente = Pendiente { almacen, llave: &llave, ficha, log };
    let (r, sin_forma) = match almacen.arriendo() {
        Some(plazo) => latir(&pendiente, plazo / 2, correr),
        None => correr(),
    };
    let guardada = Guardada {
        estado: r.estado,
        tipo: r.tipo.clone(),
        cuerpo: r.cuerpo.clone(),
        extra: r.extra.iter().filter(|(n, _)| !n.eq_ignore_ascii_case("set-cookie")).cloned().collect(),
    };
    let desenlace = if sin_forma {
        Desenlace::NoCabe
    } else if r.estado >= 500 {
        Desenlace::Libre
    } else if guardada.octetos() > TOPE_GUARDADA {
        log.escribir(Nivel::Aviso, "una respuesta de {} octetos a {} {} no se guarda: pasa de 1 MiB",
                     &[&guardada.octetos().to_string(), &p.metodo, p.camino()]);
        Desenlace::NoCabe
    } else {
        Desenlace::Guardada(guardada)
    };
    pendiente.terminar(desenlace);
    r
}

fn lleno() -> Respuesta {
    Respuesta::texto("sin lugar para más operaciones").estado(503).cabecera("Retry-After", "60")
}

fn latir(pendiente: &Pendiente, cada: Duration, correr: impl FnOnce() -> (Respuesta, bool)) -> (Respuesta, bool) {
    let (fin, espera) = mpsc::channel::<()>();
    thread::scope(|s| {
        s.spawn(move || {
            while espera.recv_timeout(cada) == Err(RecvTimeoutError::Timeout) {
                if let Err(e) = pendiente.almacen.renovar(pendiente.llave, pendiente.ficha) {
                    pendiente.log.escribir(Nivel::Error, "el almacén de idempotencia no pudo renovar: {}", &[&e]);
                }
            }
        });
        let _fin = fin;
        correr()
    })
}

fn clave_valida(valor: &str) -> Option<&str> {
    let clave = valor.strip_prefix('"').and_then(|v| v.strip_suffix('"')).unwrap_or(valor);
    let buena = (1..=255).contains(&clave.len())
        && clave.bytes().all(|b| b.is_ascii_alphanumeric() || b"-_.:".contains(&b));
    buena.then_some(clave)
}
