import { Servidor } from "cero"

await Servidor.vacio()
  .get("/", () => ({ hola: "mundo" }))
  .get("/saludo/{nombre}", (p) => ({ saludo: `hola, ${p.variable("nombre")}` }))
  .post("/eco", (p) => p.json())
  .escuchar(Number(process.env.PUERTO ?? 8080))
