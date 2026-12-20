import assert from "node:assert/strict"
import { test } from "node:test"
import { Limitador, Respuesta, servidor, type Servidor } from "../cero/indice.ts"
import { conCabeceras } from "../cero/limite.ts"
import { Peticion } from "../cero/peticion.ts"
import { conServidor, pedir } from "./ayuda.ts"

const cabecera = (r: Respuesta, nombre: string) =>
  r.cabeceras.find(([n]) => n.toLowerCase() === nombre.toLowerCase())?.[1]

function appConLimite(cupo: number, ventanaMs: number, contar: () => void): Servidor {
  return servidor()
    .limite(cupo, ventanaMs)
    .get("/", (p) => {
      contar()
      p.sesion().poner("visto", "1")
      return "ok"
    })
    .get("/otra/{x}", (p) => {
      contar()
      p.sesion().poner("visto", "1")
      return "ok"
    })
}

function pedirCliente(s: Servidor, verbo: string, destino: string, cliente: string): Promise<Respuesta> {
  const p = new Peticion(verbo, destino)
  p.cliente = cliente
  return s.responder(p)
}

function pedirBarras(s: Servidor, cliente: string): Promise<Respuesta> {
  const p = new Peticion("GET", "/")
  p.camino = "//"
  p.cliente = cliente
  return s.responder(p)
}

test("SEG-021 anuncia el límite y lo que queda", async () => {
  let atendidas = 0
  const s = appConLimite(3, 30_000, () => atendidas++)
  for (const queda of ["2", "1", "0"]) {
    const r = await pedirCliente(s, "GET", "/", "10.0.0.1")
    assert.equal(r.estado, 200)
    assert.equal(cabecera(r, "X-RateLimit-Limit"), "3")
    assert.equal(cabecera(r, "X-RateLimit-Remaining"), queda)
  }
  assert.equal(atendidas, 3)
})

test("SEG-020 al alcanzar el límite responde 429 con Retry-After", async () => {
  let atendidas = 0
  const s = appConLimite(3, 30_000, () => atendidas++)
  for (let i = 0; i < 3; i++) assert.equal((await pedirCliente(s, "GET", "/", "10.0.0.1")).estado, 200)
  const r = await pedirCliente(s, "GET", "/", "10.0.0.1")
  assert.equal(r.estado, 429)
  assert.equal(atendidas, 3)
  assert.equal(cabecera(r, "X-RateLimit-Remaining"), "0")
  assert.equal(cabecera(r, "Set-Cookie"), undefined)
  const espera = Number(cabecera(r, "Retry-After"))
  assert.ok(Number.isInteger(espera) && espera >= 1 && espera <= 30)
})

test("SEG-022 cambiar de ruta no da cupo nuevo", async () => {
  let atendidas = 0
  const s = appConLimite(3, 30_000, () => atendidas++)
  for (let i = 0; i < 3; i++) assert.equal((await pedirCliente(s, "GET", "/", "10.0.0.1")).estado, 200)
  for (const [verbo, destino] of [["GET", "/otra/1"], ["GET", "/otra/2"], ["GET", "/nada"], ["GET", "/OTRA"], ["OPTIONS", "*"]] as const) {
    const r = await pedirCliente(s, verbo, destino, "10.0.0.1")
    assert.equal(r.estado, 429, `${verbo} ${destino}`)
    assert.equal(cabecera(r, "Set-Cookie"), undefined)
  }
  assert.equal((await pedirBarras(s, "10.0.0.1")).estado, 429)
  assert.equal((await pedirCliente(s, "GET", "/", "10.0.0.2")).estado, 200)
})

test("SEG-022 otra conexión del mismo cliente no da cupo nuevo", async () => {
  let atendidas = 0
  await conServidor(
    () => appConLimite(3, 30_000, () => atendidas++),
    async (puerto) => {
      const estados: number[] = []
      for (let i = 0; i < 5; i++) {
        estados.push((await pedir(puerto, `GET /otra/${i} HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n`)).estado)
      }
      assert.deepEqual(estados, [200, 200, 200, 429, 429])
    },
  )
})

test("SEG-022 las claves no crecen con las rutas", async () => {
  let atendidas = 0
  const s = appConLimite(3, 30_000, () => atendidas++)
  for (let i = 0; i < 200; i++) await pedirCliente(s, "GET", `/otra/${i}`, "10.0.0.1")
  assert.equal(s.limitador!.claves(), 1)
})

test("los clientes vencidos se barren", () => {
  let reloj = 1000
  const l = new Limitador(3, 10_000, 1000, () => reloj)
  for (let i = 0; i < 100; i++) l.pedir(`10.0.${i}.1`)
  reloj += 11_000
  l.pedir("10.9.9.9")
  assert.equal(l.claves(), 1)
})

test("un bloque IPv6 es un solo cliente", async () => {
  let atendidas = 0
  const s = appConLimite(3, 30_000, () => atendidas++)
  for (let i = 1; i <= 3; i++) assert.equal((await pedirCliente(s, "GET", "/", `2001:db8:1:2::${i}`)).estado, 200)
  assert.equal((await pedirCliente(s, "GET", "/", "2001:db8:1:2:ffff:ffff:ffff:ffff")).estado, 429)
  assert.equal((await pedirCliente(s, "GET", "/", "2001:db8:1:3::1")).estado, 200)
})

