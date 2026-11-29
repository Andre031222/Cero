export class Rechazo extends Error {
  estado: number

  constructor(estado: number, motivo: string) {
    super(motivo)
    this.estado = estado
  }
}

export class Agotado extends Error {
  constructor() {
    super("plazo agotado")
  }
}
