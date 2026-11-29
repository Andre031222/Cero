import assert from "node:assert/strict"
import { spawn } from "node:child_process"
import { createServer } from "node:net"
import { after, before, test } from "node:test"

const AQUI = import.meta.dirname
let base = ""
let proceso: ReturnType<typeof spawn>

function puertoLibre(): Promise<number> {
  return new Promise((listo) => {
    const oyente = createServer().listen(0, "127.0.0.1", () => {
      const { port } = oyente.address() as { port: number }
      oyente.close(() => listo(port))
    })
  })
}

before(async () => {
  const puerto = await puertoLibre()
  base = `http://127.0.0.1:${puerto}`
  proceso = spawn(process.execPath, ["app.ts"], { cwd: AQUI, env: { ...process.env, PUERTO: String(puerto) }, stdio: "inherit" })
  const limite = performance.now() + 10_000
  for (;;) {
    try {
      await fetch(`${base}/`)
      return
    } catch (fallo) {
      if (performance.now() > limite) throw fallo
      await new Promise((listo) => setTimeout(listo, 50))
    }
  }
})

after(() => {
  proceso.kill()
})

test("GET / responde hola mundo", async () => {
  const r = await fetch(`${base}/`)
  assert.equal(r.status, 200)
  assert.equal(await r.text(), '{"hola":"mundo"}')
})

test("GET /saludo/{nombre} saluda por el nombre", async () => {
  assert.deepEqual(await (await fetch(`${base}/saludo/ana`)).json(), { saludo: "hola, ana" })
})

test("POST /eco devuelve el JSON que recibe", async () => {
  const enviado = { a: [1, 2], b: { c: "ñ" } }
  const r = await fetch(`${base}/eco`, { method: "POST", body: JSON.stringify(enviado) })
  assert.equal(r.status, 200)
  assert.deepEqual(await r.json(), enviado)
})

test("POST /eco devuelve tal cual una cadena, null o un número", async () => {
  for (const enviado of ['"hola"', "null", "3"]) {
    const r = await fetch(`${base}/eco`, { method: "POST", body: enviado })
    assert.equal(r.status, 200)
    assert.equal(r.headers.get("content-type"), "application/json")
    assert.equal(await r.text(), enviado)
  }
})

test("POST /eco con algo que no es JSON da 400", async () => {
  assert.equal((await fetch(`${base}/eco`, { method: "POST", body: "{no" })).status, 400)
})
