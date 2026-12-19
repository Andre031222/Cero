use std::collections::HashMap;
use std::io::{self, ErrorKind, Read};
use std::mem::take;
use std::net::{Shutdown, TcpStream};
use std::sync::atomic::{AtomicBool, AtomicU32, Ordering};
use std::sync::{Arc, Condvar, Mutex};
use std::thread;
use std::time::{Duration, Instant};

use super::credito::Credito;
use super::flujo::{cabeceras_de_respuesta, Accion, Sesion};
use super::trama::*;
use crate::contexto::Respuesta;
use crate::parada::{self, EnMarcha};
use crate::peticion::{juntar, Peticion};
use crate::socket::{mandar_todo, Limites, Plazos};

const LATIDO: Duration = Duration::from_millis(100);

struct Salida {
    socket: TcpStream,
    max_trama: usize,
    plazos: Plazos,
    rota: bool,
}

impl Salida {
    fn trama(&mut self, t: &Trama) -> io::Result<()> {
        if self.rota {
            return Err(ErrorKind::BrokenPipe.into());
        }
        let mut octetos = Vec::with_capacity(9 + t.carga.len());
        t.escribir(&mut octetos)?;
        let escrito = mandar_todo(&mut self.socket, &octetos, &self.plazos);
        if escrito.is_err() {
            self.rota = true;
            let _ = self.socket.shutdown(Shutdown::Both);
        }
        escrito
    }
}

struct Comun {
    salida: Mutex<Salida>,
    credito: Credito,
    plazos: Plazos,
    limites: Limites,
    por_mandar: Mutex<usize>,
    ultimo: AtomicU32,
    calma: AtomicBool,
    vuelo: Mutex<Vuelo>,
    avisa: Condvar,
}

#[derive(Default)]
struct Vuelo {
    hilos: usize,
    terminados: Vec<u32>,
}

impl Comun {
    fn escribir(&self, t: &Trama) -> bool {
        self.salida.lock().is_ok_and(|mut s| s.trama(t).is_ok())
    }

    fn max_trama(&self) -> usize {
        self.salida.lock().map_or(0, |s| s.max_trama)
    }

    fn cargar(&self, octetos: usize) -> bool {
        let mut por_mandar = self.por_mandar.lock().unwrap();
        if *por_mandar > 0 && *por_mandar + octetos > self.limites.en_vuelo {
            return false;
        }
        *por_mandar += octetos;
        true
    }

    fn descargar(&self, octetos: usize) {
        *self.por_mandar.lock().unwrap() -= octetos;
    }

    fn calmar(&self) {
        self.calma.store(true, Ordering::SeqCst);
        if let Ok(mut s) = self.salida.lock() {
            let goaway = Trama::goaway(self.ultimo.load(Ordering::SeqCst), Error::Calma);
            if s.trama(&goaway).is_ok() {
                let _ = s.socket.shutdown(Shutdown::Write);
            }
            s.rota = true;
        }
        self.credito.cerrar();
    }

    fn ocupada(&self) -> bool {
        self.vuelo.lock().unwrap().hilos > 0
    }

    fn recoger(&self) -> Vec<u32> {
        take(&mut self.vuelo.lock().unwrap().terminados)
    }

    fn esperar(&self) {
        drop(self.avisa.wait_while(self.vuelo.lock().unwrap(), |v| v.hilos > 0));
    }
}

struct Atendiendo {
    comun: Arc<Comun>,
    flujo: u32,
}

impl Atendiendo {
    fn nuevo(comun: &Arc<Comun>, flujo: u32) -> Atendiendo {
        comun.vuelo.lock().unwrap().hilos += 1;
        Atendiendo { comun: Arc::clone(comun), flujo }
    }

    fn responder(&self, r: Respuesta, solo_cabeceras: bool) {
        responder(&self.comun, self.flujo, r, solo_cabeceras);
    }
}

