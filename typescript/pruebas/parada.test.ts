import assert from "node:assert/strict"
import { spawn } from "node:child_process"
import { once } from "node:events"
import { test } from "node:test"
import { cerrada, conectar, leerRespuesta } from "./ayuda.ts"

const INDICE = `${import.meta.dirname}/../cero/indice.ts`

async function conProceso(ajustes: string, prueba: (puerto: number, parar: () => void, salida: Promise<unknown[]>) => Promise<void>) {
  const codigo = `import { servidor } from ${JSON.stringify(INDICE)}
    const s = servidor(${ajustes})
      .get("/", () => "ok")
      .get("/tarde", () => new Promise((listo) => setTimeout(() => listo("tarde"), 400)))
      .get("/ocupada", () => {
        const hasta = performance.now() + 500
        while (performance.now() < hasta);
        return "ocupada"
      })
      .get("/nunca", () => new Promise(() => {}))
      .post("/eco", (p) => p.cuerpo)
    setInterval(() => {}, 1000)
    console.log(await s.escuchar(0))`
  const proceso = spawn(process.execPath, ["--input-type=module", "-e", codigo], { stdio: ["ignore", "pipe", "inherit"] })
  try {
    const salida = once(proceso, "exit")
    const [puerto] = await once(proceso.stdout!, "data")
    await prueba(Number(puerto), () => proceso.kill("SIGTERM"), salida)
  } finally {
    proceso.kill("SIGKILL")
  }
}

const pausa = (ms: number) => new Promise((listo) => setTimeout(listo, ms))

test("HTTP-032 SIGTERM deja de aceptar, termina lo que leía y lo que atendía, y sale con 0", async () => {
  await conProceso("{}", async (puerto, parar, salida) => {
    const [ociosa, leyendo, cabecera, atendiendo] = await Promise.all([1, 2, 3, 4].map(() => conectar(puerto)))
    ociosa!.write("GET / HTTP/1.1\r\nHost: x\r\n\r\n")
    assert.equal((await leerRespuesta(ociosa!)).estado, 200)
    leyendo!.write("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 10\r\n\r\nhola,")
    cabecera!.write("GET / HT")
    atendiendo!.write("GET /tarde HTTP/1.1\r\nHost: x\r\n\r\n")
    await pausa(100)
    const antes = performance.now()
    parar()
    assert.ok(await cerrada(ociosa!, 1000))
    await assert.rejects(conectar(puerto), { code: "ECONNREFUSED" })
    leyendo!.write("adios")
    cabecera!.write("TP/1.1\r\nHost: x\r\n\r\n")
    const respuestas = await Promise.all([leyendo!, cabecera!, atendiendo!].map((s) => leerRespuesta(s)))
    assert.deepEqual(respuestas.map((r) => r.cuerpo.toString()), ["hola,adios", "ok", "tarde"])
    for (const r of respuestas) assert.match(r.cabeza, /Connection: close/)
    assert.deepEqual(await salida, [0, null])
    assert.ok(performance.now() - antes < 3000)
  })
})

test("HTTP-032 agotado el margen se corta lo que falte y se sale con 0", async () => {
  await conProceso("{ margenApagado: 300 }", async (puerto, parar, salida) => {
    const socket = await conectar(puerto)
    socket.write("GET /nunca HTTP/1.1\r\nHost: x\r\n\r\n")
    await pausa(100)
    const antes = performance.now()
    parar()
    assert.deepEqual(await salida, [0, null])
    const tardo = performance.now() - antes
    assert.ok(tardo >= 290 && tardo < 2000, `${tardo} ms`)
  })
})

test("HTTP-032 las conexiones que ya esperaban en la cola al llegar SIGTERM se atienden", async () => {
  await conProceso("{}", async (puerto, parar, salida) => {
    const ocupada = await conectar(puerto)
    ocupada.write("GET /ocupada HTTP/1.1\r\nHost: x\r\n\r\n")
    await pausa(100)
    const enCola = await Promise.all(Array.from({ length: 40 }, () => conectar(puerto)))
    const respuestas = enCola.map((socket) => {
      socket.write("GET / HTTP/1.1\r\nHost: x\r\n\r\n")
      return leerRespuesta(socket).then((r) => r.estado, (fallo: Error) => fallo.message)
    })
    parar()
    assert.deepEqual(await Promise.all(respuestas), enCola.map(() => 200))
    assert.deepEqual(await salida, [0, null])
  })
})
