import assert from "node:assert/strict"
import { test } from "node:test"
import { Respuesta, Sesiones, servidor, type Accion, type Servidor } from "../cero/indice.ts"
import { Peticion } from "../cero/peticion.ts"
import { identificador } from "../cero/sesion.ts"
import { conServidor, pedir } from "./ayuda.ts"

const puesta = (r: Respuesta) => r.cabeceras.filter(([n]) => n === "Set-Cookie").map(([, v]) => v).at(-1)

class Navegador {
  servidor: Servidor
  id: string | undefined
  token: string | undefined

  constructor(servidor: Servidor, id?: string) {
    this.servidor = servidor
    this.id = id
  }

  async pedir(verbo: string, destino: string): Promise<Respuesta> {
    const cabeceras: [string, string][] = []
    if (this.id !== undefined) cabeceras.push(["Cookie", `otra=1; cero_sid=${this.id}`])
    if (this.token !== undefined) cabeceras.push(["X-CSRF-Token", this.token])
    const r = await this.servidor.responder(new Peticion(verbo, destino, cabeceras))
    this.id = puesta(r)?.slice("cero_sid=".length).split(";")[0] ?? this.id
    return r
  }

  async leer(clave: string): Promise<string> {
    return (await this.pedir("GET", `/leer/${clave}`)).cuerpo.toString()
  }
}

const hace = (accion: (...datos: Parameters<Accion>) => void): Accion => (p) => {
  accion(p)
  return "ok"
}

function conSesiones() {
  const s = servidor()
    .get("/leer/{k}", (p) => p.sesion().leer(p.variable("k")!) ?? "")
    .post("/poner/{k}/{v}", hace((p) => p.sesion().poner(p.variable("k")!, p.variable("v")!)))
    .post("/quitar/{k}", hace((p) => p.sesion().quitar(p.variable("k")!)))
    .post("/rotar", hace((p) => p.sesion().rotar()))
    .post("/salir", hace((p) => p.sesion().invalidar()))
    .post("/falla/{v}", (p) => {
      p.sesion().poner("a", p.variable("v")!)
      p.sesion().rotar()
      throw new Error("después de escribir")
    })
  s.avisar = () => {}
  return s
}

test("SES-001 sin cookie no se recupera nada", async () => {
  const s = conSesiones()
  await new Navegador(s).pedir("POST", "/poner/a/1")
  for (const id of [undefined, "inventada", "a".repeat(64), "A".repeat(64)]) assert.equal(await new Navegador(s, id).leer("a"), "")
})

test("SES-002 SES-003 el identificador es largo, aleatorio y distinto", () => {
  const vistos = new Set(Array.from({ length: 10_000 }, identificador))
  assert.equal(vistos.size, 10_000)
  for (const id of vistos) assert.match(id, /^[0-9a-f]{64}$/)
})

test("SES-004 SES-006 una invalidada no se lee ni se escribe ni se rota", async () => {
  for (const uso of ["leer", "poner", "rotar"] as const) {
    const ana = new Navegador(conSesiones().post("/mal", hace((p) => {
      p.sesion().invalidar()
      p.sesion()[uso]("a", "2")
    })))
    await ana.pedir("POST", "/poner/a/1")
    assert.equal((await ana.pedir("POST", "/mal")).estado, 500, uso)
    assert.equal(await ana.leer("a"), "", "y ya no existe")
  }
})

test("SES-004 otra vista no resucita la invalidada", async () => {
  const s = conSesiones().post("/lenta", async (p) => {
    p.sesion().poner("a", "2")
    await new Navegador(s, ana.id).pedir("POST", "/salir")
    return "ok"
  })
  const ana = new Navegador(s)
  await ana.pedir("POST", "/poner/a/1")
  await ana.pedir("POST", "/lenta")
  assert.equal(await ana.leer("a"), "")
})

test("SES-005 rotar cambia el identificador y conserva los datos", async () => {
  const ana = new Navegador(conSesiones())
  await ana.pedir("POST", "/poner/a/1")
  const vieja = ana.id
  assert.ok(puesta(await ana.pedir("POST", "/rotar")))
  assert.notEqual(ana.id, vieja)
  const r = await ana.pedir("GET", "/leer/a")
  assert.equal(r.cuerpo.toString(), "1")
  assert.equal(puesta(r), undefined, "la cookie sale una vez")
  assert.equal(await new Navegador(ana.servidor, vieja).leer("a"), "", "el viejo ya no vale")
})

function lento(almacen: Sesiones): Sesiones {
  return new Proxy(almacen, {
    get: (real, nombre) => async (...datos: unknown[]) => {
      await new Promise((listo) => setImmediate(listo))
      return Reflect.get(real, nombre).apply(real, datos)
    },
  })
}

