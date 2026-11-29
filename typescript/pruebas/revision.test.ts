import assert from "node:assert/strict"
import { spawn } from "node:child_process"
import type { Socket } from "node:net"
import { PassThrough } from "node:stream"
import { test } from "node:test"
import { Respuesta, Servidor } from "../cero/indice.ts"
import { serializar } from "../cero/respuesta.ts"
import { Acumulado, Lector } from "../cero/lector.ts"
import { leerCuerpo } from "../cero/peticion.ts"
import { cerrada, conServidor, conectar, pedir } from "./ayuda.ts"

const AQUI = import.meta.dirname

const cabeza = (r: Respuesta) => Buffer.concat(serializar(r)).toString("latin1").split("\r\n\r\n")[0]

test("una cabecera cuyo valor lleva U+010D U+010A no inyecta otra cabecera", async () => {
  await conServidor((s) => s.get("/h", (p) => new Respuesta(200).con("X-Nombre", p.parametro("n") ?? "")), async (p) => {
    const r = await pedir(p, "GET /h?n=%C4%8D%C4%8ASet-Cookie:%20pwn=1 HTTP/1.1\r\nHost: x\r\n\r\n")
    assert.equal(r.estado, 500)
    assert.doesNotMatch(r.cabeza, /Set-Cookie/i)
  })
})

test("un nombre de cabecera que no es token o un valor con control se rechazan", () => {
  for (const [nombre, valor] of [["X Y", "a"], ["", "a"], ["X:Y", "a"], ["X-A", "a\x01b"], ["X-A", "a\x7fb"], ["X-A", "Ā"]]) {
    assert.throws(() => serializar(new Respuesta(200).con(nombre, valor)), Error, `${JSON.stringify(nombre)}: ${JSON.stringify(valor)}`)
  }
  assert.match(cabeza(new Respuesta(200).con("X-A", "a\tb é")), /X-A: a\tb é/)
})

test("redirigir codifica lo que no es ASCII visible y no inyecta cabeceras", () => {
  const r = Respuesta.redirigir("/a bčĊSet-Cookie: x=1/ñ")
  assert.equal(r.cabeceras[0][1], "/a%20b%C4%8D%C4%8ASet-Cookie:%20x=1/%C3%B1")
  assert.doesNotMatch(cabeza(r), /\r\nSet-Cookie/)
})

test("un estado fuera de 100–599 no se envía", () => {
  for (const estado of [99, 600, 1000, 200.5, Number.NaN]) {
    assert.throws(() => serializar(new Respuesta(estado)), Error, String(estado))
  }
})

test("un cuerpo de respuesta que no son octetos da 500 y no corta la conexión a ciegas", async () => {
  const rara = Object.assign(new Respuesta(200), { cuerpo: "texto" as unknown as Buffer })
  await conServidor((s) => s.get("/rara", () => rara), async (p) => {
    assert.equal((await pedir(p, "GET /rara HTTP/1.1\r\nHost: x\r\n\r\n")).estado, 500)
  })
})

test("un trozo cuyos datos no acaban en CRLF recibe 400", async () => {
  await conServidor((s) => s.post("/eco", (p) => p.cuerpo), async (p) => {
    for (const cola of ["1\r\naXY\r\n0\r\n\r\n", "1\r\na\n0\r\n\r\n", "1\r\naXY"]) {
      const r = await pedir(p, `POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n${cola}`)
      assert.equal(r.estado, 400, JSON.stringify(cola))
    }
  })
})

test("el cuerpo de la respuesta no se copia al serializar", () => {
  const respuesta = Respuesta.texto("hola")
  const partes = serializar(respuesta)
  assert.equal(partes.at(-1), respuesta.cuerpo)
  assert.deepEqual(serializar(respuesta, true).length, 1)
})

test("HTTP-026 trozos diminutos que pasan del doble del tope en el cable reciben 413", async () => {
  await conServidor((s) => s.post("/eco", (p) => p.cuerpo), async (p) => {
    const crudo = `POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n${"1\r\na\r\n".repeat(400)}0\r\n\r\n`
    assert.equal((await pedir(p, crudo)).estado, 413)
    const justo = `POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n${"40\r\n" + "a".repeat(64) + "\r\n"}${"1\r\na\r\n".repeat(100)}0\r\n\r\n`
    const r = await pedir(p, justo)
    assert.equal(r.estado, 200)
    assert.equal(r.cuerpo.length, 164)
  }, { limiteCuerpo: 1024 })
})

