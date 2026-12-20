import assert from "node:assert/strict"
import { spawn } from "node:child_process"
import { once } from "node:events"
import type { Socket } from "node:net"
import { PassThrough } from "node:stream"
import { test } from "node:test"
import { Peticion, Respuesta, json, redirigir, servidor, texto } from "../cero/indice.ts"
import { serializar } from "../cero/respuesta.ts"
import { Acumulado, Lector } from "../cero/lector.ts"
import { leerCuerpo } from "../cero/peticion.ts"
import { cerrada, conServidor, conectar, leerRespuesta, pedir } from "./ayuda.ts"

const AQUI = import.meta.dirname

const cabeza = (r: Respuesta) => Buffer.concat(serializar(r)).toString("latin1").split("\r\n\r\n")[0]!

test("HTTP-033 una cabecera cuyo valor lleva U+010D U+010A no inyecta otra cabecera", async () => {
  await conServidor((s) => s.get("/h", (p) => new Respuesta(200).con("X-Nombre", p.parametro("n") ?? "")), async (p) => {
    const r = await pedir(p, "GET /h?n=%C4%8D%C4%8ASet-Cookie:%20pwn=1 HTTP/1.1\r\nHost: x\r\n\r\n")
    assert.equal(r.estado, 500)
    assert.doesNotMatch(r.cabeza, /Set-Cookie/i)
  })
})

test("un nombre de cabecera que no es token o un valor con control se rechazan", () => {
  for (const [nombre, valor] of [["X Y", "a"], ["", "a"], ["X:Y", "a"], ["X-A", "a\x01b"], ["X-A", "a\x7fb"], ["X-A", "Ā"]] as const) {
    assert.throws(() => serializar(new Respuesta(200).con(nombre, valor)), Error, `${JSON.stringify(nombre)}: ${JSON.stringify(valor)}`)
  }
  assert.match(cabeza(new Respuesta(200).con("X-A", "a\tb é")), /X-A: a\tb é/)
})

test("redirigir codifica lo que no es ASCII visible y no inyecta cabeceras", () => {
  const r = redirigir("/a bčĊSet-Cookie: x=1/ñ")
  assert.equal(r.cabeceras[0]![1], "/a%20b%C4%8D%C4%8ASet-Cookie:%20x=1/%C3%B1")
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
  const respuesta = texto("hola")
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
  assert.throws(() => servidor({ plazoAccion: 0 }), RangeError)
})

test("escuchar() sin await en un puerto ocupado sale con 1 y lo dice", async () => {
  await conServidor((s) => s, async (p) => {
    const codigo = `import { servidor } from "${AQUI}/../cero/indice.ts"\nservidor().escuchar(${p})\n`
    const proceso = spawn(process.execPath, ["--input-type=module", "-e", codigo], { stdio: ["ignore", "ignore", "pipe"] })
    let salida = ""
    proceso.stderr!.on("data", (d) => (salida += d))
    const [sale] = await once(proceso, "exit")
    assert.equal(sale, 1)
    assert.match(salida, /el puerto está ocupado/)
  })
})

