import assert from "node:assert/strict"
import { test } from "node:test"
import { Patron, Router } from "../cero/indice.ts"

const nada = () => undefined

function resolver(router: Router, verbo: string, camino: string) {
  const r = router.resolver(verbo, camino)
  return r.tipo === "resuelta" ? r.patron : r.tipo === "no-permitida" ? `405 ${r.verbos.join(",")}` : "404"
}

test("RUT-001 un patrón casa el mismo número de segmentos, ni más ni menos", () => {
  const patron = new Patron("/a/{id}")
  assert.deepEqual(patron.casar("/a/7"), { id: "7" })
  assert.equal(patron.casar("/a"), null)
  assert.equal(patron.casar("/a/7/b"), null)
  assert.deepEqual(new Patron("/").casar("/"), {})
  assert.equal(new Patron("/").casar("/a"), null)
})

test("RUT-002 una variable captura su segmento y se pide por su nombre", () => {
  assert.deepEqual(new Patron("/usuarios/{id}").casar("/usuarios/ana"), { id: "ana" })
})

test("RUT-003 varias variables en un camino, cada una por su nombre", () => {
  assert.deepEqual(new Patron("/a/{x}/b/{y}").casar("/a/1/b/2"), { x: "1", y: "2" })
})

test("RUT-004 la barra final se normaliza", () => {
  const patron = new Patron("/a/{id}")
  assert.deepEqual(patron.casar("/a/7/"), patron.casar("/a/7"))
  assert.deepEqual(new Patron("/a/").casar("/a"), {})
})

test("RUT-005 un comodín final captura uno o varios segmentos", () => {
  const patron = new Patron("/archivos/*")
  assert.deepEqual(patron.casar("/archivos/a"), { "*": "a" })
  assert.deepEqual(patron.casar("/archivos/a/b/c"), { "*": "a/b/c" })
  assert.equal(patron.casar("/archivos"), null)
})

test("RUT-006 un comodín que no va al final se rechaza al construir", () => {
  assert.throws(() => new Patron("/a/*/b"), /comodín/)
  assert.throws(() => new Router().agregar("GET", "/*/x", nada), /comodín/)
})

test("RUT-007 una variable sin cerrar se rechaza al construir", () => {
  assert.throws(() => new Patron("/a/{id"), /variable mal formada/)
  assert.throws(() => new Patron("/a/{}"), /variable mal formada/)
  assert.throws(() => new Patron("/a/x}"), /variable mal formada/)
  assert.throws(() => new Patron("sin-barra"), /empezar por/)
})

test("RUT-008 el literal gana a la variable, en cualquier orden de registro", () => {
  const primero = new Router().agregar("GET", "/usuarios/{id}", nada).agregar("GET", "/usuarios/nuevo", nada)
  const despues = new Router().agregar("GET", "/usuarios/nuevo", nada).agregar("GET", "/usuarios/{id}", nada)
  for (const router of [primero, despues]) {
    assert.equal(resolver(router, "GET", "/usuarios/nuevo"), "/usuarios/nuevo")
    assert.equal(resolver(router, "GET", "/usuarios/7"), "/usuarios/{id}")
  }
  const comodin = new Router().agregar("GET", "/a/*", nada).agregar("GET", "/a/{x}", nada)
  assert.equal(resolver(comodin, "GET", "/a/1"), "/a/{x}")
  assert.equal(resolver(comodin, "GET", "/a/1/2"), "/a/*")
})

test("RUT-009 un camino sin ruta no es lo mismo que un verbo no admitido", () => {
  const router = new Router().agregar("GET", "/a", nada)
  assert.equal(resolver(router, "GET", "/b"), "404")
  assert.equal(resolver(router, "POST", "/a"), "405 GET,HEAD")
})

test("RUT-010 ante un 405 se enumeran los verbos admitidos del camino", () => {
  const router = new Router().agregar("POST", "/a", nada).agregar("DELETE", "/a/{x}", nada).agregar("PUT", "/a", nada)
  assert.equal(resolver(router, "GET", "/a"), "405 POST,PUT")
  assert.equal(resolver(router, "GET", "/a/1"), "405 DELETE")
})

test("RUT-011 HEAD se resuelve contra la ruta GET del mismo camino", () => {
  const router = new Router().agregar("GET", "/a", nada)
  assert.equal(resolver(router, "HEAD", "/a"), "/a")
  const propia = new Router().agregar("GET", "/a", nada).agregar("HEAD", "/b", nada)
  assert.equal(resolver(propia, "HEAD", "/b"), "/b")
})

test("una ruta duplicada se rechaza al registrarla", () => {
  assert.throws(() => new Router().agregar("GET", "/a/{x}", nada).agregar("GET", "/a/{y}/", nada), /duplicada/)
})
