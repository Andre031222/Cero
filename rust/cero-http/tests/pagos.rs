use std::io::{BufReader, Cursor, ErrorKind, Write};
use std::net::{TcpListener, TcpStream};
use std::sync::atomic::{AtomicU32, Ordering};
use std::sync::{Arc, Mutex};
use std::thread;
use std::time::{Duration, SystemTime, UNIX_EPOCH};

use cero_http::http2::hpack::{Codificador, Decodificador};
use cero_http::http2::trama::{FIN_CABECERAS, HEADERS, SETTINGS};
use cero_http::http2::{Trama, PREAMBULO};
use cero_http::cripto::{de_hex, hex, hmac_sha256, iguales, sha256};
use cero_http::pagos::{Reserva, TOPE_GUARDADA};
use cero_http::{json, peticion, servidor, EnRespuesta, Fallo, Firma, Memoria, Operaciones, Peticion, Respuesta, Servidor};

const SECRETO: &str = "un-secreto-de-prueba-largo";

fn ahora() -> u64 {
    SystemTime::now().duration_since(UNIX_EPOCH).unwrap().as_secs()
}

fn peticion(metodo: &str, destino: &str, cabeceras: &[(&str, &str)], cuerpo: &[u8]) -> Peticion {
    let mut todas: Vec<(String, String)> = vec![("host".into(), "x".into())];
    todas.extend(cabeceras.iter().map(|(n, v)| (n.to_ascii_lowercase(), v.to_string())));
    Peticion {
        metodo: metodo.into(),
        destino: destino.into(),
        version: "HTTP/1.1".into(),
        cabeceras: todas.into_iter().collect(),
        cuerpo: cuerpo.to_vec(),
        repetidas: Vec::new(),
    }
}

fn firmar(t: u64, cuerpo: &[u8]) -> String {
    format!("t={t},v1={}", Firma::nueva(SECRETO).firmar(t, cuerpo))
}

struct Prueba {
    s: Servidor,
    avisos: Arc<AtomicU32>,
    cobros: Arc<AtomicU32>,
}

fn prueba_con(firma: Firma, almacen: Option<Arc<dyn Operaciones>>) -> Prueba {
    let avisos = Arc::new(AtomicU32::new(0));
    let cobros = Arc::new(AtomicU32::new(0));
    let (a, b) = (Arc::clone(&avisos), Arc::clone(&cobros));
    let s = servidor()
        .aviso("/aviso", firma, move |c| {
            let e = c.cuerpo_json()?;
            if e.get("tipo").and_then(|t| t.texto()) == Some("falla") {
                return Err(Fallo::nuevo(500, "falla"));
            }
            if e.get("tipo").and_then(|t| t.texto()) == Some("panico") {
                panic!("pánico pedido");
            }
            if let Some(ms) = e.get("espera").and_then(|e| e.entero()) {
                thread::sleep(Duration::from_millis(ms as u64));
            }
            a.fetch_add(1, Ordering::SeqCst);
            Ok(json!({"id": e.get("id").and_then(|i| i.texto()).unwrap_or("")}))
        })
        .post("/cobro", move |c| {
            let p = c.cuerpo_json()?;
            let n = b.fetch_add(1, Ordering::SeqCst) + 1;
            if let Some(ms) = p.get("espera").and_then(|e| e.entero()) {
                thread::sleep(Duration::from_millis(ms as u64));
            }
            if p.get("panico").is_some() {
                panic!("pánico pedido");
            }
            if p.get("cabecera").is_some() {
                return Ok(Respuesta::redirigir("/x\r\nSet-Cookie: cero_sid=robada"));
            }
            if p.get("falla").and_then(|f| f.bool()) == Some(true) {
                return Err(Fallo::nuevo(500, "falla"));
            }
            if p.get("irrepresentable").and_then(|f| f.bool()) == Some(true) {
                return json!({"cobro": n, "monto": f64::NAN}).en_respuesta();
            }
            if let Some(e) = p.get("estado").and_then(|e| e.entero()) {
                return Ok(Respuesta::texto("estado raro").estado(e as u16));
            }
            if let Some(n) = p.get("grande").and_then(|g| g.entero()) {
                return Ok(Respuesta::texto("x".repeat(n as usize)));
            }
            Ok(Respuesta::json(json!({"cobro": n})).cabecera("Set-Cookie", "otra=1").cabecera("X-Cobro", "si"))
        })
        .get("/cobro", |_| "lista")
        .usar(|c, siguiente| match c.cabecera("x-bloquear") {
            Some(_) => Respuesta::texto("bloqueada").estado(403),
            None => siguiente(c),
        })
        .csrf(&["/cobro"]);
    let s = match almacen {
        Some(a) => s.idempotente_en(a),
        None => s.idempotente(),
    };
    Prueba { s, avisos, cobros }
}

fn prueba() -> Prueba {
    prueba_con(Firma::nueva(SECRETO), None)
}

impl Prueba {
    fn avisar(&self, cuerpo: &[u8], firma: &str) -> Respuesta {
        let p = peticion("POST", "/aviso", &[("Content-Type", "application/json"), ("Firma", firma)], cuerpo);
        self.s.responder(&p, "x")
    }

    fn cobrar(&self, clave: Option<&str>, cuerpo: &str, identidad: &str) -> Respuesta {
        let mut h = vec![("Content-Type", "application/json"), ("Authorization", identidad)];
        if let Some(k) = clave {
            h.push(("Idempotency-Key", k));
        }
        self.s.responder(&peticion("POST", "/cobro", &h, cuerpo.as_bytes()), "x")
    }

    fn repite(&self, clave: &str, cuerpo: &str, estado: u16) {
        let antes = self.cobros();
        let a = self.cobrar(Some(clave), cuerpo, "a");
        let b = self.cobrar(Some(clave), cuerpo, "a");
        assert_eq!((a.estado, b.estado, self.cobros()), (estado, estado, antes + 1), "PAG-024: {cuerpo}");
        assert_eq!((&a.cuerpo, cabecera(&b, "Idempotent-Replayed")), (&b.cuerpo, Some("true")), "PAG-024: {cuerpo}");
    }

    fn avisos(&self) -> u32 {
        self.avisos.load(Ordering::SeqCst)
    }

    fn cobros(&self) -> u32 {
        self.cobros.load(Ordering::SeqCst)
    }
}