impl Drop for Atendiendo {
    fn drop(&mut self) {
        let mut vuelo = self.comun.vuelo.lock().unwrap();
        vuelo.hilos -= 1;
        vuelo.terminados.push(self.flujo);
        self.comun.avisa.notify_all();
    }
}

struct PorMandar<'c> {
    comun: &'c Comun,
    octetos: usize,
}

impl PorMandar<'_> {
    fn mandados(&mut self, octetos: usize) {
        self.comun.descargar(octetos);
        self.octetos -= octetos;
    }
}

impl Drop for PorMandar<'_> {
    fn drop(&mut self) {
        self.comun.descargar(self.octetos);
    }
}

fn responder(comun: &Comun, flujo: u32, r: Respuesta, solo_cabeceras: bool) {
    let mut cabeceras = vec![("content-length".into(), r.cuerpo.len().to_string())];
    if !r.tipo.is_empty() {
        cabeceras.push(("content-type".into(), r.tipo));
    }
    cabeceras.extend(r.extra);
    let bloque = cabeceras_de_respuesta(r.estado, &cabeceras);

    let vacio = solo_cabeceras || r.cuerpo.is_empty();
    let banderas = FIN_CABECERAS | if vacio { FIN_FLUJO } else { 0 };
    if comun.credito.ventana_de(flujo).is_none() || !comun.escribir(&Trama { tipo: HEADERS, banderas, flujo, carga: bloque }) || vacio {
        return;
    }

    let mut resto = &r.cuerpo[..];
    if !comun.cargar(resto.len()) {
        comun.calmar();
        return;
    }
    let mut pendiente = PorMandar { comun, octetos: resto.len() };
    while !resto.is_empty() {
        let mut trama = resto.len().min(comun.max_trama());
        let hasta = Instant::now() + comun.plazos.escritura;
        while trama > 0 {
            let Some(cabe) = comun.credito.reservar(flujo, trama, hasta) else {
                if Instant::now() >= hasta {
                    comun.escribir(&Trama::rst(flujo, Error::Anulado));
                }
                return;
            };
            let (trozo, queda) = resto.split_at(cabe);
            let banderas = if queda.is_empty() { FIN_FLUJO } else { 0 };
            if !comun.escribir(&Trama { tipo: DATA, banderas, flujo, carga: trozo.to_vec() }) {
                return;
            }
            resto = queda;
            trama -= cabe;
            pendiente.mandados(cabe);
        }
    }
}

struct EnCurso {
    cabeceras: Vec<(String, String)>,
    cuerpo: Vec<u8>,
    tope: usize,
}

pub fn hay_datos(socket: &mut TcpStream, cuanto: Duration) -> bool {
    if socket.set_read_timeout(Some(cuanto.max(Duration::from_millis(1)))).is_err() {
        return false;
    }
    !matches!(socket.peek(&mut [0u8]), Err(e) if matches!(e.kind(), ErrorKind::WouldBlock | ErrorKind::TimedOut))
}

pub type Tope = Arc<dyn Fn(&Peticion) -> usize + Send + Sync>;

pub fn servir<F>(
    socket: TcpStream,
    ajustes: Ajustes,
    atender: Arc<F>,
    plazos: Plazos,
    limites: Limites,
) -> io::Result<()>
where
    F: Fn(Peticion) -> Respuesta + Send + Sync + 'static,
{
    servir_con_tope(socket, ajustes, atender, Arc::new(move |_: &Peticion| limites.cuerpo), plazos, limites)
}

pub fn servir_con_tope<F>(
    socket: TcpStream,
    ajustes: Ajustes,
    atender: Arc<F>,
    tope: Tope,
    plazos: Plazos,
    limites: Limites,
) -> io::Result<()>
where
    F: Fn(Peticion) -> Respuesta + Send + Sync + 'static,
{
    let mut lectura = socket.try_clone()?;
    let mut conexion = Conexion::nueva(socket, ajustes, atender, plazos, limites)?;
    conexion.tope = tope;
    conexion.escuchar(&mut lectura);
    conexion.cerrar();
    despedirse(&mut lectura);
    Ok(())
}

