import assert from "node:assert/strict"
import { after, before, test } from "node:test"
import { servidor } from "../cero/indice.ts"
import { arrancar, cerrada, conServidor, conectar, leerRespuesta, pedir } from "./ayuda.ts"

const comun = servidor()
  .get("/eco", (p) => p.cuerpo)
  .post("/eco", (p) => p.cuerpo)
  .get("/host", (p) => p.cabecera("host") ?? "")
  .get("/destino", (p) => `${p.camino}|${p.consulta}`)
  .get("/grande", () => Buffer.alloc(4 << 20, "g"))
let puerto = 0

before(async () => {
  puerto = await arrancar(comun)
})
after(() => comun.cerrar())

const estado = async (crudo: string) => (await pedir(puerto, crudo)).estado

const VECTORES: [string, string, number][] = [
  ["HTTP-001 origin-form", "GET /eco HTTP/1.1\r\nHost: x\r\n\r\n", 200],
  ["HTTP-002 absolute-form en una petición normal", "GET http://x/eco HTTP/1.1\r\nHost: x\r\n\r\n", 200],
  ["HTTP-003 asterisk-form para OPTIONS", "OPTIONS * HTTP/1.1\r\nHost: x\r\n\r\n", 200],
  ["HTTP-003 asterisk-form fuera de OPTIONS", "GET * HTTP/1.1\r\nHost: x\r\n\r\n", 400],
  ["HTTP-004 línea de petición sin versión", "GET /eco\r\nHost: x\r\n\r\n", 400],
  ["HTTP-005 versión que no existe", "GET /eco HTTP/9.9\r\nHost: x\r\n\r\n", 505],
  ["HTTP-006 método desconocido", "INVENTADO /eco HTTP/1.1\r\nHost: x\r\n\r\n", 501],
  ["HTTP-007 método en minúsculas", "get /eco HTTP/1.1\r\nHost: x\r\n\r\n", 501],
  ["HTTP-008 espacio antes de los dos puntos", "GET /eco HTTP/1.1\r\nHost : x\r\n\r\n", 400],
  ["HTTP-009 cabecera plegada", "GET /eco HTTP/1.1\r\nHost: x\r\nX-A: uno\r\n dos\r\n\r\n", 400],
  ["HTTP-010 nombre fuera del token", "GET /eco HTTP/1.1\r\nHost: x\r\nX@raro: v\r\n\r\n", 400],
  ["HTTP-011 byte nulo en un valor", "GET /eco HTTP/1.1\r\nHost: x\r\nX-A: a\0b\r\n\r\n", 400],
  ["HTTP-013 HTTP/1.1 sin Host", "GET /eco HTTP/1.1\r\n\r\n", 400],
  ["HTTP-014 Host duplicado", "GET /eco HTTP/1.1\r\nHost: a\r\nHost: b\r\n\r\n", 400],
  ["HTTP-015 HTTP/1.0 sin Host", "GET /eco HTTP/1.0\r\n\r\n", 200],
  ["HTTP-016 Content-Length y Transfer-Encoding juntos", "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 1\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n", 400],
  ["HTTP-017 dos Content-Length distintos", "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 1\r\nContent-Length: 2\r\n\r\na", 400],
  ["HTTP-017 dos Content-Length iguales", "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 1\r\nContent-Length: 1\r\n\r\na", 200],
  ["HTTP-018 Content-Length negativo", "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: -1\r\n\r\n", 400],
  ["HTTP-019 Content-Length que no es número", "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: ocho\r\n\r\n", 400],
  ["HTTP-020 chunked que no es la última", "POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked, gzip\r\n\r\n0\r\n\r\n", 400],
  ["HTTP-020 chunked repetido", "POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked, chunked\r\n\r\n0\r\n\r\n", 400],
  ["HTTP-021 tamaño de trozo no hexadecimal", "POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\nzz\r\n", 400],
  ["HTTP-023 línea de petición desmedida", `GET /${"a".repeat(20_000)} HTTP/1.1\r\nHost: x\r\n\r\n`, 431],
  ["una línea que acaba solo en LF", "GET /eco HTTP/1.1\nHost: x\r\n\r\n", 400],
  ["un cuerpo más corto de lo anunciado", "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 5\r\nConnection: close\r\n\r\nab", 400],
]