test("HTTP-026 un Content-Length o un trozo desmedidos reciben 413, no 400", async () => {
  await conServidor((s) => s.post("/eco", (p) => p.cuerpo), async (p) => {
    assert.equal((await pedir(p, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 99999999999999999\r\n\r\n")).estado, 413)
    assert.equal((await pedir(p, `POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: ${"9".repeat(400)}\r\n\r\n`)).estado, 413)
    const trozo = "POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n100000000\r\n"
    assert.equal((await pedir(p, trozo)).estado, 413)
    const ceros = await pedir(p, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 0003\r\n\r\nabc")
    assert.equal(ceros.cuerpo.toString(), "abc")
    const trozoCeros = await pedir(p, "POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n000000001\r\na\r\n0\r\n\r\n")
    assert.equal(trozoCeros.cuerpo.toString(), "a")
  })
})

test("HTTP-020 los elementos vacíos de Transfer-Encoding se ignoran", async () => {
  await conServidor((s) => s.post("/eco", (p) => p.cuerpo), async (p) => {
    const r = await pedir(p, "POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: , chunked ,\r\n\r\n1\r\na\r\n0\r\n\r\n")
    assert.equal(r.estado, 200)
    assert.equal(r.cuerpo.toString(), "a")
  })
})

test("una acción que no termina pierde la conexión al pasar su plazo y libera el cupo", async () => {
  await conServidor((s) => s.get("/nunca", () => new Promise(() => {})).get("/", () => "ok"), async (p) => {
    const socket = await conectar(p)
    socket.write("GET /nunca HTTP/1.1\r\nHost: x\r\n\r\n")
    const empezo = performance.now()
    assert.ok(await cerrada(socket, 2000), "la conexión sigue abierta")
    assert.ok(performance.now() - empezo >= 0.75 * 200)
    assert.equal((await pedir(p, "GET / HTTP/1.1\r\nHost: x\r\n\r\n")).estado, 200)
  }, { plazoAccion: 200, maximoConexiones: 1 })
  assert.throws(() => Servidor.vacio({ plazoAccion: 0 }), RangeError)
})

test("una promesa rechazada que nadie espera no tumba el proceso", async () => {
  const proceso = spawn(process.execPath, ["cero/conforme.ts", "0"], { cwd: `${AQUI}/..`, stdio: ["ignore", "ignore", "pipe"] })
  try {
    let salida = ""
    const puerto = await new Promise<number>((listo, mal) => {
      proceso.stderr!.on("data", (d) => {
        salida += d
        const visto = /escucha en 127\.0\.0\.1:([0-9]+)/.exec(salida)
        if (visto) listo(Number(visto[1]))
      })
      proceso.once("exit", () => mal(new Error(salida)))
    })
    assert.equal((await pedir(puerto, "GET /suelta HTTP/1.1\r\nHost: x\r\n\r\n")).estado, 200)
    await new Promise((listo) => setTimeout(listo, 100))
    assert.equal((await pedir(puerto, "GET / HTTP/1.1\r\nHost: x\r\n\r\n")).estado, 200)
    assert.match(salida, /promesa rechazada sin esperar/)
  } finally {
    proceso.kill()
  }
})

const DIEZ_MIB = 10 << 20

function lectorDe(): [Lector, PassThrough] {
  const tubo = new PassThrough()
  const lector = new Lector(tubo as unknown as Socket)
  lector.plazo(5000, 5000)
  return [lector, tubo]
}

const pausa = () => new Promise((listo) => setTimeout(listo, 20))

test("HTTP-027 un Content-Length de 10 MiB no reserva nada hasta que llegan los octetos", async () => {
  const [lector, tubo] = lectorDe()
  const cuerpo = new Acumulado(DIEZ_MIB)
  const lectura = lector.leerEn(cuerpo, DIEZ_MIB)
  tubo.write("x")
  await pausa()
  assert.ok(cuerpo.datos.length <= 4096, `reservó ${cuerpo.datos.length}`)
  tubo.write(Buffer.alloc(100_000, "y"))
  await pausa()
  assert.ok(cuerpo.datos.length <= 2 * cuerpo.total, `reservó ${cuerpo.datos.length} por ${cuerpo.total}`)
  tubo.end()
  await assert.rejects(lectura, /más corto/)
})

test("HTTP-027 un trozo de a00000 sin datos detrás no reserva su tamaño", async () => {
  const [lector, tubo] = lectorDe()
  const antes = process.memoryUsage().arrayBuffers
  const lectura = leerCuerpo(lector, "chunked", DIEZ_MIB)
  tubo.write(`${DIEZ_MIB.toString(16)}\r\nab`)
  await pausa()
  const crece = process.memoryUsage().arrayBuffers - antes
  assert.ok(crece < 1 << 20, `crece ${crece}`)
  tubo.end()
  await assert.rejects(lectura, /más corto/)
})

test("HTTP-027 los trozos de un octeto ocupan sus datos y no un búfer cada uno", async () => {
  const [lector, tubo] = lectorDe()
  const lectura = leerCuerpo(lector, "chunked", DIEZ_MIB)
  tubo.end("1\r\na\r\n".repeat(50_000) + "0\r\n\r\n")
  const cuerpo = await lectura
  assert.equal(cuerpo.length, 50_000)
  assert.ok(cuerpo.buffer.byteLength <= 2 * 50_000, `ocupa ${cuerpo.buffer.byteLength}`)
})

test("HTTP-027 el acumulado crece como mucho al doble de lo recibido y nunca pasa del tope", () => {
  const acumulado = new Acumulado(10_000)
  for (let i = 0; i < 9_999; i++) acumulado.agregar(Buffer.from("a"))
  assert.ok(acumulado.datos.length <= 10_000)
  assert.equal(acumulado.contenido().length, 9_999)
  acumulado.agregar(Buffer.from("b"))
  assert.throws(() => acumulado.agregar(Buffer.from("c")), /demasiado grande/)
})

test("HTTP-027 4 MiB legítimos, con Content-Length y en trozos de 64 KiB, vuelven enteros", async () => {
  await conServidor((s) => s.post("/eco", (p) => p.cuerpo), async (p) => {
    const datos = Buffer.alloc(4 << 20, "a")
    const declarado = await pedir(p, Buffer.concat([Buffer.from(`POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: ${datos.length}\r\n\r\n`), datos]))
    assert.ok(declarado.cuerpo.equals(datos))
    const trozo = Buffer.concat([Buffer.from("10000\r\n"), datos.subarray(0, 1 << 16), Buffer.from("\r\n")])
    const crudo = Buffer.concat([Buffer.from("POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n"), ...Array(64).fill(trozo), Buffer.from("0\r\n\r\n")])
    assert.ok((await pedir(p, crudo)).cuerpo.equals(datos))
  })
})
