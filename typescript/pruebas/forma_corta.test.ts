import assert from "node:assert/strict"
import { test } from "node:test"
import { Peticion, Rechazo, Respuesta, redirigir, servidor } from "../cero/indice.ts"
import { conServidor, pedir } from "./ayuda.ts"

const BINARIO = Buffer.from(Array.from({ length: 256 }, (_, i) => i))

function deEjemplo() {
  const s = servidor()
    .get("/", () => ({ hola: "mundo" }))
    .get("/saludo/{nombre}", (p) => ({ saludo: `hola, ${p.variable("nombre")}` }))
    .post("/eco", (p) => p.json())
    .get("/texto", () => "hola")
    .get("/nada", () => undefined)
    .get("/nulo", () => null)
    .get("/lista", () => [1, "dos"])
    .get("/lejos", () => redirigir("/aqui"))
    .get("/binario", () => BINARIO)
    .get("/tarde", async (p) => {
      await new Promise((listo) => setTimeout(listo, 5))
      return { q: p.parametro("q") ?? null }
    })
    .get("/falla/{x}", () => {
      throw new Error("SECRETO-7f3")
    })
    .get("/rechaza", () => {
      throw new Rechazo(409, "ya existe")
    })
    .put("/a", () => "put")
    .delete("/a", () => "delete")
  s.avisar = () => {}
  return s
}

const responder = (verbo: string, destino: string, cuerpo?: string) =>
  deEjemplo().responder(new Peticion(verbo, destino, [["Host", "x"]], Buffer.from(cuerpo ?? "")))

const cabecera = (r: Respuesta, nombre: string) => r.cabeceras.find(([n]) => n.toLowerCase() === nombre)?.[1]

test("la forma corta registra y responde sin socket", async () => {
  const raiz = await responder("GET", "/")
  assert.equal(raiz.estado, 200)
  assert.equal(raiz.cuerpo.toString(), '{"hola":"mundo"}')
  assert.equal((await responder("GET", "/saludo/ana")).cuerpo.toString(), '{"saludo":"hola, ana"}')
  assert.equal((await responder("POST", "/eco", '{"a":[1,"ñ"]}')).cuerpo.toString(), '{"a":[1,"ñ"]}')
})

test("un cuerpo que no es JSON da 400", async () => {
  assert.equal((await responder("POST", "/eco", "{no")).estado, 400)
})

test("un patrón mal escrito falla al registrarlo, antes de escuchar", () => {
  assert.throws(() => servidor().get("/saludo/{nombre", () => "x"), /variable mal formada/)
})

test("RUT-012 una ruta inexistente responde 404", async () => {
  assert.equal((await responder("GET", "/no-existe")).estado, 404)
})

test("RUT-013 un verbo no admitido responde 405 con Allow", async () => {
  const r = await responder("POST", "/a")
  assert.equal(r.estado, 405)
  assert.equal(cabecera(r, "allow"), "DELETE, PUT")
  assert.equal(cabecera(await responder("DELETE", "/"), "allow"), "GET, HEAD")
})

test("RUT-011 HEAD responde las cabeceras de GET sin el cuerpo", async () => {
  await conServidor((s) => s.get("/", () => "hola"), async (p) => {
    const r = await pedir(p, "HEAD / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n", true)
    assert.equal(r.estado, 200)
    assert.match(r.cabeza, /Content-Length: 4/)
    assert.equal(r.cuerpo.length, 0)
  })
})

test("RUT-019 una cadena sale como texto y un objeto como JSON", async () => {
  const texto = await responder("GET", "/texto")
  assert.equal(cabecera(texto, "content-type"), "text/plain; charset=utf-8")
  assert.equal(texto.cuerpo.toString(), "hola")
  assert.equal(cabecera(await responder("GET", "/"), "content-type"), "application/json")
})