test("IPv4 dentro de IPv6 es la misma dirección", async () => {
  let atendidas = 0
  const s = appConLimite(3, 30_000, () => atendidas++)
  for (let i = 0; i < 3; i++) await pedirCliente(s, "GET", "/", "10.0.0.1")
  assert.equal((await pedirCliente(s, "GET", "/", "::ffff:10.0.0.1")).estado, 429)
})

test("la tabla tiene tope y echa a la más vieja", () => {
  const l = new Limitador(1, 30_000, 3)
  for (let i = 0; i < 10; i++) l.pedir(`10.0.0.${i}`)
  assert.equal(l.claves(), 3)
  assert.equal(l.pedir("10.0.0.9").admitida, false)
  assert.equal(l.pedir("10.0.0.0").admitida, true)
})

test("pasada la ventana vuelve el cupo", async () => {
  let reloj = 1000
  let atendidas = 0
  const s = appConLimite(1, 10_000, () => atendidas++)
  s.limitador = new Limitador(1, 10_000, 1000, () => reloj)
  assert.equal((await pedirCliente(s, "GET", "/", "10.0.0.1")).estado, 200)
  assert.equal((await pedirCliente(s, "GET", "/", "10.0.0.1")).estado, 429)
  reloj += 11_000
  assert.equal((await pedirCliente(s, "GET", "/", "10.0.0.1")).estado, 200)
})

test("límite inválido lanza RangeError", () => {
  assert.throws(() => servidor().limite(0, 1000), RangeError)
  assert.throws(() => servidor().limite(-1, 1000), RangeError)
  assert.throws(() => servidor().limite(1, 0), RangeError)
  assert.throws(() => servidor().limite(1, -1000), RangeError)
})

test("no pisa cabeceras existentes ni muta la respuesta", () => {
  const original = new Respuesta(200, [["x-ratelimit-remaining", "propia"]])
  const r = conCabeceras(original, [["X-RateLimit-Limit", "5"], ["X-RateLimit-Remaining", "4"]])
  assert.equal(original.cabeceras.length, 1)
  assert.equal(cabecera(r, "X-RateLimit-Remaining"), "propia")
  assert.equal(cabecera(r, "X-RateLimit-Limit"), "5")
})

test("límite al azar contra un modelo", async () => {
  const semilla = 20261219
  let estadoAzar = semilla >>> 0
  const siguiente = () => {
    estadoAzar = (Math.imul(estadoAzar, 1664525) + 1013904223) >>> 0
    return estadoAzar
  }
  const ventana = 10_000
  const cupo = 3
  let reloj = 1000
  let atendidas = 0
  const s = appConLimite(cupo, ventana, () => atendidas++)
  s.limitador = new Limitador(cupo, ventana, 1000, () => reloj)

  const clientes = [
    "10.0.0.1", "::ffff:10.0.0.1", "10.0.0.2",
    "2001:db8:1:2::1", "2001:db8:1:2::ffff", "2001:db8:1:3::1",
    "no-es-ip",
  ]
  const grupo: Record<string, string> = {
    "10.0.0.1": "a",
    "::ffff:10.0.0.1": "a",
    "10.0.0.2": "b",
    "2001:db8:1:2::1": "c",
    "2001:db8:1:2::ffff": "c",
    "2001:db8:1:3::1": "d",
    "no-es-ip": "e",
  }
  const modelo = new Map<string, { usadas: number; desde: number }>()
  const caminos = ["/", "/otra/1", "/otra/2", "/nada", "OPTIONS *"]
  let aceptadas = 0

  for (let paso = 0; paso < 20_000; paso++) {
    if (siguiente() % 4 === 0) {
      reloj += siguiente() % (ventana / 2)
      continue
    }
    const cliente = clientes[siguiente() % clientes.length]!
    const camino = caminos[siguiente() % caminos.length]!
    const r = camino === "OPTIONS *"
      ? await pedirCliente(s, "OPTIONS", "*", cliente)
      : await pedirCliente(s, "GET", camino, cliente)

    const g = grupo[cliente]!
    let e = modelo.get(g)
    if (!e || reloj - e.desde > ventana) e = { usadas: 0, desde: reloj }
    e.usadas++
    modelo.set(g, e)

    let esperado = camino === "/nada" ? 404 : 200
    if (e.usadas > cupo) esperado = 429
    else if (esperado === 200 && camino !== "OPTIONS *") aceptadas++

    assert.equal(r.estado, esperado, `semilla=${semilla} paso=${paso} cliente=${cliente} camino=${camino}`)
    assert.equal(cabecera(r, "X-RateLimit-Remaining"), String(Math.max(cupo - e.usadas, 0)), `semilla=${semilla} paso=${paso} remaining`)
    if (e.usadas > cupo) {
      const espera = String(Math.max(Math.ceil((e.desde + ventana - reloj) / 1000), 1))
      assert.equal(cabecera(r, "Retry-After"), espera, `semilla=${semilla} paso=${paso} retry`)
    }
  }
  assert.equal(atendidas, aceptadas)
})