test("SES-007 SES-012 a la vez, en dos instancias y con un almacén asíncrono, nadie pisa a nadie", async () => {
  const almacen = lento(new Sesiones())
  const instancias = [conSesiones().sesiones(almacen), conSesiones().sesiones(almacen)]
  const ana = new Navegador(instancias[0]!)
  await ana.pedir("POST", "/poner/a/1")
  await Promise.all(Array.from({ length: 500 }, (_, i) => new Navegador(instancias[i % 2]!, ana.id).pedir("POST", `/poner/k${i}/${i}`)))
  ana.servidor = instancias[1]!
  for (let i = 0; i < 500; i++) assert.equal(await ana.leer(`k${i}`), `${i}`, "escritura perdida")
})

test("SES-008 SES-009 la cookie sale una vez y con sus banderas", async () => {
  const fija = new Respuesta(200, [["Set-Cookie", "tema=oscuro"]])
  const ana = new Navegador(conSesiones().post("/propia", (p) => {
    p.sesion().rotar()
    return fija
  }))
  assert.equal(puesta(await ana.pedir("GET", "/leer/a")), undefined, "leer no abre sesión")
  const galleta = puesta(await ana.pedir("POST", "/poner/a/1"))
  assert.equal(galleta, `cero_sid=${ana.id}; Path=/; HttpOnly; SameSite=Lax`)
  assert.equal(puesta(await ana.pedir("POST", "/poner/a/2")), undefined, "no se reemite")
  const segura = new Peticion("POST", "/poner/a/1")
  segura.segura = true
  assert.match(puesta(await ana.servidor.responder(segura))!, /; Secure$/)
  assert.equal((await ana.pedir("POST", "/propia")).cabeceras.filter(([n]) => n === "Set-Cookie").length, 2, "la cookie de la aplicación no se pierde")
  assert.equal(fija.cabeceras.length, 1, "ni se ensucia una respuesta compartida")
})

test("SES-010 la cookie viaja por el socket y vuelve", async () => {
  await conServidor((s) => s.get("/leer", (p) => p.sesion().leer("a") ?? "").post("/poner", hace((p) => p.sesion().poner("a", "1"))), async (puerto) => {
    const r = await pedir(puerto, "POST /poner HTTP/1.1\r\nHost: x\r\nContent-Length: 0\r\n\r\n")
    const galleta = /Set-Cookie: ([^;]+)/i.exec(r.cabeza)![1]
    assert.equal((await pedir(puerto, `GET /leer HTTP/1.1\r\nHost: x\r\nCookie: ${galleta}\r\n\r\n`)).cuerpo.toString(), "1")
  })
})

test("el almacén olvida lo inactivo y tiene tope", async () => {
  const a = new Sesiones({ inactividad: 60, maximo: 2 })
  a.crear("1", { a: "1" })
  a.crear("2", { a: "2" })
  a.abrir("1")
  a.crear("3", { a: "3" })
  assert.deepEqual([...a.filas.keys()], ["1", "3"], "sale la que lleva más sin usarse")
  await new Promise((listo) => setTimeout(listo, 90))
  a.crear("4", { a: "4" })
  assert.equal(a.filas.size, 1, "lo inactivo se suelta")
})

test("SES al azar contra un modelo", async () => {
  let semilla = 7
  const azar = (n: number) => (semilla = (semilla * 48271) % 2147483647) % n
  const s = conSesiones()
  const ellas = Array.from({ length: 5 }, () => ({ ella: new Navegador(s), suyo: new Map<string, string>() }))
  const viejas: string[] = []
  for (let paso = 0; paso < 50_000; paso++) {
    const { ella, suyo } = ellas[azar(5)]!
    const clave = "abcd"[azar(4)]!
    const antes = ella.id
    const que = azar(8)
    if (que < 2) {
      await ella.pedir("POST", `/poner/${clave}/${paso}`)
      suyo.set(clave, `${paso}`)
    } else if (que === 2) {
      await ella.pedir("POST", `/quitar/${clave}`)
      suyo.delete(clave)
    } else if (que === 3) await ella.pedir("POST", "/rotar")
    else if (que === 4) {
      assert.equal((await ella.pedir("POST", `/falla/${paso}`)).estado, 500)
      assert.equal(ella.id, antes, "un 5xx no cambia la cookie")
    } else if (que === 5 && antes && azar(10) === 0) {
      await ella.pedir("POST", "/salir")
      suyo.clear()
      viejas.push(antes)
    } else if (que === 6 && viejas.length) {
      assert.equal(await new Navegador(s, viejas[azar(viejas.length)]).leer(clave), "", "una cookie vieja no recupera nada")
    }
    if (antes && antes !== ella.id) viejas.push(antes)
    for (const k of "abcd") assert.equal(await ella.leer(k), suyo.get(k) ?? "", `paso ${paso}, clave ${k}`)
  }
})