for (const [nombre, crudo, esperado] of VECTORES) {
  test(`${nombre} responde ${esperado}`, async () => {
    const socket = await conectar(puerto)
    socket.write(Buffer.from(crudo, "latin1"))
    if (crudo.includes("Content-Length: 5")) socket.end()
    const respuesta = await leerRespuesta(socket)
    socket.destroy()
    assert.equal(respuesta.estado, esperado)
  })
}

test("HTTP-002 absolute-form deja el camino y la consulta", async () => {
  const { cuerpo } = await pedir(puerto, "GET http://x/destino?a=1 HTTP/1.1\r\nHost: x\r\n\r\n")
  assert.equal(cuerpo.toString(), "/destino|a=1")
})

test("HTTP-012 el espacio alrededor del valor no forma parte de él", async () => {
  const { estado, cuerpo } = await pedir(puerto, "GET /host HTTP/1.1\r\nHost: \t  x   \r\n\r\n")
  assert.equal(estado, 200)
  assert.equal(cuerpo.toString(), "x")
})

test("HTTP-022 un cuerpo por trozos bien formado llega entero", async () => {
  const crudo = "POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n5;ext=1\r\nhola \r\n3\r\nqué\r\n0\r\nX-Fin: si\r\n\r\n"
  const { estado, cuerpo } = await pedir(puerto, crudo)
  assert.equal(estado, 200)
  assert.equal(cuerpo.toString("latin1"), "hola qué")
})

test("una cabecera desmedida, demasiadas cabeceras o más de 64 KiB de cabeceras reciben 431", async () => {
  assert.equal(await estado(`GET /eco HTTP/1.1\r\nHost: x\r\nX-A: ${"b".repeat(9000)}\r\n\r\n`), 431)
  assert.equal(await estado(`GET /eco HTTP/1.1\r\nHost: x\r\n${"X-A: b\r\n".repeat(101)}\r\n`), 431)
  assert.equal(await estado(`GET /eco HTTP/1.1\r\nHost: x\r\n${`X-A: ${"b".repeat(8000)}\r\n`.repeat(9)}\r\n`), 431)
  assert.equal(await estado(`GET /eco HTTP/1.1\r\nHost: x\r\n${`X-A: ${"b".repeat(8000)}\r\n`.repeat(7)}\r\n`), 200)
})

test("HTTP-024 una conexión ociosa se cierra al pasar la inactividad, no antes", async () => {
  await conServidor((s) => s.get("/", () => "ok"), async (p) => {
    const socket = await conectar(p)
    socket.write("GET / HTTP/1.1\r\nHost: x\r\n\r\n")
    assert.equal((await leerRespuesta(socket)).estado, 200)
    await new Promise((listo) => setTimeout(listo, 150))
    socket.write("GET / HTTP/1.1\r\nHost: x\r\n\r\n")
    assert.equal((await leerRespuesta(socket)).estado, 200)
    const empezo = performance.now()
    assert.ok(await cerrada(socket, 2000), "la conexión sigue abierta")
    assert.ok(performance.now() - empezo >= 0.75 * 300)
  }, { espera: 150, inactividad: 300 })
})

test("HTTP-024 una cabecera que no termina recibe 408", async () => {
  await conServidor((s) => s.get("/", () => "ok"), async (p) => {
    const socket = await conectar(p)
    socket.write("GET / HTTP/1.1\r\nHost: x\r\n")
    assert.equal((await leerRespuesta(socket)).estado, 408)
    socket.destroy()
  }, { espera: 100, plazoCabecera: 200 })
})

test("HTTP-025 un plazo, un tope o un cupo de 0 o negativo no deja construir el servidor", () => {
  for (const nombre of ["espera", "plazoCabecera", "plazoCuerpo", "inactividad", "limiteCuerpo", "maximoConexiones"]) {
    for (const malo of [0, -1, Number.NaN, Number.POSITIVE_INFINITY]) {
      assert.throws(() => servidor({ [nombre]: malo }), RangeError, `${nombre} = ${malo}`)
    }
  }
})