test("RUT-020 no devolver nada, o null, responde 204, sin Content-Length", async () => {
  assert.equal((await responder("GET", "/nada")).estado, 204)
  assert.equal((await responder("GET", "/nulo")).estado, 204)
  await conServidor((s) => s.get("/", () => undefined), async (p) => {
    const r = await pedir(p, "GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
    assert.equal(r.estado, 204)
    assert.doesNotMatch(r.cabeza, /Content-Length/i)
  })
})

test("RUT-021 una redirección responde 302 con Location", async () => {
  const r = await responder("GET", "/lejos")
  assert.equal(r.estado, 302)
  assert.equal(cabecera(r, "location"), "/aqui")
})

test("RUT-023 un cuerpo binario llega íntegro, ida y vuelta", async () => {
  assert.deepEqual((await responder("GET", "/binario")).cuerpo, BINARIO)
  await conServidor((s) => s.post("/eco", (p) => p.cuerpo), async (p) => {
    const cabeza = Buffer.from(`POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: ${BINARIO.length}\r\n\r\n`)
    const r = await pedir(p, Buffer.concat([cabeza, BINARIO]))
    assert.deepEqual(r.cuerpo, BINARIO)
  })
})

test("RUT-024 una excepción da 500 y no filtra su mensaje", async () => {
  const r = await responder("GET", "/falla/7")
  assert.equal(r.estado, 500)
  assert.doesNotMatch(r.cuerpo.toString(), /SECRETO/)
})

test("RUT-025 el 500 nombra la ruta que falló", async () => {
  assert.equal((await responder("GET", "/falla/7")).cuerpo.toString(), "error interno en GET /falla/7")
})

test("RUT-026 un fallo con estado declarado conserva su estado y su mensaje", async () => {
  const r = await responder("GET", "/rechaza")
  assert.equal(r.estado, 409)
  assert.equal(r.cuerpo.toString(), "ya existe")
})

test("una acción asíncrona se espera, y la consulta se lee por nombre", async () => {
  assert.equal((await responder("GET", "/tarde?q=a%20b")).cuerpo.toString(), '{"q":"a b"}')
})

test("HTTP-033 una cabecera de respuesta con salto de línea da 500 y no se envía", async () => {
  await conServidor((s) => s.get("/", () => new Respuesta(200).con("X-A", "a\r\nSet-Cookie: x=1")), async (p) => {
    const r = await pedir(p, "GET / HTTP/1.1\r\nHost: x\r\n\r\n")
    assert.equal(r.estado, 500)
    assert.doesNotMatch(r.cabeza, /Set-Cookie/)
  })
})

test("RUT-019 devolver una lista también es JSON", async () => {
  const r = await responder("GET", "/lista")
  assert.equal(cabecera(r, "content-type"), "application/json")
  assert.equal(r.cuerpo.toString(), '[1,"dos"]')
})

test("HTTP-031 escuchar() sin puerto toma PUERTO, atiende en 127.0.0.1 y no arranca con uno malo", async () => {
  const antes = process.env["PUERTO"]
  try {
    const libre = servidor()
    const puerto = await libre.escuchar(0)
    await libre.cerrar()
    process.env["PUERTO"] = String(puerto)
    const s = servidor().get("/", () => "ok")
    assert.equal(await s.escuchar(), puerto)
    try {
      assert.equal((await pedir(puerto, "GET / HTTP/1.1\r\nHost: x\r\n\r\n")).estado, 200)
    } finally {
      await s.cerrar()
    }
    for (const malo of ["abc", "+8080", " 8080", "8080 ", "8080\n", "0", "-1", "65536", "1e3", "0x50", "", "٨٠٨٠"]) {
      process.env["PUERTO"] = malo
      assert.throws(() => servidor().escuchar(), { name: "RangeError", message: /PUERTO/ }, JSON.stringify(malo))
    }
  } finally {
    if (antes === undefined) delete process.env["PUERTO"]
    else process.env["PUERTO"] = antes
  }
})
