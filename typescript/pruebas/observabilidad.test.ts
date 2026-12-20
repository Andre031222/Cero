import assert from "node:assert/strict"
import { test } from "node:test"
import { Acceso, Metricas, Peticion, Registrador, Salud, servidor, texto } from "../cero/indice.ts"

test("OBS-001 OBS-002 OBS-003 OBS-004 OBS-005 OBS-006 OBS-007 salud", async () => {
  const s = new Salud()
    .comprobacion("bd", () => true)
    .comprobacion("cache", () => true)
  const vivo = s.vivo(new Peticion("GET", "/vivo"))
  assert.equal(vivo.estado, 200)
  const datosVivo = JSON.parse(vivo.cuerpo.toString()) as { estado: string; activo_ms: number }
  assert.equal(datosVivo.estado, "vivo")
  assert.ok(datosVivo.activo_ms >= 0)

  const listo = s.listo(new Peticion("GET", "/listo"))
  assert.equal(listo.estado, 200)
  const datosListo = JSON.parse(listo.cuerpo.toString()) as { estado: string; comprobaciones: Record<string, string> }
  assert.equal(datosListo.estado, "listo")
  assert.equal(datosListo.comprobaciones["bd"], "bien")

  const fallo = new Salud()
    .comprobacion("bd", () => false)
    .comprobacion("cola", () => { throw new Error("sin red") })
  const rFallo = fallo.listo(new Peticion("GET", "/listo"))
  assert.equal(rFallo.estado, 503)
  const datosFallo = JSON.parse(rFallo.cuerpo.toString()) as { estado: string; comprobaciones: Record<string, string> }
  assert.equal(datosFallo.estado, "no listo")
  assert.equal(datosFallo.comprobaciones["bd"], "mal")
  assert.ok((datosFallo.comprobaciones["cola"] ?? "").includes("sin red"))

  const publico = new Salud(true).comprobacion("bd", () => false)
  const rPub = publico.listo(new Peticion("GET", "/listo"))
  assert.equal(rPub.estado, 503)
  const datosPub = JSON.parse(rPub.cuerpo.toString()) as Record<string, unknown>
  assert.equal(datosPub["estado"], "no listo")
  assert.equal("comprobaciones" in datosPub, false)
})

test("OBS-008 OBS-009 OBS-010 OBS-011 OBS-012 registro", async () => {
  const lineas: string[] = []
  const reg = new Registrador("AVISO", (l) => lineas.push(l))
  reg.escribir("INFO", "app", "ignorado")
  reg.escribir("AVISO", "app", "hola {} {}", undefined, "Ana", 3)
  reg.escribir("ERROR", "app", "salto\nlinea", new Error("boom\r\n"))
  assert.equal(lineas.length, 2)
  assert.ok(lineas[0]?.includes("AVISO app hola Ana 3"))
  assert.ok(lineas[1]?.includes("ERROR app salto\\x0alinea | Error: boom\\x0d\\x0a"))

  const avisos: string[] = []
  const s = servidor().get("/vista", () => texto("ok").con("X-Mala", "a\nb"))
  s.avisar = (m) => avisos.push(m)
  const r = await s.responder(new Peticion("GET", "/vista"))
  assert.equal(r.estado, 500)
  assert.ok(avisos.some((a) => a.includes("X-Mala")))
})

test("OBS-013 OBS-014 OBS-019 OBS-022 OBS-023 métricas y acceso", async () => {
  const metricas = new Metricas("/salud")
  const lineas: string[] = []
  const acceso = new Acceso((l) => lineas.push(l), "/salud")
  const s = servidor()
    .conMetricas(metricas)
    .conAcceso(acceso)
    .get("/usuarios/{id}", (p) => texto(p.variable("id") ?? ""))
    .get("/salud/vivo", () => texto("vivo"))
    .get("/falla", () => { throw new Error("boom") })
  s.avisar = () => {}

  assert.equal((await s.responder(new Peticion("GET", "/usuarios/42"))).estado, 200)
  assert.equal((await s.responder(new Peticion("GET", "/usuarios/99"))).estado, 200)
  assert.equal((await s.responder(new Peticion("GET", "/falla"))).estado, 500)
  assert.equal((await s.responder(new Peticion("GET", "/no-existe"))).estado, 404)
  assert.equal((await s.responder(new Peticion("GET", "/salud/vivo"))).estado, 200)

  const expo = metricas.exponer(new Peticion("GET", "/metricas"))
  assert.equal(expo.estado, 200)
  const cuerpo = expo.cuerpo.toString()
  assert.ok(cuerpo.includes('cero_requests_total{ruta="/usuarios/{id}"} 2'))
  assert.ok(cuerpo.includes('cero_request_errors_total{ruta="/falla"} 1'))
  assert.ok(cuerpo.includes('cero_requests_total{ruta="(sin ruta)"} 1'))
  assert.equal(cuerpo.includes("/salud"), false)
  assert.ok(cuerpo.includes("cero_all_requests_total 4"))
  assert.ok(cuerpo.includes("cero_all_request_errors_total 2"))
  assert.ok(cuerpo.includes("cero_uptime_ms "))

  assert.equal(lineas.length, 4)
  assert.ok(lineas.some((l) => l.includes('"GET /usuarios/42 HTTP/1.1" 200 2')))
  assert.equal(lineas.some((l) => l.includes("/salud/vivo")), false)

  assert.throws(() => new Metricas("/"))
  assert.throws(() => new Acceso(() => {}, "/"))
})