test("HTTP-026 un Content-Length mayor que el tope recibe 413 sin esperar al cuerpo", async () => {
  let corrio = false
  const anotar = () => {
    corrio = true
  }
  await conServidor((s) => s.post("/eco", anotar), async (p) => {
    assert.equal(await pedir(p, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 1025\r\n\r\n").then((r) => r.estado), 413)
    const trozos = `POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n400\r\n${"a".repeat(1024)}\r\n1\r\na\r\n0\r\n\r\n`
    assert.equal(await pedir(p, trozos).then((r) => r.estado), 413)
    assert.equal(await pedir(p, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 1024\r\n\r\n" + "a".repeat(1024)).then((r) => r.estado), 204)
  }, { limiteCuerpo: 1024 })
  assert.equal(corrio, true)
})

test("HTTP-026 el tope por defecto es 10 MiB", async () => {
  assert.equal(await estado(`POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: ${10 * 1024 * 1024 + 1}\r\n\r\n`), 413)
})

test("varias peticiones por la misma conexión se responden en orden", async () => {
  const socket = await conectar(puerto)
  socket.write("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 3\r\n\r\nunoPOST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 3\r\nConnection: close\r\n\r\ndos")
  let todo = ""
  for await (const trozo of socket) todo += trozo.toString()
  assert.match(todo, /^HTTP\/1\.1 200 [^]*\r\n\r\nunoHTTP\/1\.1 200 [^]*Connection: close\r\n\r\ndos$/)
})

test("HTTP/1.0 cierra salvo que pida keep-alive", async () => {
  const cierra = await pedir(puerto, "GET /eco HTTP/1.0\r\n\r\n")
  assert.match(cierra.cabeza, /Connection: close/)
  const sigue = await pedir(puerto, "GET /eco HTTP/1.0\r\nConnection: keep-alive\r\n\r\n")
  assert.match(sigue.cabeza, /Connection: keep-alive/)
})

test("Expect: 100-continue recibe 100 antes del cuerpo, y otro Expect 417", async () => {
  const socket = await conectar(puerto)
  socket.write("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 4\r\nExpect: 100-continue\r\n\r\n")
  const primera = await new Promise<string>((listo) => socket.once("data", (d) => listo(d.toString())))
  assert.match(primera, /^HTTP\/1\.1 100 Continue\r\n\r\n$/)
  socket.write("hola")
  const respuesta = await leerRespuesta(socket)
  socket.destroy()
  assert.equal(respuesta.cuerpo.toString(), "hola")
  assert.equal(await estado("GET /eco HTTP/1.1\r\nHost: x\r\nExpect: otra-cosa\r\n\r\n"), 417)
})

test("un cliente que corta a mitad de una respuesta grande no tumba el servidor", async () => {
  for (let i = 0; i < 3; i++) {
    const socket = await conectar(puerto)
    socket.write("GET /grande HTTP/1.1\r\nHost: x\r\n\r\n")
    await new Promise((listo) => socket.once("data", listo))
    socket.destroy()
  }
  const { estado: visto, cuerpo } = await pedir(puerto, "GET /grande HTTP/1.1\r\nHost: x\r\n\r\n")
  assert.equal(visto, 200)
  assert.equal(cuerpo.length, 4 << 20)
})

test("pasado el cupo de conexiones se responde 503", async () => {
  await conServidor((s) => s.get("/", () => "ok"), async (p) => {
    const primera = await conectar(p)
    await new Promise((listo) => setTimeout(listo, 50))
    assert.equal((await pedir(p, "GET / HTTP/1.1\r\nHost: x\r\n\r\n")).estado, 503)
    primera.destroy()
  }, { maximoConexiones: 1 })
})

test("un puerto ocupado da un error que lo dice y deja el proceso en fallo", async () => {
  const otro = servidor()
  otro.avisar = () => {}
  await assert.rejects(otro.escuchar(puerto), /el puerto está ocupado/)
  assert.equal(process.exitCode, 1)
  process.exitCode = 0
  await otro.cerrar()
})