struct Conexion<F> {
    comun: Arc<Comun>,
    sesion: Sesion,
    atender: Arc<F>,
    tope: Tope,
    en_curso: HashMap<u32, EnCurso>,
    en_marcha: Option<EnMarcha>,
    despedida: Option<u32>,
}

impl<F> Conexion<F>
where
    F: Fn(Peticion) -> Respuesta + Send + Sync + 'static,
{
    fn nueva(socket: TcpStream, ajustes: Ajustes, atender: Arc<F>, plazos: Plazos, limites: Limites) -> io::Result<Self> {
        let par = Ajustes::del_rfc();
        let comun = Arc::new(Comun {
            salida: Mutex::new(Salida { socket, max_trama: par.max_trama as usize, plazos, rota: false }),
            credito: Credito::nuevo(par.ventana_inicial),
            plazos,
            limites,
            por_mandar: Mutex::new(0),
            ultimo: AtomicU32::new(0),
            calma: AtomicBool::new(false),
            vuelo: Mutex::default(),
            avisa: Condvar::new(),
        });
        comun.salida.lock().unwrap().trama(&ajustes.trama())?;
        let tope: Tope = Arc::new(move |_: &Peticion| limites.cuerpo);
        Ok(Conexion { comun, sesion: Sesion::nueva(ajustes), atender, tope, en_curso: HashMap::new(), en_marcha: None, despedida: None })
    }

    fn escuchar(&mut self, lectura: &mut TcpStream) {
        let inactividad = self.comun.plazos.inactividad;
        let mut ociosa_desde = Instant::now();
        while !self.comun.calma.load(Ordering::SeqCst) {
            let viva = self.comun.ocupada() || !self.en_curso.is_empty() || self.sesion.a_medio_bloque();
            let parando = parada::pedida();
            if parando && (self.despedida.is_some() || !hay_datos(lectura, Duration::ZERO)) {
                if self.despedida.is_none() {
                    self.despedida = Some(self.sesion.ultimo());
                    self.comun.escribir(&Trama::goaway(self.sesion.ultimo(), Error::Ninguno));
                }
                if !viva {
                    return;
                }
            } else if !viva && !parando {
                self.en_marcha = None;
            }
            let queda = (ociosa_desde + inactividad).saturating_duration_since(Instant::now());
            let espera = if viva { queda.min(LATIDO) } else { queda };
            if !hay_datos(lectura, espera) {
                if self.comun.ocupada() {
                    ociosa_desde = Instant::now();
                    continue;
                }
                if espera < queda {
                    continue;
                }
                self.comun.escribir(&Trama::goaway(self.sesion.ultimo(), Error::Ninguno));
                return;
            }
            self.en_marcha.get_or_insert_with(EnMarcha::nueva);
            if lectura.set_read_timeout(Some(inactividad)).is_err() {
                return;
            }
            let trama = match Trama::leer(lectura, self.sesion.ajustes.max_trama) {
                Ok(t) => t,
                Err(fallo) => {
                    if fallo.codigo != Error::Ninguno {
                        self.comun.escribir(&Trama::goaway(0, fallo.codigo));
                    }
                    return;
                }
            };
            if self.comun.calma.load(Ordering::SeqCst) {
                return;
            }
            if matches!(trama.tipo, HEADERS | CONTINUATION | DATA) {
                ociosa_desde = Instant::now();
            }
            if !self.digerir(trama) {
                return;
            }
        }
    }

    fn digerir(&mut self, trama: Trama) -> bool {
        for id in self.comun.recoger() {
            self.sesion.respondido(id);
            self.comun.credito.anular(id);
        }
        let recibido = self.sesion.recibir(trama);
        self.comun.ultimo.store(self.sesion.ultimo(), Ordering::SeqCst);
        match recibido {
            Ok((acciones, cortado)) => {
                if let Some(c) = cortado {
                    self.olvidar(c.flujo);
                }
                acciones.into_iter().all(|a| self.aplicar(a))
            }
            Err(fallo) => {
                self.comun.escribir(&Trama::goaway(0, fallo.codigo));
                false
            }
        }
    }

    fn aplicar(&mut self, accion: Accion) -> bool {
        let comun = Arc::clone(&self.comun);
        match accion {
            Accion::Escribir(t) => {
                if t.tipo == SETTINGS && t.banderas & RECONOCE != 0 {
                    comun.salida.lock().unwrap().max_trama = self.sesion.par.max_trama as usize;
                }
                comun.escribir(&t)
            }
            Accion::Anulado(id) => {
                self.olvidar(id);
                true
            }
            Accion::Credito { flujo, cuanto } => comun.credito.ampliar(flujo, cuanto) || self.desbordada(flujo),
            Accion::Reajustar(delta) => comun.credito.reajustar(delta) || self.desbordada(0),
            Accion::Peticion { flujo, cabeceras, fin } => {
                if self.despedida.is_some_and(|ultimo| flujo > ultimo) {
                    self.sesion.desechar(flujo);
                    return comun.escribir(&Trama::rst(flujo, Error::Rechazado));
                }
                let tope = (self.tope)(&armar(cabeceras.clone(), Vec::new())).min(comun.limites.cuerpo);
                if anuncia_de_mas(&cabeceras, tope) {
                    self.cuerpo_de_mas(flujo);
                    return true;
                }
                comun.credito.abrir(flujo);
                self.en_curso.insert(flujo, EnCurso { cabeceras, cuerpo: Vec::new(), tope });
                if fin {
                    self.lanzar(flujo);
                }
                true
            }
            Accion::Cuerpo { flujo, datos, fin } => {
                let Some(c) = self.en_curso.get_mut(&flujo) else { return true };
                if datos.len() > c.tope - c.cuerpo.len() {
                    self.cuerpo_de_mas(flujo);
                    return true;
                }
                c.cuerpo.extend_from_slice(&datos);
                if fin {
                    self.lanzar(flujo);
                }
                true
            }
        }
    }

    fn cuerpo_de_mas(&mut self, flujo: u32) {
        let bloque = cabeceras_de_respuesta(413, &[("content-length".into(), "0".into())]);
        self.comun.escribir(&Trama { tipo: HEADERS, banderas: FIN_CABECERAS | FIN_FLUJO, flujo, carga: bloque });
        self.comun.escribir(&Trama::rst(flujo, Error::Ninguno));
        self.olvidar(flujo);
        self.sesion.desechar(flujo);
    }

    fn desbordada(&mut self, flujo: u32) -> bool {
        if flujo == 0 {
            let _ = self.comun.escribir(&Trama::goaway(0, Error::ControlDeFlujo));
            return false;
        }
        if self.en_curso.contains_key(&flujo) {
            self.sesion.desechar(flujo);
        }
        self.olvidar(flujo);
        if let Err(fallo) = self.sesion.anulado() {
            self.comun.escribir(&Trama::goaway(0, fallo.codigo));
            return false;
        }
        self.comun.escribir(&Trama::rst(flujo, Error::ControlDeFlujo))
    }

    fn olvidar(&mut self, flujo: u32) {
        self.en_curso.remove(&flujo);
        self.comun.credito.anular(flujo);
    }

    fn lanzar(&mut self, flujo: u32) {
        let Some(EnCurso { cabeceras, cuerpo, .. }) = self.en_curso.remove(&flujo) else { return };
        let peticion = armar(cabeceras, cuerpo);
        let solo_cabeceras = peticion.metodo == "HEAD";

        let atendiendo = Atendiendo::nuevo(&self.comun, flujo);
        let atender = Arc::clone(&self.atender);
        let hilo = thread::Builder::new().spawn(move || atendiendo.responder(atender(peticion), solo_cabeceras));
        if hilo.is_err() {
            self.comun.escribir(&Trama::rst(flujo, Error::Rechazado));
            self.olvidar(flujo);
        }
    }

    fn cerrar(&self) {
        self.comun.credito.cerrar();
        self.comun.esperar();
    }
}

