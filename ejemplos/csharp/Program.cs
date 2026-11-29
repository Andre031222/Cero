using Cero.Http;

var puerto = int.TryParse(Environment.GetEnvironmentVariable("PUERTO"), out var elegido) ? elegido : 8080;
Servidor.Vacio()
    .Get("/", _ => new { hola = "mundo" })
    .Get("/saludo/{nombre}", c => new { saludo = $"hola, {c.Variable("nombre")}" })
    .Post("/eco", c => Respuesta.Json(c.Json()))
    .Direccion("127.0.0.1")
    .Escuchar(puerto);
