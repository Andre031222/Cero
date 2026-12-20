import assert from "node:assert/strict"
import { createHmac } from "node:crypto"
import { test } from "node:test"
import { Memoria, RETENCION, TOPE_GUARDADA } from "../cero/pagos.ts"
import { Peticion } from "../cero/peticion.ts"
import { Rechazo, Respuesta, redirigir, servidor, type Almacen } from "../cero/indice.ts"
import { arrancar, conectar, leerRespuesta } from "./ayuda.ts"

const SECRETO = "secreto-de-prueba-largo"
const firmar = (cuerpo: string, t = Math.floor(Date.now() / 1000), secreto = SECRETO) =>
  `t=${t},v1=${createHmac("sha256", secreto).update(`${t}.${cuerpo}`).digest("hex")}`
const pedir = (verbo: string, camino: string, cabeceras: [string, string][] = [], cuerpo = "") =>
  new Peticion(verbo, camino, cabeceras, Buffer.from(cuerpo))

function conAviso() {
  const cuenta = { veces: 0 }
  const app = servidor().idempotente().aviso("/aviso", SECRETO, (p) => {
    cuenta.veces++
    if (JSON.parse(p.cuerpo.toString()).falla) throw new Error("falla")
    return { ok: true }
  })
  return { app, cuenta }
}

const avisar = async (app: ReturnType<typeof servidor>, cuerpo: string, firma: string | string[]) => {
  const firmas = Array.isArray(firma) ? firma : [firma]
  try {
    return await app.responder(pedir("POST", "/aviso", firmas.map((f) => ["Firma", f]), cuerpo))
  } catch (fallo) {
    if (fallo instanceof Rechazo) return new Respuesta(fallo.estado)
    throw fallo
  }
}

test("PAG-001 PAG-002 PAG-003 un aviso firmado sobre el cuerpo crudo ejecuta la acción", async () => {
  const { app, cuenta } = conAviso()
  const cuerpo = '{ "b":1,\t"a":"\\u00f1" }'
  assert.equal((await avisar(app, cuerpo, firmar(cuerpo))).estado, 200)
  assert.equal(cuenta.veces, 1)
})

test("PAG-004 sin firma, ilegible o repetida: 400 sin ejecutar", async () => {
  const { app, cuenta } = conAviso()
  for (const firma of [[], ["basura"], ["t=1"], ["v1=00"], ["t=1a,v1=00"], ["t=+1,v1=00"], [firmar("{}"), firmar("{}")]]) {
    assert.equal((await avisar(app, "{}", firma)).estado, 400)
  }
  assert.equal(cuenta.veces, 0)
})

test("PAG-005 PAG-007 PAG-016 PAG-029 firma mala: 401 con WWW-Authenticate y sin pistas", async () => {
  const { app } = conAviso()
  const otra = await avisar(app, "{}", firmar("{}", undefined, "otro-secreto-de-prueba"))
  assert.equal(otra.estado, 401)
  assert.equal(otra.cabeceras.find(([n]) => n === "WWW-Authenticate")?.[1], "Firma")
  assert.ok(!otra.cuerpo.toString().includes(SECRETO))
  const vieja = await avisar(app, "{}", firmar("{}", Math.floor(Date.now() / 1000) - 600))
  assert.deepEqual(vieja.cuerpo, otra.cuerpo)
})

test("PAG-006 basta un v1 que coincida", async () => {
  const { app } = conAviso()
  assert.equal((await avisar(app, "{}", `v1=${"0".repeat(64)},${firmar("{}")}`)).estado, 200)
})

test("PAG-008 PAG-010 la tolerancia vale en los dos sentidos", async () => {
  const { app } = conAviso()
  const ahora = Math.floor(Date.now() / 1000)
  assert.equal((await avisar(app, "{}", firmar("{}", ahora + 600))).estado, 401)
  assert.equal((await avisar(app, "{}", firmar("{}", ahora + 240))).estado, 200)
})

test("PAG-009 el mismo aviso dos veces: la acción una vez; en curso, 409", async () => {
  let soltar = () => {}
  const app = servidor().aviso("/aviso", SECRETO, () => new Promise<string>((listo) => (soltar = () => listo("ok"))))
  const firma = firmar("{}")
  const primera = avisar(app, "{}", firma)
  assert.equal((await avisar(app, "{}", firma)).estado, 409)
  soltar()
  assert.equal((await primera).estado, 200)
  assert.equal((await avisar(app, "{}", firma)).estado, 200)
})

