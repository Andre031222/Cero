import assert from "node:assert/strict"
import { test } from "node:test"
import { servidor, validado, type Campo, type Servidor } from "../cero/indice.ts"
import { Peticion } from "../cero/peticion.ts"

function appValidacion(): Servidor {
  const esquema: Record<string, Campo> = {
    nombre: { tipo: "texto", requerido: true, minimo: 2, maximo: 20 },
    edad: { tipo: "entero", requerido: true, minimo: 0, maximo: 120 },
    correo: { tipo: "texto", requerido: false, patron: /^[^@]+@[^@]+\.[^@]+$/ },
  }
  return servidor().post("/usuarios", validado(esquema, (_, datos) => datos))
}

function enviar(s: Servidor, tipo: string, cuerpo: string) {
  return s.responder(new Peticion("POST", "/usuarios", [["Content-Type", tipo]], Buffer.from(cuerpo)))
}

test("SEG-027 cuerpo válido llega sin alterar", async () => {
  const r = await enviar(appValidacion(), "application/json; charset=utf-8", '{"nombre":"Ana","edad":30}')
  assert.equal(r.estado, 200)
  assert.deepEqual(JSON.parse(r.cuerpo.toString()), { nombre: "Ana", edad: 30 })
})

test("SEG-028 cuerpo inválido responde 422 con campos", async () => {
  const s = appValidacion()
  const r = await enviar(s, "application/json", '{"nombre":" ","edad":150,"extra":1,"correo":"malo"}')
  assert.equal(r.estado, 422)
  const salida = JSON.parse(r.cuerpo.toString()) as { campos: Record<string, string> }
  assert.equal(salida.campos["nombre"], "es obligatorio")
  assert.ok((salida.campos["edad"] ?? "").includes("120"))
  assert.equal(salida.campos["extra"], "no se admite")
  assert.equal(salida.campos["correo"], "no tiene el formato esperado")
  assert.equal((await enviar(s, "text/plain", "{}")).estado, 415)
  assert.equal((await enviar(s, "application/json", "[1,2,3]")).estado, 422)
  assert.equal((await enviar(s, "application/json", "{roto")).estado, 400)
})
