use crate::contexto::{Contexto, Respuesta};
use crate::fallo::{EnRespuesta, Fallo};
use crate::pagos::{self, Aviso, Firma, Memoria, Operaciones};
use crate::observabilidad::{self, Log, Metricas, Nivel, Salud, SIN_RUTA};
use crate::http2;
use crate::json;
use crate::parada::{self, EnMarcha};
use crate::peticion::{self, decimal, Peticion};
use crate::registro::Registro;
use crate::ruta::{Captura, Patron, Resolucion, Router};
use crate::seguridad::{self, Cabeceras, Cors, Decision, Limitador};
use crate::sesion::{self, Almacen, Sesion, Sesiones};
use crate::socket::{mandar_todo, Limites, Plazos};
use std::any::Any;
use std::collections::HashMap;
use std::env;
use std::io::{self, BufRead, BufReader, Cursor, ErrorKind, Read};
use std::net::{TcpListener, TcpStream};
use std::panic::{catch_unwind, AssertUnwindSafe};
use std::sync::{Arc, Mutex};
use std::thread;
use std::time::{Duration, Instant};

type Accion = Box<dyn Fn(&Contexto) -> Result<Respuesta, Fallo> + Send + Sync>;
type AlFallar = Box<dyn Fn(&Contexto, &Fallo) -> Respuesta + Send + Sync>;
pub type Siguiente<'s> = &'s dyn Fn(&Contexto) -> Respuesta;
type Medio = Box<dyn Fn(&Contexto, Siguiente) -> Respuesta + Send + Sync>;

pub struct Servidor {
    router: Router,
    acciones: HashMap<String, Accion>,
    al_fallar: Option<AlFallar>,
    por_defecto: Option<Accion>,
    sin_registrar: Vec<String>,
    medios: Vec<Medio>,
    registro: Registro,
    sesiones: Arc<dyn Sesiones>,
    cabeceras: Cabeceras,
    cors: Option<Cors>,
    limitador: Option<Limitador>,
    metricas: Metricas,
    log: Log,
    salud: Option<Salud>,
    csrf_exento: Vec<String>,
    csrf_activo: bool,
    seguro: bool,
    plazos: Plazos,
    limites: Limites,
    direccion: String,
    puerto: Option<u16>,
    mal_escritas: Vec<String>,
    avisos: Vec<String>,
    idempotencia: Option<Arc<dyn Operaciones>>,
}

pub fn servidor() -> Servidor {
    Servidor {
        router: Router::nuevo(),
        acciones: HashMap::new(),
        al_fallar: None,
        por_defecto: None,
        sin_registrar: Vec::new(),
        medios: Vec::new(),
        registro: Registro::nuevo(),
        sesiones: Arc::new(Almacen::nuevo(
            Duration::from_secs(30 * 60),
            Some(Duration::from_secs(8 * 3600)),
        )),
        cabeceras: Cabeceras::default(),
        cors: None,
        limitador: None,
        metricas: Metricas::nuevas(),
        log: Log::nuevo("cero", Nivel::Info),
        salud: None,
        csrf_exento: Vec::new(),
        csrf_activo: false,
        seguro: false,
        plazos: Plazos::default(),
        limites: Limites::default(),
        direccion: "127.0.0.1".into(),
        puerto: None,
        mal_escritas: Vec::new(),
        avisos: Vec::new(),
        idempotencia: None,
    }
}

impl Servidor {
    pub fn get<R: EnRespuesta>(self, patron: &str, f: impl Fn(&Contexto) -> R + Send + Sync + 'static) -> Servidor {
        self.atajo("GET", patron, f)
    }

    pub fn post<R: EnRespuesta>(self, patron: &str, f: impl Fn(&Contexto) -> R + Send + Sync + 'static) -> Servidor {
        self.atajo("POST", patron, f)
    }

    pub fn put<R: EnRespuesta>(self, patron: &str, f: impl Fn(&Contexto) -> R + Send + Sync + 'static) -> Servidor {
        self.atajo("PUT", patron, f)
    }