test("PAG-011 el tope vale por patrón y corta un Content-Length grande sin esperar el cuerpo", async () => {
  const app = servidor().aviso("/aviso/{proveedor}", SECRETO, () => "ok")
  const puerto = await arrancar(app)
  try {
    const socket = await conectar(puerto)
    socket.write(`POST /aviso/stripe HTTP/1.1\r\nHost: x\r\nContent-Length: ${(1 << 20) + 1}\r\n\r\n`)
    assert.equal((await leerRespuesta(socket, false, 2000)).estado, 413)
    socket.destroy()
    const otra = await conectar(puerto)
    otra.write(`GET /aviso/stripe HTTP/1.1\r\nHost: x\r\nContent-Length: ${(1 << 20) + 1}\r\n\r\n`)
    assert.notEqual((await leerRespuesta(otra, false, 300).catch(() => ({ estado: 0 }))).estado, 413)
    otra.destroy()
  } finally {
    await app.cerrar()
  }
})

test("PAG-012 PAG-013 no JSON es 400; si la acción falla, 500 y no queda visto", async () => {
  const { app, cuenta } = conAviso()
  assert.equal((await avisar(app, "no", firmar("no"))).estado, 400)
  const firma = firmar('{"falla":true}')
  assert.equal((await avisar(app, '{"falla":true}', firma)).estado, 500)
  assert.equal((await avisar(app, '{"falla":true}', firma)).estado, 500)
  assert.equal(cuenta.veces, 2)
})

test("PAG-014 PAG-028 el aviso no abre sesión", async () => {
  const { app } = conAviso()
  const respuesta = await avisar(app, "{}", firmar("{}"))
  assert.ok(!respuesta.cabeceras.some(([n]) => n.toLowerCase() === "set-cookie"))
})

test("PAG-015 un secreto corto o una cabecera que no es token no arrancan", () => {
  assert.throws(() => servidor().aviso("/a", "corto", () => "ok"), RangeError)
  assert.throws(() => servidor().aviso("/a", SECRETO, () => "ok", { cabecera: "Mal Nombre" }), RangeError)
})

function conCobro() {
  const cuenta = { veces: 0 }
  const app = servidor().idempotente().post("/cobro", (p) => {
    cuenta.veces++
    const pedido = JSON.parse(p.cuerpo.toString() || "{}")
    if (pedido.falla) throw new Error("falla")
    if (pedido.rechazo) throw new Rechazo(400, "no")
    if (pedido.estadoRaro) throw new Rechazo(700, "no")
    if (pedido.caida) return new Respuesta(503, [["Retry-After", "5"]])
    if (pedido.desvio) return redirigir("/recibo", 303)
    if (pedido.galleta) return new Respuesta(200, [["Set-Cookie", "s=1"]])
    return { cobro: cuenta.veces }
  }).get("/cobro", () => "ok")
  const cobrar = async (cuerpo = "{}", cabeceras: [string, string][] = []) => {
    try {
      return await app.responder(pedir("POST", "/cobro", cabeceras, cuerpo))
    } catch (fallo) {
      return new Respuesta(fallo instanceof Rechazo ? fallo.estado : 500)
    }
  }
  return { app, cuenta, cobrar }
}

const clave = (valor: string): [string, string] => ["Idempotency-Key", valor]

test("PAG-017 PAG-018 en GET la clave se ignora y sin clave corre cada vez", async () => {
  const { app, cuenta, cobrar } = conCobro()
  assert.equal((await app.responder(pedir("GET", "/cobro", [clave("")]))).estado, 200)
  await cobrar()
  await cobrar()
  assert.equal(cuenta.veces, 2)
})

test("PAG-019 claves inválidas o repetidas: 400; entre comillas es la misma", async () => {
  const { cobrar } = conCobro()
  for (const mala of ["", "a".repeat(256), "a b", "ñ", "a/b"]) assert.equal((await cobrar("{}", [clave(mala)])).estado, 400)
  assert.equal((await cobrar("{}", [clave("a"), clave("b")])).estado, 400)
  assert.equal((await cobrar("{}", [clave("a".repeat(255))])).estado, 200)
  assert.equal((await cobrar("{}", [clave('"' + "a".repeat(255) + '"')])).cabeceras.find(([n]) => n === "Idempotent-Replayed")?.[1], "true")
})

