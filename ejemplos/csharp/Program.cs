using Cero;

new Servidor()
    .Get("/", _ => new { hola = "mundo" })
    .Get("/saludo/{nombre}", c => new { saludo = $"hola, {c.Variable("nombre")}" })
    .Post("/eco", c => c.Json())
    .Escuchar();
