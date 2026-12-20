import assert from "node:assert/strict"
import { test } from "node:test"
import { Respuesta, servidor, type Servidor } from "../cero/indice.ts"
import { Peticion } from "../cero/peticion.ts"
import { conServidor, pedir } from "./ayuda.ts"

const cabecera = (r: Respuesta, nombre: string) =>
  r.cabeceras.find(([n]) => n.toLowerCase() === nombre.toLowerCase())?.[1]

function appCabeceras(): Servidor {
  const s = servidor()
    .get("/", () => "ok")
    .get("/falla", () => {
      throw new Error("boom")
    })
    .get("/propia", () => new Respuesta(200, [["X-Frame-Options", "SAMEORIGIN"]], Buffer.from("ok")))
    .get("/mal", () => new Respuesta(200, [["X-Vista", "a\nb"]], Buffer.from("ok")))
  s.avisar = () => {}
  return s
}

function pedirSegura(s: Servidor, verbo: string, destino: string, segura = false): Promise<Respuesta> {
  const p = new Peticion(verbo, destino)
  p.segura = segura
  return s.responder(p)
}

test("SEG-001 nosniff en toda respuesta", async () => {
  const s = appCabeceras()
  for (const [verbo, destino, estado] of [["GET", "/", 200], ["GET", "/nada", 404], ["PUT", "/", 405], ["GET", "/falla", 500]] as const) {
    const r = await pedirSegura(s, verbo, destino)
    assert.equal(r.estado, estado)
    assert.equal(cabecera(r, "X-Content-Type-Options"), "nosniff")
  }
  s.limite(1, 60_000)
  const a = new Peticion("GET", "/")
  a.cliente = "10.0.0.1"
  await s.responder(a)
  const b = new Peticion("GET", "/")
  b.cliente = "10.0.0.1"
  const r = await s.responder(b)
  assert.equal(r.estado, 429)
  assert.equal(cabecera(r, "X-Content-Type-Options"), "nosniff")
})

test("SEG-001 nosniff también en el rechazo del parser", async () => {
  await conServidor(
    () => appCabeceras(),
    async (puerto) => {
      const r = await pedir(puerto, "GET / HTTP/1.1\r\nConnection: close\r\n\r\n")
      assert.equal(r.estado, 400)
      assert.match(r.cabeza, /x-content-type-options:\s*nosniff/i)
      assert.match(r.cabeza, /x-frame-options:\s*DENY/i)
    },
  )
})

test("SEG-002 impide el enmarcado por defecto", async () => {
  assert.equal(cabecera(await pedirSegura(appCabeceras(), "GET", "/"), "X-Frame-Options"), "DENY")
})

test("SEG-003 declara política de referente", async () => {
  assert.equal(cabecera(await pedirSegura(appCabeceras(), "GET", "/"), "Referrer-Policy"), "strict-origin-when-cross-origin")
})

test("SEG-004 deniega cámara, micrófono y ubicación", async () => {
  const politica = cabecera(await pedirSegura(appCabeceras(), "GET", "/"), "Permissions-Policy") ?? ""
  for (const permiso of ["camera=()", "microphone=()", "geolocation=()"]) assert.ok(politica.includes(permiso), permiso)
})

test("SEG-005 sin TLS no hay HSTS", async () => {
  const s = appCabeceras()
  assert.equal(cabecera(await pedirSegura(s, "GET", "/", false), "Strict-Transport-Security"), undefined)
  assert.match(cabecera(await pedirSegura(s, "GET", "/", true), "Strict-Transport-Security") ?? "", /max-age=/)
  await conServidor(
    () => appCabeceras(),
    async (puerto) => {
      const r = await pedir(puerto, "GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
      assert.equal(r.estado, 200)
      assert.doesNotMatch(r.cabeza, /strict-transport-security/i)
    },
  )
})

test("SEG-006 sin CSP declarada no se inventa una", async () => {
  const s = appCabeceras()
  for (const segura of [false, true]) {
    assert.equal(cabecera(await pedirSegura(s, "GET", "/", segura), "Content-Security-Policy"), undefined)
  }
})

test("SEG-007 aflojar el enmarcado y declarar CSP sin tocar el resto", async () => {
  const base = await pedirSegura(appCabeceras(), "GET", "/")
  const medida = appCabeceras().cabeceras({ enmarcado: "SAMEORIGIN", csp: "default-src 'self'" })
  const r = await pedirSegura(medida, "GET", "/")
  assert.equal(cabecera(r, "X-Frame-Options"), "SAMEORIGIN")
  assert.equal(cabecera(r, "Content-Security-Policy"), "default-src 'self'")
  for (const nombre of ["X-Content-Type-Options", "Referrer-Policy", "Permissions-Policy"]) {
    assert.equal(cabecera(r, nombre), cabecera(base, nombre))
  }
})

test("la cabecera propia gana sin duplicarse", async () => {
  const r = await pedirSegura(appCabeceras(), "GET", "/propia")
  const cuantas = r.cabeceras.filter(([n]) => n.toLowerCase() === "x-frame-options").length
  assert.equal(cuantas, 1)
  assert.equal(cabecera(r, "X-Frame-Options"), "SAMEORIGIN")
})

test("cada servidor tiene sus cabeceras", async () => {
  const a = appCabeceras().cabeceras({ enmarcado: "SAMEORIGIN" })
  const b = appCabeceras()
  assert.equal(cabecera(await pedirSegura(a, "GET", "/"), "X-Frame-Options"), "SAMEORIGIN")
  assert.equal(cabecera(await pedirSegura(b, "GET", "/"), "X-Frame-Options"), "DENY")
})

test("cabeceras al azar", async () => {
  const semilla = 20261219
  let estado = semilla >>> 0
  const siguiente = () => {
    estado = (Math.imul(estado, 1664525) + 1013904223) >>> 0
    return estado
  }
  const s = appCabeceras()
  const caminos = ["/", "/nada", "/propia", "/falla", "/mal"]
  const verbos = ["GET", "POST", "PUT", "DELETE"]
  for (let paso = 0; paso < 2000; paso++) {
    const verbo = verbos[siguiente() % verbos.length]!
    const camino = caminos[siguiente() % caminos.length]!
    const segura = (siguiente() & 1) === 1
    const r = await pedirSegura(s, verbo, camino, segura)
    assert.equal(cabecera(r, "X-Content-Type-Options"), "nosniff", `semilla=${semilla} paso=${paso}`)
    assert.equal(cabecera(r, "Referrer-Policy"), "strict-origin-when-cross-origin", `semilla=${semilla} paso=${paso}`)
    assert.equal(cabecera(r, "Strict-Transport-Security") !== undefined, segura, `semilla=${semilla} paso=${paso} hsts`)
    assert.equal(cabecera(r, "Content-Security-Policy"), undefined, `semilla=${semilla} paso=${paso} csp`)
  }
})
