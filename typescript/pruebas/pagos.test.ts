import assert from "node:assert/strict"
import { createHmac } from "node:crypto"
import { test } from "node:test"
import { Memoria, TOPE_GUARDADA } from "../cero/pagos.ts"
import { Peticion } from "../cero/peticion.ts"
import { Rechazo, Respuesta, servidor } from "../cero/indice.ts"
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

test("PAG-011 el tope del aviso es 1 MiB", async () => {
  const { app } = conAviso()
  const grande = " ".repeat((1 << 20) + 1)
  assert.equal((await avisar(app, grande, firmar(grande))).estado, 413)
})

test("PAG-011 el tope vale por patrón y corta un Content-Length grande sin esperar el cuerpo", async () => {
  const app = servidor().aviso("/aviso/{proveedor}", SECRETO, () => "ok")
  const puerto = await arrancar(app)
  try {
    const socket = await conectar(puerto)
    socket.write(`POST /aviso/stripe HTTP/1.1\r\nHost: x\r\nContent-Length: ${(1 << 20) + 1}\r\n\r\n`)
    assert.equal((await leerRespuesta(socket, false, 2000)).estado, 413)
    socket.destroy()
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
    if (pedido.ciclo) {
      const ciclo: Record<string, unknown> = {}
      ciclo["a"] = ciclo
      return ciclo
    }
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
  assert.equal((await cobrar("{}", [clave('"' + "a".repeat(255) + '"')])).cabeceras.at(-1)?.[1], "true")
})

test("PAG-020 PAG-021 la misma clave repite; otro cuerpo es 422", async () => {
  const { cuenta, cobrar } = conCobro()
  const primera = await cobrar('{"m":1}', [clave("k")])
  const segunda = await cobrar('{"m":1}', [clave("k")])
  assert.deepEqual(segunda.cuerpo, primera.cuerpo)
  assert.deepEqual(segunda.cabeceras.at(-1), ["Idempotent-Replayed", "true"])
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

test("PAG-023 otra identidad es otra operación; las cookies se unen con punto y coma", async () => {
  const { cuenta, cobrar } = conCobro()
  await cobrar("{}", [clave("k"), ["Authorization", "Bearer a"]])
  await cobrar("{}", [clave("k"), ["Authorization", "Bearer b"]])
  await cobrar("{}", [clave("k"), ["Cookie", "p=1"], ["Cookie", "sesion=x"]])
  await cobrar("{}", [clave("k"), ["Cookie", "p=1"], ["Cookie", "sesion=y"]])
  assert.equal(cuenta.veces, 4)
})

test("PAG-024 un 5xx libera la clave y un 4xx de la acción la gasta", async () => {
  const { cuenta, cobrar } = conCobro()
  assert.equal((await cobrar('{"falla":true}', [clave("f")])).estado, 500)
  assert.equal((await cobrar('{"falla":true}', [clave("f")])).estado, 500)
  assert.equal((await cobrar('{"rechazo":true}', [clave("r")])).estado, 400)
  assert.deepEqual((await cobrar('{"rechazo":true}', [clave("r")])).cabeceras.at(-1), ["Idempotent-Replayed", "true"])
  assert.equal(cuenta.veces, 3)
})

test("PAG-025 PAG-026 PAG-027 el almacén vence, se puede cambiar y lleno responde 503", async () => {
  const lleno = new Memoria(1000, 1)
  const app = servidor().idempotente(lleno).post("/c", () => new Promise(() => {}))
  void app.responder(pedir("POST", "/c", [clave("a")]))
  const respuesta = await app.responder(pedir("POST", "/c", [clave("b")]))
  assert.equal(respuesta.estado, 503)
  assert.ok(respuesta.cabeceras.some(([n]) => n === "Retry-After"))
  const corta = new Memoria(1)
  corta.guardar("k", "h", new Respuesta(200))
  await new Promise((listo) => setTimeout(listo, 5))
  assert.equal(corta.reservar("k", "otra", Date.now() + 1000), undefined)
})

test("PAG-030 una respuesta de más de 1 MiB se entrega y no se guarda", async () => {
  const avisos: string[] = []
  const app = servidor().idempotente().post("/c", () => Buffer.alloc(TOPE_GUARDADA + 1))
  app.avisar = (mensaje) => avisos.push(mensaje)
  assert.equal((await app.responder(pedir("POST", "/c", [clave("k")]))).cuerpo.length, TOPE_GUARDADA + 1)
  assert.equal((await app.responder(pedir("POST", "/c", [clave("k")]))).estado, 409)
  assert.equal(avisos.length, 1)
})

test("PAG-031 si la respuesta no se puede formar, 500 y después 409", async () => {
  const { cuenta, cobrar } = conCobro()
  assert.equal((await cobrar('{"ciclo":true}', [clave("c")])).estado, 500)
  assert.equal((await cobrar('{"ciclo":true}', [clave("c")])).estado, 409)
  assert.equal(cuenta.veces, 1)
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
