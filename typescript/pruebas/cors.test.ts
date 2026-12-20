import assert from "node:assert/strict"
import { test } from "node:test"
import { Cors, Respuesta, servidor, type OpcionesCors, type Servidor } from "../cero/indice.ts"
import { Peticion } from "../cero/peticion.ts"

const cabecera = (r: Respuesta, nombre: string) =>
  r.cabeceras.find(([n]) => n.toLowerCase() === nombre.toLowerCase())?.[1]

const deCors = (r: Respuesta) =>
  Object.fromEntries(
    r.cabeceras
      .filter(([n]) => n.toLowerCase().startsWith("access-control-"))
      .map(([n, v]) => [n.toLowerCase(), v]),
  )

function appCors(origenes: string | string[], opciones: OpcionesCors, contar: () => void): Servidor {
  return servidor()
    .cors(origenes, opciones)
    .get("/api", () => {
      contar()
      return "ok"
    })
    .get("/variada", () => new Respuesta(200, [["Vary", "Accept-Encoding"]], Buffer.from("ok")))
}

function pedirCors(s: Servidor, verbo: string, destino: string, cab: [string, string][] = []): Promise<Respuesta> {
  const p = new Peticion(verbo, destino, cab)
  p.cliente = "10.0.0.1"
  return s.responder(p)
}

test("SEG-008 origen permitido recibe permiso", async () => {
  let llamadas = 0
  const s = appCors(["https://app.pe"], {}, () => llamadas++)
  const r = await pedirCors(s, "GET", "/api", [["Origin", "https://app.pe"]])
  assert.equal(r.estado, 200)
  assert.equal(cabecera(r, "Access-Control-Allow-Origin"), "https://app.pe")
})

test("SEG-009 Vary: Origin se añade y se suma", async () => {
  let llamadas = 0
  const s = appCors(["https://app.pe"], {}, () => llamadas++)
  for (const origen of ["https://app.pe", "https://malo.pe"]) {
    const r = await pedirCors(s, "GET", "/api", [["Origin", origen]])
    assert.ok((cabecera(r, "Vary") ?? "").includes("Origin"), origen)
  }
  const r = await pedirCors(s, "GET", "/variada", [["Origin", "https://app.pe"]])
  assert.equal(r.cabeceras.filter(([n]) => n.toLowerCase() === "vary").length, 1)
  assert.equal(cabecera(r, "Vary"), "Accept-Encoding, Origin")
})

test("SEG-010 origen ajeno sin permiso pero no bloqueado", async () => {
  let llamadas = 0
  const s = appCors(["https://app.pe"], { credenciales: true }, () => llamadas++)
  const r = await pedirCors(s, "GET", "/api", [["Origin", "https://malo.pe"]])
  assert.equal(r.estado, 200)
  assert.equal(llamadas, 1)
  assert.deepEqual(deCors(r), {})
})

test("SEG-011 sin Origin ninguna cabecera CORS", async () => {
  let llamadas = 0
  const s = appCors(["https://app.pe"], { credenciales: true }, () => llamadas++)
  const r = await pedirCors(s, "GET", "/api")
  assert.equal(r.estado, 200)
  assert.deepEqual(deCors(r), {})
})

test("SEG-012 preflight admitido 204 y solo lo anunciado", async () => {
  let llamadas = 0
  const s = appCors(["https://app.pe"], {}, () => llamadas++)
  const r = await pedirCors(s, "OPTIONS", "/api", [
    ["Origin", "https://app.pe"],
    ["Access-Control-Request-Method", "POST"],
  ])
  assert.equal(r.estado, 204)
  assert.equal(llamadas, 0)
  assert.equal(cabecera(r, "Access-Control-Allow-Origin"), "https://app.pe")
  assert.ok((cabecera(r, "Access-Control-Allow-Methods") ?? "").includes("POST"))
  assert.ok((cabecera(r, "Access-Control-Allow-Headers") ?? "").includes("Content-Type"))
  assert.ok(Number(cabecera(r, "Access-Control-Max-Age")) > 0)
  assert.equal((await pedirCors(s, "OPTIONS", "/api", [
    ["Origin", "https://app.pe"],
    ["Access-Control-Request-Method", "PUT"],
    ["Access-Control-Request-Headers", "content-type, X-CSRF-TOKEN"],
  ])).estado, 204)
  assert.equal((await pedirCors(s, "OPTIONS", "/api", [
    ["Origin", "https://app.pe"],
    ["Access-Control-Request-Method", "PROPFIND"],
  ])).estado, 403)
  assert.equal((await pedirCors(s, "OPTIONS", "/api", [
    ["Origin", "https://app.pe"],
    ["Access-Control-Request-Method", "POST"],
    ["Access-Control-Request-Headers", "content-type, x-secreta"],
  ])).estado, 403)
})

test("SEG-013 preflight ajeno 403", async () => {
  let llamadas = 0
  const s = appCors(["https://app.pe"], {}, () => llamadas++)
  const r = await pedirCors(s, "OPTIONS", "/api", [
    ["Origin", "https://malo.pe"],
    ["Access-Control-Request-Method", "POST"],
  ])
  assert.equal(r.estado, 403)
  assert.equal(llamadas, 0)
  assert.deepEqual(deCors(r), {})
})

test("SEG-014 comodín y credenciales", async () => {
  let llamadas = 0
  const comodin = appCors("*", {}, () => llamadas++)
  assert.equal(cabecera(await pedirCors(comodin, "GET", "/api", [["Origin", "https://cualquiera.pe"]]), "Access-Control-Allow-Origin"), "*")
  const cred = appCors(["https://app.pe"], { credenciales: true }, () => llamadas++)
  const r = await pedirCors(cred, "GET", "/api", [["Origin", "https://app.pe"]])
  assert.equal(cabecera(r, "Access-Control-Allow-Origin"), "https://app.pe")
  assert.equal(cabecera(r, "Access-Control-Allow-Credentials"), "true")
  assert.throws(() => new Cors("*", { credenciales: true }), RangeError)
})

test("el 429 lleva CORS", async () => {
  let llamadas = 0
  const s = appCors(["https://app.pe"], {}, () => llamadas++).limite(1, 60_000)
  await pedirCors(s, "GET", "/api", [["Origin", "https://app.pe"]])
  const r = await pedirCors(s, "GET", "/api", [["Origin", "https://app.pe"]])
  assert.equal(r.estado, 429)
  assert.equal(cabecera(r, "Access-Control-Allow-Origin"), "https://app.pe")
})

test("OPTIONS sin Access-Control-Request-Method no es preflight", async () => {
  let llamadas = 0
  const s = appCors(["https://app.pe"], {}, () => llamadas++)
  assert.equal((await pedirCors(s, "OPTIONS", "/api", [["Origin", "https://app.pe"]])).estado, 405)
})