    pub fn delete<R: EnRespuesta>(self, patron: &str, f: impl Fn(&Contexto) -> R + Send + Sync + 'static) -> Servidor {
        self.atajo("DELETE", patron, f)
    }

    pub fn patch<R: EnRespuesta>(self, patron: &str, f: impl Fn(&Contexto) -> R + Send + Sync + 'static) -> Servidor {
        self.atajo("PATCH", patron, f)
    }

    pub fn aviso<R: EnRespuesta>(
        mut self,
        camino: &str,
        firma: impl Into<Firma>,
        f: impl Fn(&Contexto) -> R + Send + Sync + 'static,
    ) -> Servidor {
        let firma = firma.into();
        if !firma.valida() {
            self.mal_escritas.push(format!(
                "el aviso {camino} necesita un secreto de {} octetos o más y una cabecera con nombre",
                pagos::SECRETO_MINIMO
            ));
            return self;
        }
        self.avisos.push(format!("POST {camino}"));
        self.registrar("POST", camino, Aviso::nuevo(firma).envolver(f))
    }

    pub fn idempotente(self) -> Servidor {
        self.idempotente_en(Arc::new(Memoria::default()))
    }

    pub fn idempotente_en(mut self, almacen: Arc<dyn Operaciones>) -> Servidor {
        self.idempotencia = Some(almacen);
        self
    }

    fn atajo<R: EnRespuesta>(
        self,
        metodo: &str,
        patron: &str,
        f: impl Fn(&Contexto) -> R + Send + Sync + 'static,
    ) -> Servidor {
        self.registrar(metodo, patron, Box::new(move |c| f(c).en_respuesta()))
    }

    fn registrar(mut self, metodo: &str, patron: &str, accion: Accion) -> Servidor {
        match Patron::nuevo(patron) {
            Ok(p) => {
                let nombre = format!("{metodo} {patron}");
                self.router.agregar(metodo, p, &nombre);
                self.acciones.insert(nombre, accion);
                self
            }
            Err(motivo) => {
                self.mal_escritas.push(motivo);
                self
            }
        }
    }

    fn patrones_mal_escritos(&self) -> Option<String> {
        (!self.mal_escritas.is_empty()).then(|| self.mal_escritas.join("; "))
    }

    pub fn al_fallar(
        mut self,
        f: impl Fn(&Contexto, &Fallo) -> Respuesta + Send + Sync + 'static,
    ) -> Servidor {
        self.al_fallar = Some(Box::new(f));
        self
    }

    pub fn por_defecto<R: EnRespuesta>(
        mut self,
        f: impl Fn(&Contexto) -> R + Send + Sync + 'static,
    ) -> Servidor {
        self.por_defecto = Some(Box::new(move |c| f(c).en_respuesta()));
        self
    }

    pub fn usar(
        mut self,
        f: impl Fn(&Contexto, Siguiente) -> Respuesta + Send + Sync + 'static,
    ) -> Servidor {
        self.medios.push(Box::new(f));
        self
    }

    pub fn sin_registrar(mut self, caminos: &[&str]) -> Servidor {
        self.sin_registrar = caminos.iter().map(ToString::to_string).collect();
        self
    }

    pub fn con(mut self, montar: impl FnOnce(&mut Registro)) -> Servidor {
        montar(&mut self.registro);
        self
    }

    pub fn sesiones(mut self, a: Arc<dyn Sesiones>) -> Servidor {
        self.sesiones = a;
        self
    }

    pub fn cors(mut self, c: Cors) -> Servidor {
        self.cors = Some(c);
        self
    }

    pub fn limitador(mut self, cupo: u32, ventana: Duration) -> Servidor {
        self.limitador = Some(Limitador::nuevo(cupo, ventana));
        self
    }

    pub fn csrf(mut self, exenciones: &[&str]) -> Servidor {
        self.csrf_activo = true;
        self.csrf_exento = exenciones.iter().map(ToString::to_string).collect();
        self
    }

    pub fn salud(mut self, s: Salud) -> Servidor {
        self.salud = Some(s);
        self
    }