fn anuncia_de_mas(cabeceras: &[(String, String)], tope: usize) -> bool {
    cabeceras
        .iter()
        .find(|(n, _)| n == "content-length")
        .and_then(|(_, v)| v.parse::<u64>().ok())
        .is_some_and(|largo| largo > tope as u64)
}

fn despedirse(socket: &mut TcpStream) {
    if socket.shutdown(Shutdown::Write).is_err() {
        return;
    }
    let _ = socket.set_read_timeout(Some(Duration::from_millis(250)));
    let mut tirar = [0u8; 4096];
    while let Ok(leidos) = socket.read(&mut tirar) {
        if leidos == 0 {
            return;
        }
    }
}

fn armar(cabeceras: Vec<(String, String)>, cuerpo: Vec<u8>) -> Peticion {
    let mut metodo = String::new();
    let mut destino = String::from("/");
    let mut mapa = HashMap::new();
    let mut repetidas = Vec::new();
    for (nombre, valor) in cabeceras {
        match nombre.as_str() {
            ":method" => metodo = valor,
            ":path" => destino = valor,
            ":authority" => {
                mapa.insert("host".into(), valor);
            }
            ":scheme" => {}
            _ => match mapa.get_mut(&nombre) {
                Some(previo) => {
                    juntar(previo, &nombre, &valor);
                    repetidas.push(nombre);
                }
                None => {
                    mapa.insert(nombre, valor);
                }
            },
        }
    }
    Peticion { metodo, destino, version: "HTTP/2".into(), cabeceras: mapa, cuerpo, repetidas }
}

