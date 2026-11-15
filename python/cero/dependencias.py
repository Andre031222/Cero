import threading


class Ciclo(RuntimeError):
    pass


def _nombre(clave):
    return getattr(clave, "__name__", repr(clave))


class Dependencias:

    def __init__(self):
        self.fabricas = {}
        self.hechas = {}
        self.en_curso = []
        self.cerrojo = threading.RLock()

    def registrar(self, clave, fabrica):
        with self.cerrojo:
            if clave in self.hechas:
                raise ValueError(f"{_nombre(clave)} ya se construyó y no se puede cambiar")
            self.fabricas[clave] = fabrica
        return fabrica

    def obtener(self, clave):
        with self.cerrojo:
            if clave in self.hechas:
                return self.hechas[clave]
            if clave in self.en_curso:
                cadena = [*self.en_curso[self.en_curso.index(clave):], clave]
                raise Ciclo("ciclo de dependencias: " + " -> ".join(map(_nombre, cadena)))
            if clave not in self.fabricas:
                raise LookupError(f"{_nombre(clave)} no está registrado")
            self.en_curso.append(clave)
            try:
                hecha = self.fabricas[clave](self)
            finally:
                self.en_curso.pop()
            self.hechas[clave] = hecha
            return hecha