test("una promesa rechazada que nadie espera no tumba el proceso", async () => {
  const proceso = spawn(process.execPath, ["conforme.ts", "0"], { cwd: `${AQUI}/..`, stdio: ["ignore", "ignore", "pipe"] })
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

const crudo = (r: Respuesta) => Buffer.concat(serializar(r)).toString("latin1")

test("json() escribe cualquier valor de primer nivel tal cual, también una cadena o null", () => {
  for (const [valor, esperado] of [["hola", '"hola"'], [null, "null"], [3, "3"], [[1], "[1]"]] as const) {
    const r = json(valor, 201)
    assert.equal(r.estado, 201)
    assert.equal(r.cuerpo.toString(), esperado)
    assert.match(crudo(r), /Content-Type: application\/json/)
  }
  assert.throws(() => json(undefined), TypeError)
})

test("con() reemplaza Content-Type y Date en vez de repetirlos", () => {
  const r = texto("a").con("content-type", "text/html").con("Date", "ayer").con("Date", "hoy")
  const cabeza = crudo(r)
  assert.equal(cabeza.match(/content-type/gi)?.length, 1)
  assert.match(cabeza, /content-type: text\/html/)
  assert.equal(cabeza.match(/^Date:/gim)?.length, 1)
  assert.match(cabeza, /Date: hoy/)
  assert.equal(new Respuesta(200).con("X-A", "1").con("X-A", "2").cabeceras.length, 2)
})

test("un estado final por debajo de 200 o cabeceras que no son pares de cadenas dan 500", async () => {
  for (const estado of [100, 101, 199]) assert.throws(() => serializar(new Respuesta(estado)), Error, String(estado))
  for (const malas of [[["X-A"]], [["X-A", 1]], "X-A: 1", [["X-A", "1", "2"]]]) {
    assert.throws(() => serializar(new Respuesta(200, malas as never)), /pares/, JSON.stringify(malas))
  }
  await conServidor((s) => s.get("/a", () => new Respuesta(101)).get("/b", () => new Respuesta(200, [["X", 2]] as never)), async (p) => {
    assert.equal((await pedir(p, "GET /a HTTP/1.1\r\nHost: x\r\n\r\n")).estado, 500)
    assert.equal((await pedir(p, "GET /b HTTP/1.1\r\nHost: x\r\n\r\n")).estado, 500)
  })
})

test("HTTP-029 HTTP/1.0 con Transfer-Encoding se cierra después de responder, aunque pida keep-alive", async () => {
  await conServidor((s) => s.post("/eco", (p) => p.cuerpo), async (p) => {
    const socket = await conectar(p)
    socket.write("POST /eco HTTP/1.0\r\nConnection: keep-alive\r\nTransfer-Encoding: chunked\r\n\r\n1\r\na\r\n0\r\n\r\n")
    const r = await leerRespuesta(socket)
    assert.equal(r.estado, 200)
    assert.match(r.cabeza, /Connection: close/)
    assert.ok(await cerrada(socket, 2000))
  })
})

test("HTTP-011 un trailer con un octeto nulo o mal formado recibe 400", async () => {
  await conServidor((s) => s.post("/eco", (p) => p.cuerpo), async (p) => {
    for (const trailer of ["X-A: a\0b", "X A: b", " plegado"]) {
      const r = await pedir(p, `POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n1\r\na\r\n0\r\n${trailer}\r\n\r\n`)
      assert.equal(r.estado, 400, JSON.stringify(trailer))
    }
    const bien = await pedir(p, "POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n1\r\na\r\n0\r\nX-A: b\r\n\r\n")
    assert.equal(bien.cuerpo.toString(), "a")
  })
})

test("HTTP-013 un Host con espacios recibe 400", async () => {
  await conServidor((s) => s.get("/", () => "ok"), async (p) => {
    assert.equal((await pedir(p, "GET / HTTP/1.1\r\nHost: a b\r\n\r\n")).estado, 400)
    assert.equal((await pedir(p, "GET / HTTP/1.1\r\nHost: a:80\r\n\r\n")).estado, 200)
  })
})

test("HTTP-002 absolute-form sin camino conserva la consulta", async () => {
  await conServidor((s) => s.get("/", (p) => `${p.camino}|${p.consulta}`), async (p) => {
    assert.equal((await pedir(p, "GET http://x?a=1 HTTP/1.1\r\nHost: x\r\n\r\n")).cuerpo.toString(), "/|a=1")
    assert.equal((await pedir(p, "GET http://x HTTP/1.1\r\nHost: x\r\n\r\n")).cuerpo.toString(), "/|")
  })
})

test("un fallo de la aplicación se anota con el verbo, el patrón y la clase, sin su mensaje", async () => {
  const anotado: string[] = []
  const s = servidor().get("/f/{x}", () => {
    throw new TypeError("SECRETO-9")
  })
  s.avisar = (mensaje) => anotado.push(mensaje)
  const r = await s.responder(new Peticion("GET", "/f/ana", [["Host", "x"]]))
  assert.equal(r.estado, 500)
  assert.deepEqual(anotado, ["cero: GET /f/{x} falló: TypeError"])
  assert.doesNotMatch(r.cuerpo.toString(), /SECRETO/)
})

async function descargar(puerto: number, pausa: number) {
  const socket = await conectar(puerto)
  let recibidos = 0
  let enSeco = false
  socket.on("error", (fallo: NodeJS.ErrnoException) => {
    enSeco = fallo.code === "ECONNRESET"
  })
  socket.on("data", (trozo) => {
    recibidos += trozo.length
    if (!pausa) return
    socket.pause()
    setTimeout(() => socket.resume(), pausa)
  })
  socket.write("GET /descarga HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
  await new Promise((listo) => socket.once("close", listo))
  return { recibidos, enSeco }
}

test("HTTP-030 quien lee despacio no sostiene la respuesta, y quien lee al ritmo la recibe entera", async () => {
  const total = 16 << 20
  await conServidor((s) => s.get("/descarga", () => Buffer.alloc(total)), async (p) => {
    const lento = await descargar(p, 60)
    assert.ok(lento.recibidos < total && lento.enSeco)
    const normal = await descargar(p, 0)
    assert.ok(normal.recibidos > total && !normal.enSeco)
  }, { espera: 500 })
})

test("HTTP-028 close entre los elementos de Connection cierra, en cualquier posición, caja o línea, también en HTTP/1.0", async () => {
  await conServidor((s) => s.get("/", () => "ok"), async (p) => {
    for (const version of ["1.0", "1.1"]) {
      for (const conexion of ["close, keep-alive", "keep-alive, close", "keep-alive ,\tCLOSE", "keep-alive\r\nConnection: Close"]) {
        const socket = await conectar(p)
        socket.write(`GET / HTTP/${version}\r\nHost: x\r\nConnection: ${conexion}\r\n\r\n`)
        const r = await leerRespuesta(socket)
        assert.match(r.cabeza, /Connection: close/, `${version} ${JSON.stringify(conexion)}`)
        assert.ok(await cerrada(socket, 2000))
      }
    }
  })
})

test("HTTP-030 con Connection: close la última porción llega aunque el cliente tarde más de un segundo en leer", async () => {
  const todo = Buffer.alloc(4 << 20, "a")
  await conServidor((s) => s.get("/{n}", (p) => todo.subarray(0, Number(p.variable("n")))), async (p) => {
    const tamanos = Array.from({ length: 64 }, (_, i) => (i + 1) * 64 * 1024 - 1)
    const faltan = await Promise.all(tamanos.map(async (n) => {
      const socket = await conectar(p)
      socket.write(`GET /${n} HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n`)
      await new Promise((listo) => setTimeout(listo, 2000))
      return n - (await leerRespuesta(socket)).cuerpo.length
    }))
    assert.deepEqual(faltan.filter((n) => n), [])
  }, { espera: 10_000 })
})

test("RUT-038 un camino con barras de más no esquiva un guardia", async () => {
  const guardia = (p: Peticion) => (p.camino.startsWith("/admin") ? texto("prohibido", 403) : "hola")
  await conServidor((s) => s.get("/*", guardia), async (p) => {
    for (const [linea, estado] of [
      ["GET /admin", 403], ["GET /admin/", 403], ["GET //admin", 400], ["GET /libre//admin", 400],
      ["GET admin", 400], ["GET http://x//admin", 400], ["GET /libre/", 200], ["GET /libre?a=//b", 200],
      ["OPTIONS *", 200],
    ] as const) {
      assert.equal((await pedir(p, `${linea} HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n`)).estado, estado, linea)
    }
  })
  assert.throws(() => new Peticion("GET", "//admin"), { estado: 400 })
})