pub fn asomar_preambulo(socket: &mut TcpStream) -> io::Result<Option<Vec<u8>>> {
    let mut visto = Vec::new();
    let mut uno = [0u8; 1];
    while visto.len() < PREAMBULO.len() {
        let leidos = socket.read(&mut uno)?;
        if leidos == 0 {
            return Ok(Some(visto));
        }
        visto.push(uno[0]);
        if visto[visto.len() - 1] != PREAMBULO[visto.len() - 1] {
            return Ok(Some(visto));
        }
    }
    Ok(None)
}

#[cfg(test)]
mod pruebas {
    use super::*;
    use std::net::TcpListener;
    use std::sync::atomic::AtomicUsize;
    use std::thread::sleep;

    const GET_RAIZ: [u8; 3] = [0x82, 0x86, 0x84];

    #[test]
    fn dos_campos_cookie_se_juntan_con_punto_y_coma() {
        let p = armar(
            vec![(":method".into(), "GET".into()), ("cookie".into(), "a=1".into()), ("cookie".into(), "cero_sid=s".into())],
            Vec::new(),
        );
        assert_eq!(p.cabecera("cookie"), Some("a=1; cero_sid=s"));
        assert_eq!(crate::sesion::id_de_cookie(p.cabecera("cookie")), Some("s"), "SES-001 y PAG-023");
    }

