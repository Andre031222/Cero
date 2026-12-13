import { servidor as crear, type Servidor } from "./cero/indice.ts"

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
servidor
  .get("/", () => "ok")
  .get("/eco", (p) => p.cuerpo)
  .post("/eco", (p) => p.cuerpo)
  .get("/grande", () => Buffer.alloc(1 << 20, "a"))
  .get("/descarga", () => (descarga ??= Buffer.alloc(32 << 20, "a")))
  .get("/falla", () => {
    throw new Error("SECRETO-7f3")
  })
  .get("/suelta", () => {
    Promise.reject(new Error("suelta"))
    return "ok"
  })

console.error(`cero escucha en 127.0.0.1:${await (puerto === undefined ? servidor.escuchar() : servidor.escuchar(Number(puerto)))}`)