    pub fn cabeceras(mut self, c: Cabeceras) -> Servidor {
        self.cabeceras = c;
        self
    }

    pub fn plazos(mut self, p: Plazos) -> Servidor {
        self.plazos = p;
        self
    }

    pub fn limites(mut self, l: Limites) -> Servidor {
        self.limites = l;
        self
    }

    pub fn direccion(mut self, d: &str) -> Servidor {
        self.direccion = d.into();
        self
    }

    pub fn puerto(mut self, p: u16) -> Servidor {
        self.puerto = Some(p);
        self
    }

    pub fn tras_tls(mut self) -> Servidor {
        self.seguro = true;
        self
    }

    pub fn metricas(&self) -> &Metricas {
        &self.metricas
    }

    pub fn log(&self) -> &Log {
        &self.log
    }

    pub fn escuchar(self) -> io::Result<()> {
        let puerto = match self.puerto {
            Some(p) => p,
            None => puerto_del_entorno()?,
        };
        if let Some(motivo) = self.patrones_mal_escritos() {
            return Err(io::Error::new(ErrorKind::InvalidInput, motivo));
        }
        if !self.plazos.validos() || !self.limites.validos() {
            return Err(io::Error::new(
                ErrorKind::InvalidInput,
                "los plazos y los topes tienen que ser mayores que cero",
            ));
        }
        let oyente = TcpListener::bind((self.direccion.as_str(), puerto))?;
        let yo = Arc::new(self);
        yo.log.escribir(Nivel::Info, "cero · escuchando en :{}", &[&puerto.to_string()]);
        parada::atender_sigterm();
        let (suyo, margen) = (oyente.try_clone()?, yo.plazos.apagado);
        thread::Builder::new().spawn(move || Servidor::aceptar(yo, suyo))?;
        parada::esperar(oyente, margen);
        Ok(())
    }

    fn aceptar(yo: Arc<Servidor>, oyente: TcpListener) {
        for conexion in oyente.incoming() {
            match conexion {
                Ok(flujo) => {
                    let yo = Arc::clone(&yo);
                    let _ = thread::Builder::new().spawn(move || Servidor::atender(yo, flujo));
                }
                Err(e) if e.kind() == ErrorKind::WouldBlock => return,
                Err(_) => {}
            }
        }
    }

    fn atender(yo: Arc<Servidor>, mut flujo: TcpStream) {
        let cliente = flujo
            .peer_addr()
            .map(|a| a.ip().to_string())
            .unwrap_or_else(|_| "desconocido".into());
        let (plazos, limites) = (yo.plazos, yo.limites);
        if flujo.set_nonblocking(false).is_err()
            || flujo.set_read_timeout(Some(plazos.inactividad)).is_err()
            || flujo.peek(&mut [0]).is_err()
        {
            return;
        }
        let mut en_marcha = Some(EnMarcha::nueva());

        let prefijo = match http2::conexion::asomar_preambulo(&mut flujo) {
            Ok(Some(visto)) => visto,
            Ok(None) => {
                drop(en_marcha);
                let suyo = Arc::clone(&yo);
                let de_quien = cliente.clone();
                let medidor = Arc::clone(&suyo);
                let atender = Arc::new(move |p: Peticion| suyo.responder(&p, &de_quien));
                let tope = Arc::new(move |p: &Peticion| medidor.tope(p));
                let _ = http2::conexion::servir_con_tope(flujo, http2::Ajustes::default(), atender, tope, plazos, limites);
                return;
            }
            Err(_) => return,
        };

        let Ok(copia) = flujo.try_clone() else { return };
        let mut lector = BufReader::new(Cursor::new(prefijo).chain(copia));
        let yo = &*yo;
        while lector.fill_buf().is_ok_and(|hay| !hay.is_empty()) {
            en_marcha.get_or_insert_with(EnMarcha::nueva);
            match peticion::leer_con_tope(&mut lector, |p| yo.tope(p)) {
                Ok(p) => {
                    let r = yo.responder(&p, &cliente);
                    let parando = parada::pedida();
                    let hay_mas = !lector.buffer().is_empty()
                        || parando && http2::conexion::hay_datos(&mut flujo, Duration::ZERO);
                    let cerrar = cierra(&p) || parando && !hay_mas;
                    if escribir(&mut flujo, &r, p.metodo != "HEAD", cerrar, &plazos).is_err() || cerrar {
                        return;
                    }
                    if !hay_mas {
                        en_marcha = None;
                    }
                    if parando && flujo.set_read_timeout(Some(plazos.inactividad)).is_err() {
                        return;
                    }
                }
                Err(motivo) => {
                    let _ = escribir(&mut flujo, &Respuesta::texto("").estado(motivo.estado()), true, true, &plazos);
                    return;
                }
            }
        }
    }