    fn conexion() -> Conexion<impl Fn(Peticion) -> Respuesta + Send + Sync + 'static> {
        con(|_: Peticion| Respuesta::texto("ok"))
    }

    fn con<F: Fn(Peticion) -> Respuesta + Send + Sync + 'static>(atender: F) -> Conexion<F> {
        let oyente = TcpListener::bind("127.0.0.1:0").unwrap();
        let mut cliente = TcpStream::connect(oyente.local_addr().unwrap()).unwrap();
        thread::spawn(move || {
            let mut tirar = [0u8; 4096];
            while cliente.read(&mut tirar).is_ok_and(|n| n > 0) {}
        });
        let (socket, _) = oyente.accept().unwrap();
        Conexion::nueva(socket, Ajustes::default(), Arc::new(atender), Plazos::default(), Limites::default()).unwrap()
    }

    fn cabeceras(flujo: u32, banderas: u8, carga: &[u8]) -> Trama {
        Trama { tipo: HEADERS, banderas: FIN_CABECERAS | banderas, flujo, carga: carga.to_vec() }
    }

    #[test]
    fn h2_043_un_flujo_cortado_no_deja_nada_en_la_conexion() {
        let mut c = conexion();
        let declara_uno = [&GET_RAIZ[..], &[0x0f, 0x0d, 0x01, b'1']].concat();
        for flujo in (1..2_000).step_by(2) {
            assert!(c.digerir(cabeceras(flujo, 0, &declara_uno)));
            assert!(c.digerir(Trama { tipo: DATA, banderas: 0, flujo, carga: b"xx".to_vec() }));
            assert_eq!(c.comun.credito.ventana_de(flujo), None, "H2-043: el crédito del flujo cortado se suelta");
        }
        assert!(c.en_curso.is_empty(), "H2-043: y su petición a medias");
    }

    #[test]
    fn h2_041_un_flujo_desbordado_se_olvida() {
        let mut c = conexion();
        assert!(c.digerir(cabeceras(1, 0, &GET_RAIZ)));
        assert!(c.digerir(Trama::ventana(1, 0x7fff_ffff)));
        assert!(c.en_curso.is_empty(), "H2-041: la petición a medias se suelta");
        assert_eq!(c.comun.credito.ventana_de(1), None, "H2-041: y su crédito");
        assert_eq!(c.sesion.activos(), 0, "H2-041: y deja de contar como vivo");
    }

    #[test]
    fn h2_041_los_desbordes_cuentan_como_anulados() {
        let mut c = conexion();
        c.sesion.topes.anulados = 3;
        let aguanta = (1..20)
            .step_by(2)
            .take_while(|&flujo| c.digerir(cabeceras(flujo, 0, &GET_RAIZ)) && c.digerir(Trama::ventana(flujo, 0x7fff_ffff)))
            .count();
        assert_eq!(aguanta, 3, "H2-041: el cuarto desborde cierra la conexión con ENHANCE_YOUR_CALM");
    }

    #[test]
    fn h2_046_un_flujo_contestado_suelta_su_credito() {
        let mut c = conexion();
        for flujo in (1..100).step_by(2) {
            assert!(c.digerir(cabeceras(flujo, FIN_FLUJO, &GET_RAIZ)));
            let mut intentos = 0;
            while c.comun.credito.ventana_de(flujo).is_some() && intentos < 200 {
                sleep(Duration::from_millis(5));
                assert!(c.digerir(Trama { tipo: PING, banderas: 0, flujo: 0, carga: vec![0; 8] }));
                intentos += 1;
            }
            assert_eq!(c.comun.credito.ventana_de(flujo), None, "H2-046: contestado, su ventana se suelta");
        }
        assert_eq!(c.sesion.activos(), 0);
    }

    #[test]
    fn h2_053_la_conexion_espera_a_las_respuestas_en_marcha() {
        let hechas = Arc::new(AtomicUsize::new(0));
        let suyas = Arc::clone(&hechas);
        let mut c = con(move |_: Peticion| {
            sleep(Duration::from_millis(200));
            suyas.fetch_add(1, Ordering::SeqCst);
            Respuesta::texto("ok")
        });
        for flujo in [1, 3, 5] {
            assert!(c.digerir(cabeceras(flujo, FIN_FLUJO, &GET_RAIZ)));
        }
        assert!(c.comun.ocupada(), "H2-053: con respuestas en marcha no está ociosa");
        c.cerrar();
        assert_eq!(hechas.load(Ordering::SeqCst), 3, "y no se cierra hasta que acaban");
        assert!(!c.comun.ocupada());
    }
}