test("PAG-020 PAG-021 la misma clave repite; otro cuerpo es 422", async () => {
  const { cuenta, cobrar } = conCobro()
  const primera = await cobrar('{"m":1}', [clave("k")])
  const segunda = await cobrar('{"m":1}', [clave("k")])
  assert.deepEqual(segunda.cuerpo, primera.cuerpo)
  assert.deepEqual(segunda.cabeceras.find(([n]) => n === "Idempotent-Replayed"), ["Idempotent-Replayed", "true"])
  assert.equal((await cobrar('{"m":2}', [clave("k")])).estado, 422)
  assert.equal(cuenta.veces, 1)
})

test("PAG-022 en curso con la misma clave: 409 y la acción una vez", async () => {
  let soltar = () => {}
  let veces = 0
  const app = servidor().idempotente().post("/c", () => {
    veces++
    return new Promise<string>((listo) => (soltar = () => listo("ok")))
  })
  const primera = app.responder(pedir("POST", "/c", [clave("k")]))
  assert.equal((await app.responder(pedir("POST", "/c", [clave("k")]))).estado, 409)
  soltar()
  assert.equal((await primera).estado, 200)
  assert.equal(veces, 1)
})

test("PAG-023 otra Authorization es otra operación", async () => {
  const { cuenta, cobrar } = conCobro()
  await cobrar("{}", [clave("k"), ["Authorization", "Bearer a"]])
  await cobrar("{}", [clave("k"), ["Authorization", "Bearer b"]])
  await cobrar("{}", [clave("k")])
  assert.equal(cuenta.veces, 3)
})

test("PAG-024 lo que dio la acción se guarda y se repite, también un fallo, un 4xx y un 5xx devuelto", async () => {
  const { cuenta, cobrar } = conCobro()
  const casos = { falla: 500, rechazo: 400, caida: 503, estadoRaro: 500, desvio: 303 }
  for (const [caso, estado] of Object.entries(casos)) {
    const primera = await cobrar(`{"${caso}":true}`, [clave(caso)])
    const segunda = await cobrar(`{"${caso}":true}`, [clave(caso)])
    assert.equal(primera.estado, estado, caso)
    assert.equal(segunda.estado, estado, caso)
    assert.deepEqual(segunda.cuerpo, primera.cuerpo)
    assert.deepEqual(
      segunda.cabeceras.filter(([n]) => n !== "Idempotent-Replayed"),
      primera.cabeceras,
    )
    assert.deepEqual(segunda.cabeceras.find(([n]) => n === "Idempotent-Replayed"), ["Idempotent-Replayed", "true"])
  }
  assert.equal(cuenta.veces, 5)
})

test("PAG-025 PAG-026 PAG-027 el almacén vence, se puede cambiar y lleno responde 503", async () => {
  const lleno = new Memoria(1000, 1)
  assert.throws(() => new Memoria(0), RangeError)
  const app = servidor().idempotente(lleno).post("/c", () => new Promise(() => {}))
  void app.responder(pedir("POST", "/c", [clave("a")]))
  const respuesta = await app.responder(pedir("POST", "/c", [clave("b")]))
  assert.equal(respuesta.estado, 503)
  assert.ok(respuesta.cabeceras.some(([n]) => n === "Retry-After"))
  const corta = new Memoria(1)
  const reserva = corta.reservar("k", "h")
  assert.ok(reserva !== "lleno" && "ficha" in reserva)
  corta.guardar("k", reserva.ficha, "h", new Respuesta(200))
  await new Promise((listo) => setTimeout(listo, 5))
  const nueva = corta.reservar("k", "otra")
  assert.ok(nueva !== "lleno" && "ficha" in nueva)
  const justa = new Memoria(RETENCION, 10, TOPE_GUARDADA)
  assert.ok(justa.reservar("a", "h") !== "lleno")
  assert.equal(justa.reservar("b", "h"), "lleno")
})

test("PAG-030 una respuesta de más de 64 KiB, cabeceras incluidas, se entrega y no se guarda", async () => {
  const avisos: string[] = []
  assert.equal(TOPE_GUARDADA, 65536)
  const app = servidor().idempotente().post("/c", (p) => new Respuesta(200, [["A", "bcd"]], Buffer.alloc(Number(p.cuerpo))))
  app.avisar = (mensaje) => avisos.push(mensaje)
  for (const [largo, repetida] of [[65532, 200], [65533, 409]] as const) {
    const enviar = () => app.responder(pedir("POST", "/c", [clave(`k${largo}`)], String(largo)))
    assert.equal((await enviar()).cuerpo.length, largo)
    assert.equal((await enviar()).estado, repetida)
  }
  assert.equal(avisos.length, 1)
})