    fn es_aviso(&self, nombre: &str) -> bool {
        self.avisos.iter().any(|a| a == nombre)
    }

    fn tope(&self, p: &Peticion) -> usize {
        match self.router.resolver(&p.metodo, p.camino()) {
            Resolucion::Encontrada(nombre, _) if self.es_aviso(&nombre) => pagos::TOPE_AVISO.min(self.limites.cuerpo),
            _ => self.limites.cuerpo,
        }
    }

    pub fn responder(&self, p: &Peticion, cliente: &str) -> Respuesta {
        let empezo = Instant::now();
        let camino = p.camino();
        if camino != "*" && (!camino.starts_with('/') || camino.contains("//")) {
            return self.rematar(Respuesta::texto("camino mal formado").estado(400), p, SIN_RUTA, empezo, None);
        }
        let sonda = self.salud.is_some() && matches!(camino, "/cero/vivo" | "/cero/listo");
        let patron = self
            .router
            .patron_de(&p.metodo, camino)
            .or_else(|| sonda.then(|| camino.to_string()))
            .unwrap_or_else(|| SIN_RUTA.into());
        let (r, sesion) = match self.filtros(p, cliente) {
            Ok(de_cors) => self.enrutar(p, &patron, de_cors),
            Err(cortada) => (cortada, None),
        };
        self.rematar(r, p, &patron, empezo, sesion)
    }

    fn filtros(&self, p: &Peticion, cliente: &str) -> Result<Vec<(String, String)>, Respuesta> {
        if let Some(motivo) = self.patrones_mal_escritos() {
            return Err(Respuesta::texto(motivo).estado(500));
        }
        if let Some(s) = &self.salud {
            let informe = match p.camino() {
                "/cero/vivo" => Some(s.vivo()),
                "/cero/listo" => Some(s.listo()),
                _ => None,
            };
            if let Some(i) = informe {
                return Err(Respuesta { estado: i.estado, ..Respuesta::json_crudo(&i.cuerpo) });
            }
        }
        if let Some(v) = self.limitador.as_ref().map(|l| l.pedir(cliente)).filter(|v| !v.permitida) {
            let mut r = Respuesta::texto("demasiadas peticiones").estado(429);
            r.extra.extend(seguridad::cabeceras_limite(&v));
            return Err(r);
        }
        match self.cors.as_ref().map(|c| c.decidir(&p.metodo, p.cabecera("origin"))) {
            Some(Decision::Corta(estado, h)) => {
                let mut r = Respuesta::texto("").estado(estado);
                r.extra.extend(h);
                Err(r)
            }
            Some(Decision::Sigue(h)) => Ok(h),
            None => Ok(Vec::new()),
        }
    }

    fn enrutar(
        &self,
        p: &Peticion,
        patron: &str,
        de_cors: Vec<(String, String)>,
    ) -> (Respuesta, Option<Arc<Mutex<Sesion>>>) {
        let sesion = self.sesiones.recuperar(sesion::id_de_cookie(p.cabecera("cookie")));
        let resolucion = self.router.resolver(&p.metodo, p.camino());
        let variables = match &resolucion {
            Resolucion::Encontrada(_, v) => v.clone(),
            _ => Captura::new(),
        };
        let abrir = Box::new(|| self.sesiones.crear().ok());
        let ctx = Contexto::nuevo(p, variables, sesion, abrir, &self.registro);

        let destino = Destino { resolucion, patron };
        let mut r = catch_unwind(AssertUnwindSafe(|| self.cadena(0, &ctx, &destino)))
            .unwrap_or_else(|panico| {
                let fallo = Fallo::nuevo(500, &motivo(&*panico));
                catch_unwind(AssertUnwindSafe(|| self.del_fallo(&ctx, patron, &fallo)))
                    .unwrap_or_else(|_| Respuesta::texto("error interno").estado(500))
            });
        r.extra.extend(de_cors);
        (r, ctx.sesion_final())
    }