function conGuardia() {
  const cuenta = { veces: 0 }
  const escribir = hace(() => void cuenta.veces++)
  const s = conSesiones().csrf("/api/publico/")
    .get("/token", (p) => p.sesion().tokenCsrf())
    .post("/escribir", escribir).put("/escribir", escribir).patch("/escribir", escribir).delete("/escribir", escribir)
    .post("/api/publico", escribir).post("/api/publico/{x}", escribir).post("/api/publicoSECRETO", escribir)
  return { s, cuenta }
}

const token = async (n: Navegador) => (await n.pedir("GET", "/token")).cuerpo.toString()

test("SEG-015 SEG-016 SEG-018 solo escribe quien trae su token", async () => {
  const { s, cuenta } = conGuardia()
  const ana = new Navegador(s)
  const [deAna, deEva] = [await token(ana), await token(new Navegador(s))]
  for (const verbo of ["POST", "PUT", "PATCH", "DELETE"]) {
    for (const malo of [undefined, "", "x", deEva, deAna.slice(1), `${deAna}0`, deAna.toUpperCase()]) {
      ana.token = malo
      assert.equal((await ana.pedir(verbo, "/escribir")).estado, 403, `${verbo} con ${malo}`)
    }
    assert.equal(cuenta.veces, 0, "la acción no corre")
    ana.token = deAna
    assert.equal((await ana.pedir(verbo, "/escribir")).estado, 200, verbo)
    cuenta.veces = 0
  }
  const sinSesion = new Navegador(s)
  sinSesion.token = deAna
  assert.equal((await sinSesion.pedir("POST", "/escribir")).estado, 403, "el token sin su sesión no vale")
  assert.equal((await ana.pedir("POST", "/no-hay")).estado, 404, "el CSRF no tapa el 404")
  await ana.servidor.responder(new Peticion("GET", "/token"))
  const otra = new Navegador(conSesiones().post("/girar", hace((p) => {
    const viejo = p.sesion().tokenCsrf()
    p.sesion().rotar()
    assert.notEqual(p.sesion().tokenCsrf(), viejo)
  })))
  assert.equal((await otra.pedir("POST", "/girar")).estado, 200, "rotar descarta el token viejo")
})

test("SEG-017 el token abre la sesión que lo ata", async () => {
  const ana = new Navegador(conGuardia().s)
  const r = await ana.pedir("GET", "/token")
  assert.ok(puesta(r) && r.cuerpo.length >= 40)
  assert.equal(await token(ana), r.cuerpo.toString(), "dura lo que la sesión")
})

test("SEG-018 el token puede venir en el formulario", async () => {
  const ana = new Navegador(conGuardia().s)
  const suyo = await token(ana)
  for (const [cuerpo, estado] of [[`a=1&_csrf=${suyo}`, 200], ["_csrf=x", 403], [`_csrf=${suyo}&_csrf=${suyo}`, 403]] as const) {
    const p = new Peticion("POST", "/escribir", [["Cookie", `cero_sid=${ana.id}`], ["Content-Type", "application/x-www-form-urlencoded; charset=utf-8"]], Buffer.from(cuerpo))
    assert.equal((await ana.servidor.responder(p)).estado, estado, cuerpo)
  }
})

test("SEG-019 la exención casa por segmento completo", async () => {
  const ana = new Navegador(conGuardia().s)
  assert.equal((await ana.pedir("POST", "/api/publico")).estado, 200)
  assert.equal((await ana.pedir("POST", "/api/publico/x")).estado, 200)
  assert.equal((await ana.pedir("POST", "/api/publicoSECRETO")).estado, 403)
  assert.throws(() => servidor().csrf("/"), RangeError)
})

test("el medio envuelve toda petición y su fallo es un 500", async () => {
  const s = servidor().get("/a", () => "a").usar(async (p, siguiente) => {
    if (p.camino === "/falla") throw new Error("medio")
    return (await siguiente()).con("X-Medio", "1")
  })
  s.avisar = () => {}
  for (const [camino, estado] of [["/a", 200], ["/b", 404], ["/falla", 500]] as const) {
    const r = await new Navegador(s).pedir("GET", camino)
    assert.equal(r.estado, estado)
    assert.equal(r.cabeceras.some(([n]) => n === "X-Medio"), estado !== 500, `${camino}: el medio también ve el 404`)
  }
})