fn cabecera<'r>(r: &'r Respuesta, nombre: &str) -> Option<&'r str> {
    r.extra.iter().find(|(n, _)| n.eq_ignore_ascii_case(nombre)).map(|(_, v)| v.as_str())
}

#[test]
fn sha256_da_los_vectores_de_fips_180_4() {
    assert_eq!(hex(&sha256(&[b""])), "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855");
    assert_eq!(hex(&sha256(&[b"abc"])), "ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad");
    assert_eq!(
        hex(&sha256(&[b"abcdbcdecdefdefgefghfghighijhijkijkljklmklmnlmnomnopnopq"])),
        "248d6a61d20638b8e5c026930c3e6039a33ce45964ff2167f6ecedd419db06c1"
    );
    let millon = vec![b'a'; 1_000_000];
    assert_eq!(hex(&sha256(&[&millon])), "cdc76e5c9914fb9281a1c7e284d73e67f1809a48a497200e046d39ccc7112cd0");
    assert_eq!(sha256(&[b"ab", b"c"]), sha256(&[b"abc"]));
}

#[test]
fn hmac_sha256_da_los_vectores_del_rfc_4231() {
    let casos: [(Vec<u8>, &[u8], &str); 5] = [
        (vec![0x0b; 20], b"Hi There", "b0344c61d8db38535ca8afceaf0bf12b881dc200c9833da726e9376c2e32cff7"),
        (b"Jefe".to_vec(), b"what do ya want for nothing?", "5bdcc146bf60754e6a042426089575c75a003f089d2739839dec58b964ec3843"),
        (vec![0xaa; 20], &[0xdd; 50], "773ea91e36800e46854db8ebd09181a72959098b3ef8c122d9635514ced565fe"),
        (vec![0xaa; 131], b"Test Using Larger Than Block-Size Key - Hash Key First",
         "60e431591ee0b67f0d8a26aacbf5b77f8e0bc6213728c5140546040f0ee37f54"),
        (vec![0xaa; 131],
         b"This is a test using a larger than block-size key and a larger than block-size data. The key needs to be hashed before being used by the HMAC algorithm.",
         "9b09ffa71b942fcb27635fbcd5b0e944bfdc63644f0713938a7f51535c3a35e2"),
    ];
    for (clave, datos, esperado) in casos {
        assert_eq!(hex(&hmac_sha256(&clave, &[datos])), esperado);
    }
}

