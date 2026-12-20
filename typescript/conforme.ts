import { Rechazo, Respuesta, json, servidor as crear, type Servidor } from "./cero/indice.ts"

const [puerto, plazo] = process.argv.slice(2)
const ajustes = plazo === undefined ? {} : { espera: Number(plazo), inactividad: 2 * Number(plazo) }

let servidor: Servidor
try {
  servidor = crear(ajustes)
} catch (fallo) {
  console.error(`cero no arranca: plazo inválido: ${(fallo as Error).message}`)
  process.exit(2)
}

let descarga: Buffer | undefined
const cuenta = { avisos: 0, cobros: 0 }
const dormir = (ms: number) => new Promise((listo) => setTimeout(listo, ms))
servidor
  .idempotente()
  .get("/", () => "cero, conforme\n")
  .get("/eco", (p) => p.cuerpo)
  .post("/eco", (p) => p.cuerpo)
  .post("/cabecera", (p) => new Respuesta(200, [["X-Valor", p.cuerpo.toString()]], Buffer.from("ok")))
  .get("/grande", () => Buffer.alloc(1 << 20, "a"))
  .get("/descarga", () => (descarga ??= Buffer.alloc(32 << 20, "a")))
  .get("/falla", () => {
    throw new Error("SECRETO-7f3")
  })
  .usar((p, siguiente) => {
    if (p.camino === "/pagos/protegido") p.sesion().tokenCsrf()
    return siguiente()
  })
  .csrf("/eco", "/cabecera", "/pagos/cobro")
  .post("/pagos/protegido", () => "protegido")
  .aviso("/pagos/aviso", "cero-conformidad-pagos-no-es-un-secreto", async (p) => {
    const evento: { id?: unknown; espera?: unknown; tipo?: unknown } = JSON.parse(p.cuerpo.toString("utf8"))
    if (typeof evento.espera === "number") await dormir(evento.espera)
    if (evento.tipo === "falla") throw new Error("falla")
    cuenta.avisos++
    return json({ id: evento.id })
  })
  .post("/pagos/cobro", async (p) => {
    let pedido: { monto?: unknown; espera?: unknown; falla?: unknown; irrepresentable?: unknown; relleno?: unknown }
    try {
      pedido = JSON.parse(p.cuerpo.toString("utf8"))
    } catch {
      throw new Rechazo(400, "JSON roto")
    }
    cuenta.cobros++
    if (typeof pedido.espera === "number") await dormir(pedido.espera)
    if (pedido.falla === true) throw new Error("falla")
    if (pedido.irrepresentable === true) {
      const ciclo: Record<string, unknown> = {}
      ciclo["ciclo"] = ciclo
      return ciclo
    }
    const cobro = { cobro: cuenta.cobros, monto: pedido.monto }
    return typeof pedido.relleno === "number" ? { ...cobro, relleno: "a".repeat(pedido.relleno) } : cobro
  })
  .get("/pagos/cuenta", () => json(cuenta))
  .get("/suelta", () => {
    Promise.reject(new Error("suelta"))
    return "ok"
  })

const textoCupo = process.env["CERO_CUPO"]
if (textoCupo !== undefined) {
  const cupo = Number(textoCupo)
  if (!/^[0-9]+$/.test(textoCupo) || cupo <= 0) {
    console.error("cero no arranca: CERO_CUPO tiene que ser un entero positivo")
    process.exit(2)
  }
  servidor.limite(cupo, 60_000)
}

const textoCors = process.env["CERO_CORS"]
if (textoCors) {
  servidor.cors(textoCors.split(",").map((o) => o.trim()).filter(Boolean))
}

console.error(`cero escucha en 127.0.0.1:${await (puerto === undefined ? servidor.escuchar() : servidor.escuchar(Number(puerto)))}`)