    fn cadena(&self, i: usize, ctx: &Contexto, destino: &Destino) -> Respuesta {
        match self.medios.get(i) {
            Some(medio) => medio(ctx, &|c| self.cadena(i + 1, c, destino)),
            None => self.atender_ruta(ctx, destino),
        }
    }

    fn atender_ruta(&self, ctx: &Contexto, destino: &Destino) -> Respuesta {
        let p = ctx.peticion;
        if p.destino == "*" {
            let estado = if p.metodo == "OPTIONS" { 200 } else { 400 };
            return Respuesta::texto("").estado(estado);
        }

        let nombre = match &destino.resolucion {
            Resolucion::Encontrada(nombre, _) => nombre,
            Resolucion::VerboNoPermitido(verbos) => {
                return Respuesta::texto("").estado(405).cabecera("Allow", &verbos.join(", "))
            }
            Resolucion::NoHay => {
                return match &self.por_defecto {
                    Some(f) => f(ctx).unwrap_or_else(|fallo| self.del_fallo(ctx, destino.patron, &fallo)),
                    None => Respuesta::texto("no encontrado").estado(404),
                }
            }
        };

        if let Some(r) = self.corta_el_csrf(ctx).filter(|_| !self.es_aviso(nombre)) {
            return r;
        }
        self.actuar(ctx, nombre, destino.patron)
    }

    fn corta_el_csrf(&self, ctx: &Contexto) -> Option<Respuesta> {
        if !self.csrf_activo {
            return None;
        }
        let token_sesion = ctx.sesion().and_then(|s| {
            s.lock().ok().and_then(|g| g.leer(seguridad::CLAVE_CSRF).ok().flatten().cloned())
        });
        let token_peticion = ctx
            .peticion
            .cabecera("x-csrf-token")
            .map(str::to_string)
            .or_else(|| ctx.campo(seguridad::CAMPO_CSRF))
            .or_else(|| ctx.consulta(seguridad::CAMPO_CSRF));
        let valido = seguridad::csrf_valido(&ctx.peticion.metodo, ctx.peticion.camino(), &self.csrf_exento,
                                            token_sesion.as_deref(), token_peticion.as_deref());
        (!valido).then(|| Respuesta::texto("token CSRF ausente o inválido").estado(403))
    }

    fn actuar(&self, ctx: &Contexto, nombre: &str, ruta: &str) -> Respuesta {
        let Some(f) = self.acciones.get(nombre) else {
            let fallo = Fallo::nuevo(500, &format!("la ruta {nombre} no tiene acción registrada"));
            return self.del_fallo(ctx, ruta, &fallo);
        };
        let correr = || {
            let (r, sin_forma) = match f(ctx) {
                Ok(r) => (r, false),
                Err(fallo) => (self.del_fallo(ctx, ruta, &fallo), fallo.sin_forma()),
            };
            if (100..600).contains(&r.estado) {
                return (r, sin_forma);
            }
            let fallo = Fallo::nuevo(500, &format!("la acción respondió el estado {}", r.estado));
            (self.del_fallo(ctx, ruta, &fallo), true)
        };
        match &self.idempotencia {
            Some(almacen) if !self.es_aviso(nombre) => pagos::idempotente(&**almacen, ctx.peticion, &self.log, correr),
            _ => correr().0,
        }
    }