#[test]
fn pag_001_un_aviso_firmado_y_vigente_ejecuta_la_accion_una_vez() {
    let p = prueba();
    let cuerpo = br#"{"id":"evt_1","tipo":"pago.aprobado"}"#;
    let r = p.avisar(cuerpo, &firmar(ahora(), cuerpo));
    assert_eq!((r.estado, p.avisos()), (200, 1), "PAG-001");
    assert_eq!(String::from_utf8_lossy(&r.cuerpo), r#"{"id":"evt_1"}"#, "PAG-001");
    let mala = p.avisar(cuerpo, &format!("t={},v1={}", ahora(), "0".repeat(64)));
    assert_eq!((mala.estado, p.avisos()), (401, 1), "PAG-001: la acción no ve avisos falsos");
}

#[test]
fn pag_002_la_firma_es_sobre_el_cuerpo_crudo() {
    let p = prueba();
    let cuerpo = "{\n  \"tipo\" : \"pago.aprobado\",\t\"nota\":\"cami\\u00f3n\",   \"id\":\"evt_2\"  }\n".as_bytes();
    assert_eq!(p.avisar(cuerpo, &firmar(ahora(), cuerpo)).estado, 200, "PAG-002");
}

#[test]
fn pag_003_un_cuerpo_en_trozos_verifica_igual() {
    let p = prueba();
    let cuerpo = br#"{"id":"evt_3","tipo":"pago.aprobado"}"#;
    let (a, b) = cuerpo.split_at(10);
    let crudo = format!(
        "POST /aviso HTTP/1.1\r\nHost: x\r\nFirma: {}\r\nTransfer-Encoding: chunked\r\n\r\n{:x}\r\n{}\r\n{:x}\r\n{}\r\n0\r\n\r\n",
        firmar(ahora(), cuerpo), a.len(), String::from_utf8_lossy(a), b.len(), String::from_utf8_lossy(b)
    );
    let leida = peticion::leer(&mut BufReader::new(Cursor::new(crudo.into_bytes())), 1 << 20).unwrap();
    assert_eq!(p.s.responder(&leida, "x").estado, 200, "PAG-003");
}

#[test]
fn pag_004_sin_firma_o_ilegible_es_400() {
    let p = prueba();
    let cuerpo = br#"{"id":"evt_4","tipo":"pago.aprobado"}"#;
    let t = ahora();
    let buena = Firma::nueva(SECRETO).firmar(t, cuerpo);
    let sin = p.s.responder(&peticion("POST", "/aviso", &[], cuerpo), "x");
    assert_eq!(sin.estado, 400, "PAG-004: sin cabecera");
    for valor in ["basura".to_string(), format!("v1={buena}"), format!("t={t}"), format!("t={t},v0={buena}"),
                  format!("t={t}a,v1={buena}"), format!("t=+{t},v1={buena}"), format!("t={t},v1={buena}, t={t},v1={buena}")] {
        assert_eq!(p.avisar(cuerpo, &valor).estado, 400, "PAG-004: {valor}");
    }
    assert_eq!(p.avisos(), 0, "PAG-004");
}

#[test]
fn pag_005_firma_que_no_coincide_es_401_con_www_authenticate() {
    let p = prueba();
    let cuerpo = br#"{"id":"evt_5","tipo":"pago.aprobado"}"#;
    let t = ahora();
    let r = p.avisar(cuerpo, &format!("t={t},v1={}", "ab".repeat(32)));
    assert_eq!((r.estado, cabecera(&r, "WWW-Authenticate")), (401, Some("Firma")), "PAG-005");
    let alterado = br#"{"id":"evt_5","tipo":"pago.aprobadO"}"#;
    assert_eq!(p.avisar(alterado, &firmar(t, cuerpo)).estado, 401, "PAG-005: un octeto");
    assert_eq!(p.avisos(), 0, "PAG-005");
}

#[test]
fn pag_006_basta_un_v1_y_v0_no_cuenta() {
    let p = prueba();
    let cuerpo = br#"{"id":"evt_6","tipo":"pago.aprobado"}"#;
    let t = ahora();
    let buena = Firma::nueva(SECRETO).firmar(t, cuerpo);
    assert_eq!(p.avisar(cuerpo, &format!("t={t},v0={buena}")).estado, 400, "PAG-006: v0 solo no vale");
    assert_eq!(p.avisar(cuerpo, &format!("t={t},v1={},v0={buena},v1={buena}", "0".repeat(64))).estado, 200, "PAG-006");
}

#[test]
fn pag_007_la_comparacion_es_sobre_los_octetos_y_de_tiempo_constante() {
    assert!(iguales(b"abc", b"abc") && !iguales(b"abc", b"abd") && !iguales(b"abc", b"ab"), "PAG-007");
    assert_eq!(de_hex("aBcD"), Some(vec![0xab, 0xcd]), "PAG-007");
    assert_eq!(de_hex("abc"), None, "PAG-007");
    let p = prueba();
    let cuerpo = br#"{"id":"evt_7","tipo":"pago.aprobado"}"#;
    let t = ahora();
    let mayusculas = Firma::nueva(SECRETO).firmar(t, cuerpo).to_uppercase();
    assert_eq!(p.avisar(cuerpo, &format!("t={t},v1={mayusculas}")).estado, 200, "PAG-007: el hexadecimal se decodifica");
}

#[test]
fn pag_008_la_tolerancia_vale_hacia_atras_y_hacia_delante_y_se_configura() {
    let p = prueba();
    for (desvio, esperado) in [(-600i64, 401), (600, 401), (-240, 200), (240, 200)] {
        let cuerpo = format!(r#"{{"id":"evt_8{desvio}","tipo":"pago.aprobado"}}"#);
        let t = (ahora() as i64 + desvio) as u64;
        assert_eq!(p.avisar(cuerpo.as_bytes(), &firmar(t, cuerpo.as_bytes())).estado, esperado, "PAG-008: {desvio} s");
    }
    let corta = prueba_con(Firma::nueva(SECRETO).tolerancia(Duration::from_secs(10)), None);
    let cuerpo = br#"{"id":"evt_8c","tipo":"pago.aprobado"}"#;
    assert_eq!(corta.avisar(cuerpo, &firmar(ahora() - 60, cuerpo)).estado, 401, "PAG-008: configurable");
}

#[test]
fn pag_009_el_mismo_aviso_repetido_no_ejecuta_la_accion_otra_vez() {
    let p = prueba();
    let cuerpo = br#"{"id":"evt_9","tipo":"pago.aprobado"}"#;
    let firma = firmar(ahora(), cuerpo);
    assert_eq!(p.avisar(cuerpo, &firma).estado, 200, "PAG-009");
    assert!((200..300).contains(&p.avisar(cuerpo, &firma).estado), "PAG-009");
    assert_eq!(p.avisos(), 1, "PAG-009");
}

#[test]
fn pag_010_la_memoria_de_avisos_olvida_lo_que_supera_la_tolerancia() {
    let p = prueba_con(Firma::nueva(SECRETO).tolerancia(Duration::from_secs(1)), None);
    let cuerpo = br#"{"id":"evt_10","tipo":"pago.aprobado"}"#;
    let t = ahora();
    assert_eq!(p.avisar(cuerpo, &firmar(t, cuerpo)).estado, 200, "PAG-010");
    thread::sleep(Duration::from_millis(2100));
    assert_eq!(p.avisar(cuerpo, &firmar(t, cuerpo)).estado, 401, "PAG-010: ya es viejo, no hace falta recordarlo");
    let otro = br#"{"id":"evt_10b","tipo":"pago.aprobado"}"#;
    assert_eq!(p.avisar(otro, &firmar(ahora(), otro)).estado, 200, "PAG-010");
    assert_eq!(p.avisos(), 2, "PAG-010");
}

#[test]
fn pag_011_un_cuerpo_de_mas_de_1_mib_es_413_sin_leerlo() {
    let p = prueba();
    let grande = vec![b'a'; (1 << 20) + 1];
    assert_eq!(p.avisar(&grande, &firmar(ahora(), &grande)).estado, 413, "PAG-011");
    let crudo = format!("POST /aviso HTTP/1.1\r\nHost: x\r\nFirma: t=1,v1=00\r\nContent-Length: {}\r\n\r\n", (1 << 20) + 1);
    let leida = peticion::leer_con_tope(&mut BufReader::new(Cursor::new(crudo.into_bytes())), |q| {
        if q.camino() == "/aviso" { 1 << 20 } else { 10 << 20 }
    });
    assert_eq!(leida.unwrap_err().estado(), 413, "PAG-011: sin esperar el cuerpo");
}

#[test]
fn pag_012_firmado_pero_no_json_es_400() {
    let p = prueba();
    let cuerpo = b"tipo=pago.aprobado&id=1";
    assert_eq!(p.avisar(cuerpo, &firmar(ahora(), cuerpo)).estado, 400, "PAG-012");
    assert_eq!(p.avisos(), 0, "PAG-012");
}

#[test]
fn pag_013_si_la_accion_falla_es_500_y_el_reintento_la_ejecuta() {
    let p = prueba();
    for tipo in ["falla", "panico"] {
        let cuerpo = format!(r#"{{"id":"evt_13","tipo":"{tipo}"}}"#);
        let firma = firmar(ahora(), cuerpo.as_bytes());
        assert_eq!(p.avisar(cuerpo.as_bytes(), &firma).estado, 500, "PAG-013: {tipo}");
        assert_eq!(p.avisar(cuerpo.as_bytes(), &firma).estado, 500, "PAG-013: {tipo}, el reintento vuelve a ejecutarla");
    }
}

#[test]
fn pag_014_un_aviso_no_pide_csrf_ni_abre_sesion() {
    let p = prueba();
    let cuerpo = br#"{"id":"evt_14","tipo":"pago.aprobado"}"#;
    let r = p.avisar(cuerpo, &firmar(ahora(), cuerpo));
    assert_eq!(r.estado, 200, "PAG-014: CSRF está activo y el aviso no lo pide");
    assert!(cabecera(&r, "Set-Cookie").is_none(), "PAG-014");
}

#[test]
fn pag_015_un_secreto_corto_falla_al_arrancar() {
    for secreto in ["", "quince-octetos!"] {
        let e = servidor().aviso("/aviso", secreto, |_| "ok").puerto(47990).escuchar().unwrap_err();
        assert_eq!(e.kind(), ErrorKind::InvalidInput, "PAG-015");
        assert!(!e.to_string().contains("quince"), "PAG-015 y PAG-029: el mensaje no lleva el secreto");
    }
}

#[test]
fn pag_016_los_401_no_dan_pistas() {
    let p = prueba();
    let cuerpo = br#"{"id":"evt_16","tipo":"pago.aprobado"}"#;
    let t = ahora();
    let esperada = Firma::nueva(SECRETO).firmar(t, cuerpo);
    let por_firma = p.avisar(cuerpo, &format!("t={t},v1={}", "0".repeat(64)));
    let por_tiempo = p.avisar(cuerpo, &firmar(t - 600, cuerpo));
    assert_eq!((por_firma.estado, por_tiempo.estado), (401, 401), "PAG-016");
    assert_eq!(por_firma.cuerpo, por_tiempo.cuerpo, "PAG-016");
    for r in [&por_firma, &por_tiempo] {
        let todo = format!("{} {:?}", String::from_utf8_lossy(&r.cuerpo), r.extra);
        assert!(!todo.contains(&esperada) && !todo.contains(SECRETO), "PAG-016");
    }
}

#[test]
fn pag_017_en_get_la_clave_se_ignora() {
    let p = prueba();
    let r = p.s.responder(&peticion("GET", "/cobro", &[("Idempotency-Key", "no vale")], b""), "x");
    assert_eq!(r.estado, 200, "PAG-017");
}

#[test]
fn pag_018_sin_clave_la_accion_corre_cada_vez() {
    let p = prueba();
    assert_eq!(p.cobrar(None, "{}", "a").estado, 200, "PAG-018");
    assert_eq!(p.cobrar(None, "{}", "a").estado, 200, "PAG-018");
    assert_eq!(p.cobros(), 2, "PAG-018");
}

#[test]
fn pag_019_la_clave_tiene_forma_y_las_comillas_no_cuentan() {
    let p = prueba();
    let larga = "a".repeat(256);
    for mala in ["", larga.as_str(), "a b", "añ", "a/b", "uno, dos"] {
        assert_eq!(p.cobrar(Some(mala), "{}", "a").estado, 400, "PAG-019: {mala:?}");
    }
    assert_eq!(p.cobros(), 0, "PAG-019");
    assert_eq!(p.cobrar(Some(&"b".repeat(255)), "{}", "a").estado, 200, "PAG-019");
    assert_eq!(p.cobrar(Some("\"k-19:a_b.c\""), "{}", "a").estado, 200, "PAG-019");
    let r = p.cobrar(Some("k-19:a_b.c"), "{}", "a");
    assert_eq!(cabecera(&r, "Idempotent-Replayed"), Some("true"), "PAG-019: entre comillas es la misma clave");
}

#[test]
fn pag_020_la_repeticion_recibe_la_primera_respuesta() {
    let p = prueba();
    let a = p.cobrar(Some("k-20"), r#"{"monto":20}"#, "a");
    let b = p.cobrar(Some("k-20"), r#"{"monto":20}"#, "a");
    assert_eq!((a.estado, b.estado, p.cobros()), (200, 200, 1), "PAG-020");
    assert_eq!((&a.cuerpo, &a.tipo), (&b.cuerpo, &b.tipo), "PAG-020");
    assert!(cabecera(&a, "Idempotent-Replayed").is_none(), "PAG-020");
    assert_eq!(cabecera(&b, "Idempotent-Replayed"), Some("true"), "PAG-020");
    assert_eq!(cabecera(&b, "X-Cobro"), Some("si"), "PAG-020");
    assert!(cabecera(&b, "Set-Cookie").is_none(), "PAG-033: no se repite una cookie");
}

#[test]
fn pag_021_otra_huella_es_422_sin_tocar_lo_guardado() {
    let p = prueba();
    let a = p.cobrar(Some("k-21"), r#"{"monto":30}"#, "a");
    assert_eq!(p.cobrar(Some("k-21"), r#"{"monto":31}"#, "a").estado, 422, "PAG-021");
    let c = p.cobrar(Some("k-21"), r#"{"monto":30}"#, "a");
    assert_eq!((c.estado, &c.cuerpo, p.cobros()), (200, &a.cuerpo, 1), "PAG-021");
    let otro_camino = p.s.responder(
        &peticion("POST", "/cobro?x=1", &[("Authorization", "a"), ("Idempotency-Key", "k-21")], br#"{"monto":30}"#),
        "x",
    );
    assert_eq!(otro_camino.estado, 422, "PAG-021: la consulta es parte de la huella");
}

#[test]
fn pag_022_la_misma_clave_en_curso_es_409() {
    let p = Arc::new(prueba());
    let q = Arc::clone(&p);
    let primera = thread::spawn(move || q.cobrar(Some("k-22"), r#"{"espera":600}"#, "a").estado);
    thread::sleep(Duration::from_millis(200));
    assert_eq!(p.cobrar(Some("k-22"), r#"{"espera":600}"#, "a").estado, 409, "PAG-022");
    assert_eq!(primera.join().unwrap(), 200, "PAG-022");
    let despues = p.cobrar(Some("k-22"), r#"{"espera":600}"#, "a");
    assert_eq!(cabecera(&despues, "Idempotent-Replayed"), Some("true"), "PAG-022");
    assert_eq!(p.cobros(), 1, "PAG-022");
}

#[test]
fn pag_023_la_clave_vale_dentro_de_la_identidad() {
    let p = prueba();
    let a = p.cobrar(Some("k-23"), "{}", "Bearer a");
    let b = p.cobrar(Some("k-23"), "{}", "Bearer b");
    assert_ne!(a.cuerpo, b.cuerpo, "PAG-023");
    assert!(cabecera(&b, "Idempotent-Replayed").is_none(), "PAG-023");
    let con_sesion = p.s.responder(
        &peticion("POST", "/cobro", &[("Authorization", "Bearer a"), ("Cookie", "cero_sid=otra"), ("Idempotency-Key", "k-23")], b"{}"),
        "x",
    );
    assert!(cabecera(&con_sesion, "Idempotent-Replayed").is_none(), "PAG-023: la cookie de sesión también cuenta");
    assert_eq!(p.cobros(), 3, "PAG-023");
}

#[test]
fn pag_024_lo_que_responde_la_accion_se_guarda_y_un_rechazo_previo_no_gasta_la_clave() {
    let p = prueba();
    for (clave, cuerpo, estado) in
        [("k-24", r#"{"falla":true}"#, 500), ("k-24d", r#"{"estado":503}"#, 503), ("k-24e", r#"{"panico":true}"#, 500)]
    {
        p.repite(clave, cuerpo, estado);
    }
    assert_eq!(p.cobrar(Some("k-24b"), "{roto", "a").estado, 400, "PAG-024");
    let otra_vez = p.cobrar(Some("k-24b"), "{roto", "a");
    assert_eq!((otra_vez.estado, cabecera(&otra_vez, "Idempotent-Replayed")), (400, Some("true")),
               "PAG-024: el 400 de la acción se guarda");
    let antes = p.cobros();
    let bloqueada = p.s.responder(
        &peticion("POST", "/cobro", &[("Authorization", "a"), ("Idempotency-Key", "k-24c"), ("X-Bloquear", "1")], b"{}"),
        "x",
    );
    assert_eq!((bloqueada.estado, p.cobros()), (403, antes), "PAG-024");
    let despues = p.cobrar(Some("k-24c"), "{}", "a");
    assert_eq!((despues.estado, p.cobros()), (200, antes + 1), "PAG-024: el rechazo antes de la acción no gastó la clave");
    assert!(cabecera(&despues, "Idempotent-Replayed").is_none(), "PAG-024");
}

#[test]
fn pag_025_lo_guardado_dura_lo_que_dice_la_retencion() {
    let m = Memoria::nueva(10, 1 << 20, Duration::from_millis(100));
    let g = Respuesta::texto("uno");
    assert_eq!(m.reservar("k", "h"), Ok(Reserva::Nueva(1)), "PAG-025");
    m.guardar("k", 1, Some(g.clone())).unwrap();
    assert_eq!(m.reservar("k", "h"), Ok(Reserva::Hecha(Some(g))), "PAG-025");
    thread::sleep(Duration::from_millis(150));
    assert_eq!(m.reservar("k", "h"), Ok(Reserva::Nueva(2)), "PAG-025: vencida, la clave es nueva");
}

struct Compartido {
    dentro: Memoria,
    arriendo: Option<Duration>,
    llamadas: Mutex<Vec<&'static str>>,
}

impl Compartido {
    fn nuevo(arriendo: Option<Duration>) -> Arc<Compartido> {
        Arc::new(Compartido { dentro: Memoria::default(), arriendo, llamadas: Mutex::new(Vec::new()) })
    }
}

impl Operaciones for Compartido {
    fn reservar(&self, llave: &str, huella: &str) -> Result<Reserva, String> {
        self.llamadas.lock().unwrap().push("reservar");
        self.dentro.reservar(llave, huella)
    }

    fn guardar(&self, llave: &str, ficha: u64, respuesta: Option<Respuesta>) -> Result<(), String> {
        self.llamadas.lock().unwrap().push("guardar");
        self.dentro.guardar(llave, ficha, respuesta)
    }

    fn arriendo(&self) -> Option<Duration> {
        self.arriendo
    }

    fn renovar(&self, _: &str, _: u64) -> Result<(), String> {
        self.llamadas.lock().unwrap().push("renovar");
        Ok(())
    }
}

#[test]
fn pag_026_el_almacen_se_puede_cambiar() {
    let almacen = Compartido::nuevo(None);
    let p = prueba_con(Firma::nueva(SECRETO), Some(almacen.clone()));
    p.cobrar(Some("k-26"), "{}", "a");
    let r = p.cobrar(Some("k-26"), "{}", "a");
    assert_eq!(cabecera(&r, "Idempotent-Replayed"), Some("true"), "PAG-026");
    assert_eq!(*almacen.llamadas.lock().unwrap(), ["reservar", "guardar", "reservar"], "PAG-026");
}

#[test]
fn pag_027_lleno_es_503_con_retry_after_y_no_olvida_claves_vivas() {
    let p = prueba_con(Firma::nueva(SECRETO), Some(Arc::new(Memoria::nueva(1, 1 << 20, Duration::from_secs(60)))));
    assert_eq!(p.cobrar(Some("k-27"), "{}", "a").estado, 200, "PAG-027");
    let lleno = p.cobrar(Some("k-27b"), "{}", "a");
    assert_eq!((lleno.estado, cabecera(&lleno, "Retry-After").is_some()), (503, true), "PAG-027");
    let vieja = p.cobrar(Some("k-27"), "{}", "a");
    assert_eq!(cabecera(&vieja, "Idempotent-Replayed"), Some("true"), "PAG-027: la clave viva sigue");
    let m = Memoria::nueva(10, TOPE_GUARDADA + 4, Duration::from_secs(60));
    m.reservar("a", "h").unwrap();
    m.guardar("a", 1, Some(Respuesta::texto("cinco"))).unwrap();
    assert_eq!(m.reservar("b", "h"), Ok(Reserva::Lleno), "PAG-027: tope de octetos");
}

#[test]
fn pag_028_ni_firmas_ni_credenciales_ni_cuerpos_van_al_log() {
    let p = prueba();
    let cuerpo = br#"{"id":"evt_28","tipo":"falla","tarjeta":"tok_secreto"}"#;
    let firma = firmar(ahora(), cuerpo);
    p.avisar(cuerpo, &firma);
    p.cobrar(Some("k-28"), r#"{"falla":true,"dato":"privado"}"#, "Bearer credencial");
    let log = p.s.log().lineas().join("\n");
    for nada in [firma.as_str(), "tok_secreto", "privado", "credencial", "k-28"] {
        assert!(!log.contains(nada), "PAG-028: {nada} en el log");
    }
}

#[test]
fn pag_029_el_secreto_no_aparece_en_ninguna_respuesta_ni_en_el_log() {
    let p = prueba();
    let cuerpo = br#"{"id":"evt_29","tipo":"falla"}"#;
    let mut vistos = String::new();
    for firma in [firmar(ahora(), cuerpo), "basura".into(), format!("t={},v1=00", ahora())] {
        let r = p.avisar(cuerpo, &firma);
        vistos.push_str(&format!("{} {:?}", String::from_utf8_lossy(&r.cuerpo), r.extra));
    }
    vistos.push_str(&p.s.log().lineas().join("\n"));
    assert!(!vistos.contains(SECRETO), "PAG-029");
}

#[test]
fn pag_030_una_respuesta_que_no_cabe_se_entrega_y_la_clave_queda_usada() {
    let p = prueba();
    let justo = TOPE_GUARDADA - "text/plain; charset=utf-8".len();
    p.repite("k-30a", &format!(r#"{{"grande":{justo}}}"#), 200);
    let grande = format!(r#"{{"grande":{}}}"#, justo + 1);
    let a = p.cobrar(Some("k-30"), &grande, "a");
    assert_eq!((a.estado, a.cuerpo.len()), (200, justo + 1), "PAG-030: se entrega igual");
    let b = p.cobrar(Some("k-30"), &grande, "a");
    assert_eq!((b.estado, p.cobros()), (409, 2), "PAG-030: no se ejecuta otra vez");
    assert!(b.cuerpo.len() < 200, "PAG-030: cuerpo breve");
    let log = p.s.log().lineas().join("\n");
    assert!(log.contains("no se guarda") && !log.contains("k-30"), "PAG-030: aviso en el log, sin la clave");
}

#[test]
fn pag_023_dos_campos_cookie_no_borran_la_sesion_de_la_identidad() {
    let p = prueba();
    let pedir = |sid: &str| {
        let crudo = format!(
            "POST /cobro HTTP/1.1\r\nHost: x\r\nCookie: tema=oscuro\r\nCookie: cero_sid={sid}\r\nIdempotency-Key: k-23c\r\nContent-Length: 2\r\n\r\n{{}}"
        );
        let leida = peticion::leer(&mut BufReader::new(Cursor::new(crudo.into_bytes())), 1 << 20).unwrap();
        assert_eq!(leida.cabecera("cookie"), Some(format!("tema=oscuro; cero_sid={sid}").as_str()), "PAG-023");
        p.s.responder(&leida, "x")
    };
    let a = pedir("de-ana");
    let b = pedir("de-beto");
    assert_ne!(a.cuerpo, b.cuerpo, "PAG-023: otra sesión es otra identidad");
    assert!(cabecera(&b, "Idempotent-Replayed").is_none(), "PAG-023");
    assert_eq!(p.cobros(), 2, "PAG-023");
}

#[test]
fn pag_009_el_mismo_aviso_mientras_el_primero_corre_es_409() {
    let p = Arc::new(prueba());
    let cuerpo = br#"{"id":"evt_9c","tipo":"pago.aprobado","espera":600}"#;
    let firma = firmar(ahora(), cuerpo);
    let (q, f) = (Arc::clone(&p), firma.clone());
    let primero = thread::spawn(move || q.avisar(cuerpo, &f).estado);
    thread::sleep(Duration::from_millis(200));
    assert_eq!(p.avisar(cuerpo, &firma).estado, 409, "PAG-009: en curso");
    assert_eq!(primero.join().unwrap(), 200, "PAG-009");
    assert_eq!(p.avisar(cuerpo, &firma).estado, 204, "PAG-009: visto solo después del 2xx");
    assert_eq!(p.avisos(), 1, "PAG-009");
}

#[test]
fn pag_027_lleno_purga_lo_vencido_como_mucho_una_vez_por_segundo() {
    let m = Memoria::nueva(1, 1 << 20, Duration::from_millis(50));
    let g = Respuesta::nada();
    m.reservar("a", "h").unwrap();
    m.guardar("a", 1, Some(g)).unwrap();
    thread::sleep(Duration::from_millis(100));
    assert_eq!(m.reservar("b", "h"), Ok(Reserva::Lleno), "PAG-027: no recorre el almacén en cada petición");
    thread::sleep(Duration::from_millis(1000));
    assert_eq!(m.reservar("b", "h"), Ok(Reserva::Nueva(2)), "PAG-027: pasado el segundo, lo vencido se purga");
}

#[test]
fn pag_015_el_nombre_de_la_cabecera_de_firma_es_un_token() {
    for nombre in ["", "Mi Firma", "Firma:", "Fírma", "Firma\r\nX"] {
        let firma = Firma::nueva(SECRETO).cabecera(nombre);
        let e = servidor().aviso("/aviso", firma, |_| "ok").puerto(47991).escuchar().unwrap_err();
        assert_eq!(e.kind(), ErrorKind::InvalidInput, "PAG-015: {nombre:?}");
    }
    let p = prueba_con(Firma::nueva(SECRETO).cabecera("Stripe-Signature"), None);
    let cuerpo = br#"{"id":"evt_15","tipo":"pago.aprobado"}"#;
    let r = p.s.responder(&peticion("POST", "/aviso", &[("Stripe-Signature", &firmar(ahora(), cuerpo))], cuerpo), "x");
    assert_eq!(r.estado, 200, "PAG-004: el nombre se configura");
}

#[test]
fn pag_004_dos_campos_de_firma_son_400_aunque_se_junten() {
    let p = prueba();
    let cuerpo = br#"{"id":"evt_4d","tipo":"pago.aprobado"}"#;
    let crudo = format!(
        "POST /aviso HTTP/1.1\r\nHost: x\r\nFirma: {}\r\nFirma: v1={}\r\nContent-Length: {}\r\n\r\n{}",
        firmar(ahora(), cuerpo), "0".repeat(64), cuerpo.len(), String::from_utf8_lossy(cuerpo)
    );
    let leida = peticion::leer(&mut BufReader::new(Cursor::new(crudo.into_bytes())), 1 << 20).unwrap();
    assert_eq!(leida.repetidas, ["firma"], "PAG-004");
    assert_eq!(p.s.responder(&leida, "x").estado, 400, "PAG-004: dos campos, aunque el segundo no traiga t");
    assert_eq!(p.avisos(), 0, "PAG-004");
}

#[test]
fn pag_011_en_http2_el_tope_del_aviso_vale_para_el_content_length_anunciado() {
    let puerto = TcpListener::bind("127.0.0.1:0").unwrap().local_addr().unwrap().port();
    thread::spawn(move || servidor().aviso("/aviso", SECRETO, |_| "ok").patch("/aviso", |_| "ok").post("/otra", |_| "ok").puerto(puerto).escuchar());
    let mut c = (0..100)
        .find_map(|_| TcpStream::connect(("127.0.0.1", puerto)).ok().or_else(|| {
            thread::sleep(Duration::from_millis(50));
            None
        }))
        .unwrap();
    c.set_read_timeout(Some(Duration::from_secs(5))).unwrap();
    c.write_all(PREAMBULO).unwrap();
    Trama { tipo: SETTINGS, banderas: 0, flujo: 0, carga: Vec::new() }.escribir(&mut c).unwrap();
    let mut d = Decodificador::nuevo(4096, 1 << 20);
    for (flujo, metodo, camino, esperado) in
        [(1, "POST", "/aviso", Some("413")), (3, "POST", "/otra", None), (5, "PATCH", "/aviso", None)]
    {
        let cabeceras = [(":method", metodo), (":scheme", "http"), (":path", camino), (":authority", "a"),
                         ("content-length", "1048577")].map(|(n, v)| (n.to_string(), v.to_string()));
        let carga = Codificador::codificar(&cabeceras);
        Trama { tipo: HEADERS, banderas: FIN_CABECERAS, flujo, carga }.escribir(&mut c).unwrap();
        let mut estado = None;
        let hasta = std::time::Instant::now() + Duration::from_millis(500);
        while std::time::Instant::now() < hasta {
            c.set_read_timeout(Some(Duration::from_millis(300))).unwrap();
            let Ok(t) = Trama::leer(&mut c, 1 << 24) else { break };
            if t.flujo == flujo && t.tipo == HEADERS {
                estado = Some(d.decodificar(&t.carga).unwrap()[0].1.clone());
                break;
            }
        }
        assert_eq!(estado.as_deref(), esperado, "PAG-011: {metodo} {camino} sobre HTTP/2");
    }
}

#[test]
fn pag_031_si_cero_no_puede_formar_la_respuesta_es_500_y_se_repite() {
    let p = prueba();
    p.repite("k-31", r#"{"irrepresentable":true}"#, 500);
    let sin_clave = p.cobrar(None, r#"{"irrepresentable":true}"#, "a");
    assert_eq!(sin_clave.estado, 500, "PAG-031: un número que JSON no representa es 500, no null");
}

#[test]
fn pag_032_un_aviso_no_pasa_por_idempotente() {
    let p = prueba();
    let cuerpo = br#"{"id":"evt_32","tipo":"pago.aprobado"}"#;
    let t = ahora();
    let pedir = |firma: &str| {
        let h = [("Firma", firma), ("Idempotency-Key", "k-32")];
        p.s.responder(&peticion("POST", "/aviso", &h, cuerpo), "x")
    };
    assert_eq!(pedir(&format!("t={t},v1={}", "0".repeat(64))).estado, 401, "PAG-032");
    let buena = pedir(&firmar(t, cuerpo));
    assert_eq!((buena.estado, cabecera(&buena, "Idempotent-Replayed")), (200, None), "PAG-032: el 401 no quedó guardado");
}

#[test]
fn pag_026_la_marca_en_curso_no_caduca_mientras_la_accion_corre() {
    let m = Memoria::nueva(10, 4 << 20, Duration::from_millis(50));
    assert_eq!(m.reservar("k", "h"), Ok(Reserva::Nueva(1)), "PAG-026");
    thread::sleep(Duration::from_millis(100));
    assert_eq!(m.reservar("k", "h"), Ok(Reserva::EnCurso), "PAG-026: pasada la retención sigue en curso");
    let p = Arc::new(prueba_con(Firma::nueva(SECRETO), Some(Arc::new(Memoria::nueva(10, 4 << 20, Duration::from_millis(100))))));
    let q = Arc::clone(&p);
    let primera = thread::spawn(move || q.cobrar(Some("k-26a"), r#"{"espera":700}"#, "a").estado);
    thread::sleep(Duration::from_millis(400));
    assert_eq!(p.cobrar(Some("k-26a"), r#"{"espera":700}"#, "a").estado, 409, "PAG-026: el reintento no cobra otra vez");
    assert_eq!((primera.join().unwrap(), p.cobros()), (200, 1), "PAG-026");
}

#[test]
fn pag_026_quien_termina_tarde_no_toca_la_reserva_de_otro() {
    let m = Memoria::nueva(10, 4 << 20, Duration::from_millis(50));
    let g = Respuesta::texto("uno");
    assert_eq!(m.reservar("k", "h"), Ok(Reserva::Nueva(1)), "PAG-026");
    m.guardar("k", 1, Some(g)).unwrap();
    thread::sleep(Duration::from_millis(100));
    assert_eq!(m.reservar("k", "h"), Ok(Reserva::Nueva(2)), "PAG-026");
    m.guardar("k", 1, None).unwrap();
    assert_eq!(m.reservar("k", "h"), Ok(Reserva::EnCurso), "PAG-026: la reserva nueva sigue");
    m.guardar("k", 2, None).unwrap();
    assert_eq!(m.reservar("k", "h"), Ok(Reserva::Hecha(None)), "PAG-026: la propia sí se guarda");
}

#[test]
fn pag_026_un_almacen_compartido_renueva_la_marca_mientras_la_accion_corre() {
    let almacen = Compartido::nuevo(Some(Duration::from_millis(100)));
    let p = prueba_con(Firma::nueva(SECRETO), Some(almacen.clone()));
    assert_eq!(p.cobrar(Some("k-26r"), r#"{"espera":300}"#, "a").estado, 200, "PAG-026");
    let llamadas = almacen.llamadas.lock().unwrap().clone();
    let renovadas = llamadas.iter().filter(|l| **l == "renovar").count();
    assert!(renovadas >= 4, "PAG-026: renueva a la mitad del arriendo: {llamadas:?}");
    assert_eq!(llamadas.last(), Some(&"guardar"), "PAG-026: no renueva después de guardar");
}

#[test]
fn pag_023_solo_cuenta_el_valor_de_la_cookie_de_sesion() {
    let p = prueba();
    let pedir = |cookie: &str| {
        let h = [("Authorization", "a"), ("Cookie", cookie), ("Idempotency-Key", "k-23d")];
        p.s.responder(&peticion("POST", "/cobro", &h, b"{}"), "x")
    };
    pedir("tema=oscuro; cero_sid=s1");
    let otra = pedir("cero_sid=s1; idioma=es; tema=claro");
    assert_eq!(cabecera(&otra, "Idempotent-Replayed"), Some("true"), "PAG-023: otras cookies no cambian la identidad");
    assert_eq!(p.cobros(), 1, "PAG-023");
}

#[test]
fn pag_032_un_patch_en_el_camino_del_aviso_pasa_por_idempotente() {
    let cobros = Arc::new(AtomicU32::new(0));
    let c = Arc::clone(&cobros);
    let s = servidor()
        .aviso("/aviso", SECRETO, |_| "ok")
        .patch("/aviso", move |_| c.fetch_add(1, Ordering::SeqCst).to_string())
        .idempotente();
    let pedir = || s.responder(&peticion("PATCH", "/aviso", &[("Idempotency-Key", "k-32")], b"{}"), "x");
    assert_eq!(pedir().estado, 200, "PAG-032");
    let otra = pedir();
    assert_eq!(cabecera(&otra, "Idempotent-Replayed"), Some("true"), "PAG-032: la ruta resuelta decide");
    assert_eq!(cobros.load(Ordering::SeqCst), 1, "PAG-032");
}

#[test]
fn pag_031_un_estado_o_una_cabecera_imposibles_son_un_500_que_se_repite() {
    let p = prueba();
    for (clave, cuerpo) in [("k-31a", r#"{"estado":42}"#), ("k-31b", r#"{"estado":700}"#), ("k-31c", r#"{"cabecera":1}"#)] {
        p.repite(clave, cuerpo, 500);
    }
}

#[test]
fn pag_024_un_panico_o_un_estado_imposible_de_al_fallar_tambien_gasta_la_clave() {
    let al_fallar: [fn() -> Respuesta; 2] = [|| panic!("pánico pedido"), || Respuesta::texto("").estado(700)];
    for (i, manejar) in al_fallar.into_iter().enumerate() {
        let mut p = prueba();
        p.s = p.s.al_fallar(move |_, _| manejar());
        p.repite(&format!("k-24-{i}"), r#"{"falla":true}"#, 500);
    }
}

#[test]
fn pag_013_un_aviso_cuya_respuesta_no_puede_salir_no_queda_visto() {
    let corridas = Arc::new(AtomicU32::new(0));
    let n = Arc::clone(&corridas);
    let s = servidor().aviso("/aviso", SECRETO, move |_| match n.fetch_add(1, Ordering::SeqCst) {
        0 => Respuesta::texto("ok").cabecera("X-Nota", "a\r\nb"),
        1 => Respuesta::texto("ok").estado(700),
        _ => Respuesta::texto("ok"),
    });
    let cuerpo = br#"{"id":"evt_13f"}"#;
    let firma = firmar(ahora(), cuerpo);
    let estados = [(); 4].map(|_| s.responder(&peticion("POST", "/aviso", &[("Firma", &firma)], cuerpo), "x").estado);
    assert_eq!((estados, corridas.load(Ordering::SeqCst)), ([500, 500, 200, 204], 3), "PAG-013");
}

#[test]
fn pag_024_una_redireccion_se_repite_como_redireccion() {
    let s = servidor().post("/cobro", |_| Respuesta::redirigir("/recibo")).idempotente();
    for repetida in [None, Some("true")] {
        let r = s.responder(&peticion("POST", "/cobro", &[("Idempotency-Key", "k-24r")], b"{}"), "x");
        assert_eq!((r.estado, cabecera(&r, "Location")), (302, Some("/recibo")), "PAG-024");
        assert_eq!(cabecera(&r, "Idempotent-Replayed"), repetida, "PAG-024");
    }
}

struct Roto {
    al_reservar: bool,
}

impl Operaciones for Roto {
    fn reservar(&self, _: &str, _: &str) -> Result<Reserva, String> {
        if self.al_reservar { Err("sin conexión".into()) } else { Ok(Reserva::Nueva(1)) }
    }

    fn guardar(&self, _: &str, _: u64, _: Option<Respuesta>) -> Result<(), String> {
        Err("sin conexión".into())
    }
}

#[test]
fn pag_026_si_el_almacen_falla_despues_de_la_accion_la_respuesta_sale() {
    let p = prueba_con(Firma::nueva(SECRETO), Some(Arc::new(Roto { al_reservar: false })));
    let r = p.cobrar(Some("k-26g"), "{}", "a");
    assert_eq!((r.estado, p.cobros()), (200, 1), "PAG-026: la acción cobró, su respuesta sale");
    assert!(p.s.log().lineas().join("\n").contains("sin conexión"), "PAG-026: el fallo va al log");
    let p = prueba_con(Firma::nueva(SECRETO), Some(Arc::new(Roto { al_reservar: true })));
    let r = p.cobrar(Some("k-26g"), "{}", "a");
    assert_eq!((r.estado, cabecera(&r, "Retry-After").is_some(), p.cobros()), (503, true, 0),
               "PAG-026: sin almacén no se cobra");
}

#[test]
fn pag_027_una_reserva_en_curso_aparta_64_kib_y_las_cabeceras_cuentan() {
    let m = Memoria::default();
    for i in 0..4096 {
        assert!(matches!(m.reservar(&i.to_string(), "h"), Ok(Reserva::Nueva(_))), "PAG-027");
    }
    assert_eq!(m.reservar("otra", "h"), Ok(Reserva::Lleno), "PAG-027: 4096 cobros a la vez apartan los 256 MiB");
    let m = Memoria::nueva(10, TOPE_GUARDADA + 50, Duration::from_secs(60));
    m.reservar("a", "h").unwrap();
    m.guardar("a", 1, Some(Respuesta::nada().cabecera("X-Larga", &"v".repeat(100)))).unwrap();
    assert_eq!(m.reservar("b", "h"), Ok(Reserva::Lleno), "PAG-027: las cabeceras ocupan octetos");
}

#[test]
fn pag_024_la_accion_sin_ruta_pasa_por_las_mismas_guardas() {
    let veces = Arc::new(AtomicU32::new(0));
    let v = Arc::clone(&veces);
    let cobrar = move |_: &cero_http::Contexto| v.fetch_add(1, Ordering::SeqCst).to_string();
    let s = servidor().por_defecto(cobrar.clone()).idempotente();
    for _ in 0..2 {
        s.responder(&peticion("POST", "/nada", &[("Idempotency-Key", "k24")], b""), "x");
    }
    assert_eq!(veces.load(Ordering::SeqCst), 1, "PAG-024: sin ruta, la clave también vale");
    let g = servidor().por_defecto(cobrar).csrf(&[]);
    assert_eq!(g.responder(&peticion("POST", "/nada", &[], b""), "x").estado, 403, "SEG-016: sin ruta y sin token");
    assert_eq!(g.responder(&peticion("GET", "/nada", &[], b""), "x").estado, 200, "SEG-015: un GET sin ruta pasa");
}
