import { mkdirSync, readdirSync, readFileSync, rmSync, writeFileSync } from "node:fs"
import { stripTypeScriptTypes } from "node:module"
import { join } from "node:path"

const AQUI = import.meta.dirname
const FUENTE = join(AQUI, "cero")
const DESTINO = join(AQUI, "dist")
const IMPORTACION = /(from\s+"\.\.?\/[^"]+)\.ts"/g

rmSync(DESTINO, { recursive: true, force: true })
mkdirSync(DESTINO)
for (const nombre of readdirSync(FUENTE).filter((n) => n.endsWith(".ts"))) {
  const fuente = readFileSync(join(FUENTE, nombre), "utf8").replace(IMPORTACION, '$1.js"')
  writeFileSync(join(DESTINO, nombre), fuente)
  writeFileSync(join(DESTINO, nombre.replace(/\.ts$/, ".js")), stripTypeScriptTypes(fuente))
}
