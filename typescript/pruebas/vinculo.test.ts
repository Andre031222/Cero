import assert from "node:assert/strict"
import { test } from "node:test"
import { Respuesta, descarga, servidor, texto } from "../cero/indice.ts"
import { Peticion } from "../cero/peticion.ts"

const cabecera = (r: Respuesta, nombre: string) =>
  r.cabeceras.find(([n]) => n.toLowerCase() === nombre.toLowerCase())?.[1]

test("RUT-014 RUT-015 variables con tipo", async () => {
  const s = servidor()
    .get("/n/{id}", (p) => ({ id: p.variableEntero("id") }))
    .get("/p/{precio}", (p) => ({ precio: p.variableNumero("precio") }))
    .get("/b/{activo}", (p) => ({ activo: p.variableBool("activo") }))
  assert.equal((await s.responder(new Peticion("GET", "/n/42"))).estado, 200)
  assert.equal((await s.responder(new Peticion("GET", "/n/abc"))).estado, 400)
  assert.equal((await s.responder(new Peticion("GET", "/p/3.5"))).estado, 200)
  assert.equal((await s.responder(new Peticion("GET", "/p/mal"))).estado, 400)
  assert.equal((await s.responder(new Peticion("GET", "/b/true"))).estado, 200)
  assert.equal((await s.responder(new Peticion("GET", "/b/talvez"))).estado, 400)
})

test("RUT-016 parametro con defecto distingue ausente de vacío", async () => {
  const s = servidor().get("/buscar", (p) => `[${p.parametro("q", "todo")}]`)
  assert.equal((await s.responder(new Peticion("GET", "/buscar"))).cuerpo.toString(), "[todo]")
  assert.equal((await s.responder(new Peticion("GET", "/buscar?q="))).cuerpo.toString(), "[]")
  assert.equal((await s.responder(new Peticion("GET", "/buscar?q=cero"))).cuerpo.toString(), "[cero]")
})

test("RUT-018 cabecera ausente sin fallo", async () => {
  const s = servidor().get("/cab", (p) => `[${p.cabecera("x-opcional") ?? ""}]`)
  const r = await s.responder(new Peticion("GET", "/cab"))
  assert.equal(r.estado, 200)
  assert.equal(r.cuerpo.toString(), "[]")
})

test("RUT-022 descarga sanea el nombre", async () => {
  const s = servidor().get("/bajar", () => descarga(Buffer.from("hola"), "../../etc/passwd\r\nSet-Cookie: x=1", "text/plain"))
  const r = await s.responder(new Peticion("GET", "/bajar"))
  assert.equal(r.estado, 200)
  assert.equal(r.cuerpo.toString(), "hola")
  const disp = cabecera(r, "Content-Disposition") ?? ""
  assert.ok(disp.startsWith('attachment; filename="') && !disp.includes("\r") && !disp.includes("\n") && !disp.includes(".."))
})

test("RUT-027 manejador de error declarado", async () => {
  const s = servidor()
    .alFallar((_, fallo) => (fallo instanceof RangeError ? texto("bloqueado", 423) : texto("otro", 500)))
    .get("/dom", () => {
      throw new RangeError("secreto")
    })
  const r = await s.responder(new Peticion("GET", "/dom"))
  assert.equal(r.estado, 423)
  assert.equal(r.cuerpo.toString(), "bloqueado")
})

test("RUT-028 RUT-029 middleware en orden y en 404", async () => {
  const orden: string[] = []
  const s = servidor()
    .usar(async (_, sig) => {
      orden.push("1-antes")
      const r = (await sig()).con("X-Uno", "1")
      orden.push("1-despues")
      return r
    })
    .usar(async (_, sig) => {
      orden.push("2-antes")
      const r = (await sig()).con("X-Dos", "2")
      orden.push("2-despues")
      return r
    })
    .get("/ok", () => {
      orden.push("accion")
      return "ok"
    })
  await s.responder(new Peticion("GET", "/ok"))
  assert.equal(orden.join(","), "1-antes,2-antes,accion,2-despues,1-despues")
  const r404 = await s.responder(new Peticion("GET", "/no-existe"))
  assert.equal(r404.estado, 404)
  assert.equal(cabecera(r404, "X-Uno"), "1")
  assert.equal(cabecera(r404, "X-Dos"), "2")
})

test("RUT-030 RUT-031 porDefecto no altera 405", async () => {
  const s = servidor()
    .usar(async (_, sig) => (await sig()).con("X-Medio", "ok"))
    .get("/solo-get", () => "get")
    .porDefecto(() => texto("defecto", 200))
  const r = await s.responder(new Peticion("GET", "/cualquier-cosa"))
  assert.equal(r.estado, 200)
  assert.equal(r.cuerpo.toString(), "defecto")
  assert.equal(cabecera(r, "X-Medio"), "ok")
  assert.equal((await s.responder(new Peticion("POST", "/solo-get"))).estado, 405)
})