test("PAG-023 lo guardado no cambia si la aplicación reutiliza su búfer en otra petición", async () => {
  const bufer = Buffer.alloc(4)
  const app = servidor().idempotente().post("/c", (p) => {
    bufer.write(p.cuerpo.toString())
    return new Respuesta(200, [], bufer)
  })
  const enviar = (id: string) => app.responder(pedir("POST", "/c", [clave(id)], id))
  await enviar("ana1")
  await enviar("luis")
  assert.equal((await enviar("ana1")).cuerpo.toString(), "ana1")
})

test("PAG-031 una respuesta imposible de formar es un 500 que se guarda y se repite", async () => {
  const ciclo: Record<string, unknown> = {}
  ciclo["a"] = ciclo
  for (const valor of [ciclo, new Respuesta(700), new Respuesta(200, [["mal nombre", "x"]])]) {
    let veces = 0
    const avisos: string[] = []
    const app = servidor().idempotente().post("/c", () => {
      veces++
      return valor
    })
    app.avisar = (mensaje) => avisos.push(mensaje)
    const primera = await app.responder(pedir("POST", "/c", [clave("k")]))
    const segunda = await app.responder(pedir("POST", "/c", [clave("k")]))
    assert.deepEqual([primera.estado, segunda.estado, veces, avisos.length], [500, 500, 1, 1])
    assert.deepEqual(segunda.cuerpo, primera.cuerpo)
    assert.deepEqual(segunda.cabeceras.find(([n]) => n === "Idempotent-Replayed"), ["Idempotent-Replayed", "true"])
  }
})

test("PAG-013 un aviso con una respuesta imposible no queda visto", async () => {
  let veces = 0
  const app = servidor().aviso("/aviso", SECRETO, () => {
    veces++
    return new Respuesta(200, [["mal nombre", "x"]])
  })
  app.avisar = () => {}
  const firma = firmar("{}")
  for (let i = 0; i < 2; i++) assert.equal((await avisar(app, "{}", firma)).estado, 500)
  assert.equal(veces, 2)
})

test("PAG-032 un aviso no pasa por idempotente(), tampoco con variables", async () => {
  const app = servidor().idempotente().aviso("/aviso/{proveedor}", SECRETO, () => "ok")
  const mala = await app.responder(pedir("POST", "/aviso/x", [["Firma", firmar("{}", undefined, "otro-secreto-largo")], clave("k")], "{}"))
  assert.equal(mala.estado, 401)
  assert.equal((await app.responder(pedir("POST", "/aviso/x", [["Firma", firmar("{}")], clave("k")], "{}"))).estado, 200)
})

test("PAG-032 un aviso con la misma clave que un 401 previo pasa", async () => {
  const { app } = conAviso()
  const mala = await app.responder(pedir("POST", "/aviso", [["Firma", firmar("{}", undefined, "otro-secreto-largo")], clave("k")], "{}"))
  assert.equal(mala.estado, 401)
  assert.equal((await app.responder(pedir("POST", "/aviso", [["Firma", firmar("{}")], clave("k")], "{}"))).estado, 200)
})

test("PAG-033 Set-Cookie no se guarda ni se repite", async () => {
  const { cobrar } = conCobro()
  assert.ok((await cobrar('{"galleta":true}', [clave("g")])).cabeceras.some(([n]) => n === "Set-Cookie"))
  assert.ok(!(await cobrar('{"galleta":true}', [clave("g")])).cabeceras.some(([n]) => n === "Set-Cookie"))
})

const dormir = (ms: number) => new Promise((listo) => setTimeout(listo, ms))

test("PAG-026 la marca en curso no caduca mientras la acción corre, aunque pase el plazo", async () => {
  let veces = 0
  const app = servidor({ plazoAccion: 50 }).idempotente().post("/c", async () => {
    veces++
    await dormir(200)
    return "ok"
  })
  const primera = app.responder(pedir("POST", "/c", [clave("larga")]))
  await dormir(100)
  assert.equal((await app.responder(pedir("POST", "/c", [clave("larga")]))).estado, 409)
  await primera
  assert.equal(veces, 1)
})

