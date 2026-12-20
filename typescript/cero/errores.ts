export class Rechazo extends Error {
  estado: number

  constructor(estado: number, motivo: string) {
    super(motivo)
    if (!Number.isInteger(estado) || estado < 200 || estado > 599) throw new RangeError(`estado imposible: ${estado}`)
    this.estado = estado
  }
}

export class Agotado extends Error {
  constructor() {
    super("plazo agotado")
  }
}
