import cero.core.Cero;
import cero.core.Result;

void main() {
    Cero.app()
            .get("/", c -> Map.of("hola", "mundo"))
            .get("/saludo/{nombre}", c -> Map.of("saludo", "hola, " + c.variable("nombre")))
            .post("/eco", c -> Result.json(c.json()))
            .listen();
}