test("PAG-026 guardar solo toca la reserva propia", () => {
  const memoria = new Memoria()
  const primera = memoria.reservar("k", "h")
  assert.ok(primera !== "lleno" && "ficha" in primera)
  memoria.guardar("k", "ajena", "h", new Respuesta(201))
  const ahora = memoria.reservar("k", "h")
  assert.ok(ahora !== "lleno" && "guardada" in ahora && ahora.guardada === "en curso")
})

test("PAG-026 un almacén asíncrono mantiene la acción única", async () => {
  const memoria = new Memoria()
  const lento: Almacen = {
    reservar: async (c, h) => memoria.reservar(c, h),
    guardar: async (c, f, h, r) => memoria.guardar(c, f, h, r),
  }
  let veces = 0
  const app = servidor().idempotente(lento).post("/c", async () => {
    veces++
    await dormir(50)
    return "ok"
  })
  const [a, b] = await Promise.all([1, 2].map(() => app.responder(pedir("POST", "/c", [clave("k")]))))
  assert.deepEqual([a!.estado, b!.estado].sort(), [200, 409])
  assert.equal((await app.responder(pedir("POST", "/c", [clave("k")]))).cabeceras.find(([n]) => n === "Idempotent-Replayed")?.[1], "true")
  assert.equal(veces, 1)
})

test("PAG-026 un almacén compartido renueva su arriendo mientras la acción corre", async () => {
  const memoria = new Memoria()
  let renovadas = 0
  const compartido: Almacen = {
    arriendo: 40,
    reservar: (c, h) => memoria.reservar(c, h),
    renovar: () => { renovadas++ },
    guardar: (c, f, h, r) => memoria.guardar(c, f, h, r),
  }
  const app = servidor().idempotente(compartido).post("/c", () => dormir(130).then(() => "ok"))
  await app.responder(pedir("POST", "/c", [clave("k")]))
  assert.ok(renovadas >= 4)
})

test("PAG-023 sin sesiones la identidad es Authorization: otras cookies no cambian la operación", async () => {
  const { cuenta, cobrar } = conCobro()
  await cobrar("{}", [clave("ck"), ["Authorization", "Bearer u"], ["Cookie", "_ga=1; s=a"]])
  await cobrar("{}", [clave("ck"), ["Authorization", "Bearer u"], ["Cookie", "s=a; _ga=2"]])
  await cobrar("{}", [clave("ck"), ["Authorization", "Bearer u"]])
  assert.equal(cuenta.veces, 1)
})

test("PAG-023 dos Authorization con clave: 400 sin ejecutar", async () => {
  const { cuenta, cobrar } = conCobro()
  assert.equal((await cobrar("{}", [clave("a2"), ["Authorization", "a"], ["Authorization", "b"]])).estado, 400)
  assert.equal(cuenta.veces, 0)
})

test("PAG-027 cuatro mil acciones en curso caben en el almacén por omisión", async () => {
  const app = servidor().idempotente().post("/c", () => dormir(20).then(() => "ok"))
  const estados = await Promise.all(Array.from({ length: 4000 }, (_, i) => app.responder(pedir("POST", "/c", [clave(`e${i}`)]))))
  assert.ok(estados.every((r) => r.estado === 200))
})

test("PAG-027 si el almacén falla antes de la acción, 503; después, la respuesta sale igual", async () => {
  const roto: Almacen = { reservar: () => { throw new Error("caído") }, guardar: () => {} }
  let veces = 0
  const antes = servidor().idempotente(roto).post("/c", () => ++veces)
  antes.avisar = () => {}
  assert.equal((await antes.responder(pedir("POST", "/c", [clave("k")]))).estado, 503)
  assert.equal(veces, 0)
  const memoria = new Memoria()
  const tarde: Almacen = { reservar: (c, h) => memoria.reservar(c, h), guardar: () => { throw new Error("caído") } }
  const avisos: string[] = []
  const despues = servidor().idempotente(tarde).post("/c", () => "ok")
  despues.avisar = (m) => avisos.push(m)
  assert.equal((await despues.responder(pedir("POST", "/c", [clave("k")]))).estado, 200)
  assert.equal(avisos.length, 1)
})

test("PAG-032 un PATCH en el patrón de un aviso pasa por idempotente()", async () => {
  let veces = 0
  const app = servidor().idempotente().aviso("/pagos", SECRETO, () => "ok").patch("/pagos", () => ++veces)
  await app.responder(pedir("PATCH", "/pagos", [clave("k")], "{}"))
  await app.responder(pedir("PATCH", "/pagos", [clave("k")], "{}"))
  assert.equal(veces, 1)
})
