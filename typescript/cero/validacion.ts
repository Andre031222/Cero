import { Rechazo } from "./errores.ts"
import type { Peticion } from "./peticion.ts"
import { json, texto } from "./respuesta.ts"
import type { Accion } from "./ruta.ts"

export type TipoCampo = "texto" | "entero" | "numero" | "bool" | "lista" | "objeto"

export type Campo = {
  tipo?: TipoCampo
  requerido?: boolean
  minimo?: number
  maximo?: number
  patron?: RegExp
}

function motivo(regla: Campo, valor: unknown): string | undefined {
  const tipo = regla.tipo ?? "texto"
  const requerido = regla.requerido ?? true
  if (valor === undefined || valor === null || (tipo === "texto" && typeof valor === "string" && !valor.trim())) {
    return requerido ? "es obligatorio" : undefined
  }
  let medida = 0
  let unidad = ""
  switch (tipo) {
    case "texto":
      if (typeof valor !== "string") return "debe ser texto"
      medida = valor.length
      unidad = " caracteres"
      if (regla.patron && !regla.patron.test(valor)) return "no tiene el formato esperado"
      break
    case "entero":
      if (typeof valor !== "number" || !Number.isFinite(valor) || !Number.isInteger(valor)) return "debe ser un entero"
      medida = valor
      break
    case "numero":
      if (typeof valor !== "number" || !Number.isFinite(valor)) return "debe ser un número"
      medida = valor
      break
    case "bool":
      return typeof valor === "boolean" ? undefined : "debe ser verdadero o falso"
    case "lista":
      return Array.isArray(valor) ? undefined : "debe ser una lista"
    case "objeto":
      return typeof valor === "object" && !Array.isArray(valor) ? undefined : "debe ser un objeto"
  }
  if (regla.minimo !== undefined && medida < regla.minimo) {
    return unidad ? `debe tener al menos ${regla.minimo}${unidad}` : `debe ser al menos ${regla.minimo}`
  }
  if (regla.maximo !== undefined && medida > regla.maximo) {
    return unidad ? `debe tener como mucho ${regla.maximo}${unidad}` : `debe ser como mucho ${regla.maximo}`
  }
  return undefined
}

export function validado(
  esquema: Record<string, Campo>,
  accion: (peticion: Peticion, datos: Record<string, unknown>) => unknown,
): Accion {
  return (peticion) => {
    const tipo = (peticion.cabecera("content-type") ?? "").split(";")[0]!.trim().toLowerCase()
    if (tipo !== "application/json") return texto("el cuerpo debe ser application/json", 415)
    let crudo: unknown
    try {
      crudo = JSON.parse(peticion.cuerpo.toString("utf8"))
    } catch {
      throw new Rechazo(400, "el cuerpo no es JSON válido")
    }
    if (crudo === null || typeof crudo !== "object" || Array.isArray(crudo)) {
      return json({ error: "el cuerpo debe ser un objeto JSON", campos: {} }, 422)
    }
    const datos = crudo as Record<string, unknown>
    const campos: Record<string, string> = {}
    for (const [nombre, regla] of Object.entries(esquema)) {
      const falla = motivo(regla, datos[nombre])
      if (falla) campos[nombre] = falla
    }
    for (const nombre of Object.keys(datos)) {
      if (!(nombre in esquema)) campos[nombre] = "no se admite"
    }
    return Object.keys(campos).length > 0
      ? json({ error: "el cuerpo no es válido", campos }, 422)
      : accion(peticion, datos)
  }
}