    fn del_fallo(&self, ctx: &Contexto, ruta: &str, fallo: &Fallo) -> Respuesta {
        if let Some(manejador) = &self.al_fallar {
            return manejador(ctx, fallo);
        }
        if fallo.contable() {
            return match &fallo.detalle {
                Some(d) => Respuesta::json(d.clone()).estado(fallo.estado),
                None => Respuesta::texto(&fallo.mensaje).estado(fallo.estado),
            };
        }
        self.log.escribir(Nivel::Error, "{} falló: {}", &[ruta, &fallo.mensaje]);
        Respuesta::json(json!({"error": "error interno", "ruta": ruta})).estado(fallo.estado)
    }

    fn rematar(
        &self,
        mut r: Respuesta,
        p: &Peticion,
        patron: &str,
        empezo: Instant,
        sesion: Option<Arc<Mutex<Sesion>>>,
    ) -> Respuesta {
        r.extra.extend(self.cabeceras.aplicar(self.seguro));

        if let Some(s) = &sesion {
            if let Ok(mut g) = s.lock() {
                if let Some(id) = g.cookie_pendiente() {
                    r.extra.push(("Set-Cookie".into(), sesion::cabecera_cookie(&id, self.seguro)));
                }
            }
            self.sesiones.guardar(s);
        }

        self.metricas.anotar(patron, r.estado, empezo.elapsed());
        if !self.sin_registrar.iter().any(|c| c == p.camino()) {
            self.log.escribir(
                Nivel::Info,
                "{}",
                &[&observabilidad::linea_acceso(&p.metodo, &p.destino, r.estado, None, empezo.elapsed())],
            );
        }
        r
    }
}

struct Destino<'p> {
    resolucion: Resolucion,
    patron: &'p str,
}

fn motivo(panico: &(dyn Any + Send)) -> String {
    let texto = panico.downcast_ref::<&str>().copied().or(panico.downcast_ref::<String>().map(String::as_str));
    format!("pánico: {}", texto.unwrap_or("sin mensaje"))
}

fn puerto_del_entorno() -> io::Result<u16> {
    let Some(valor) = env::var_os("PUERTO") else { return Ok(8080) };
    valor
        .to_str()
        .and_then(decimal)
        .and_then(|p| u16::try_from(p).ok())
        .filter(|p| *p > 0)
        .ok_or_else(|| {
            io::Error::new(ErrorKind::InvalidInput, format!("PUERTO={valor:?} no es un puerto entre 1 y 65535"))
        })
}

fn cierra(p: &Peticion) -> bool {
    p.version == "HTTP/1.0"
        || p.cabecera("connection").is_some_and(|c| c.split(',').any(|t| t.trim().eq_ignore_ascii_case("close")))
}

fn escribir(flujo: &mut TcpStream, r: &Respuesta, con_cuerpo: bool, cerrar: bool, plazos: &Plazos) -> io::Result<()> {
    let mut salida = format!(
        "HTTP/1.1 {} {}\r\nContent-Length: {}\r\nContent-Type: {}\r\n",
        r.estado,
        razon(r.estado),
        r.cuerpo.len(),
        r.tipo
    );
    for (n, v) in &r.extra {
        salida.push_str(&format!("{n}: {v}\r\n"));
    }
    salida.push_str(if cerrar { "Connection: close\r\n\r\n" } else { "\r\n" });
    let mut octetos = salida.into_bytes();
    if con_cuerpo {
        octetos.extend_from_slice(&r.cuerpo);
    }
    mandar_todo(flujo, &octetos, plazos)
}

fn razon(estado: u16) -> &'static str {
    match estado {
        200 => "OK",
        204 => "No Content",
        302 => "Found",
        400 => "Bad Request",
        401 => "Unauthorized",
        403 => "Forbidden",
        404 => "Not Found",
        405 => "Method Not Allowed",
        409 => "Conflict",
        413 => "Content Too Large",
        422 => "Unprocessable Content",
        429 => "Too Many Requests",
        431 => "Request Header Fields Too Large",
        500 => "Internal Server Error",
        501 => "Not Implemented",
        503 => "Service Unavailable",
        505 => "HTTP Version Not Supported",
        _ => "",
    }
}
