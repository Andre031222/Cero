using System.Text;
using System.Text.Json;
using System.Text.RegularExpressions;
using Cero;

namespace Casos;

public static class ValidacionPruebas
{
    static Servidor App()
    {
        var esquema = new Dictionary<string, Campo>
        {
            ["nombre"] = new(Tipo: "texto", Requerido: true, Minimo: 2, Maximo: 20),
            ["edad"] = new(Tipo: "entero", Requerido: true, Minimo: 0, Maximo: 120),
            ["correo"] = new(Tipo: "texto", Requerido: false, Patron: new Regex(@"^[^@]+@[^@]+\.[^@]+$")),
        };
        return new Servidor().Post("/usuarios", Validacion.Validado(esquema, (_, datos) => datos));
    }

    static Task<Respuesta> Enviar(Servidor s, string tipo, string cuerpo) =>
        s.Responder(new Peticion("POST", "/usuarios", [("Content-Type", tipo)], Encoding.UTF8.GetBytes(cuerpo)));

    public static async Task Seg_027_cuerpo_valido_llega_sin_alterar()
    {
        var r = await Enviar(App(), "application/json; charset=utf-8", "{\"nombre\":\"Ana\",\"edad\":30}");
        Afirmar.Igual(200, r.Estado, "estado");
        using var doc = JsonDocument.Parse(r.Cuerpo);
        Afirmar.Igual("Ana", doc.RootElement.GetProperty("nombre").GetString(), "nombre");
        Afirmar.Igual(30, doc.RootElement.GetProperty("edad").GetInt32(), "edad");
    }

    public static async Task Seg_028_cuerpo_invalido_responde_422_con_campos()
    {
        var s = App();
        var r = await Enviar(s, "application/json", "{\"nombre\":\" \",\"edad\":150,\"extra\":1,\"correo\":\"malo\"}");
        Afirmar.Igual(422, r.Estado, "estado");
        using var doc = JsonDocument.Parse(r.Cuerpo);
        var campos = doc.RootElement.GetProperty("campos");
        Afirmar.Igual("es obligatorio", campos.GetProperty("nombre").GetString(), "nombre");
        Afirmar.Verdad((campos.GetProperty("edad").GetString() ?? "").Contains("120"), "edad");
        Afirmar.Igual("no se admite", campos.GetProperty("extra").GetString(), "extra");
        Afirmar.Igual("no tiene el formato esperado", campos.GetProperty("correo").GetString(), "correo");
        Afirmar.Igual(415, (await Enviar(s, "text/plain", "{}")).Estado, "sin application/json");
        Afirmar.Igual(422, (await Enviar(s, "application/json", "[1,2,3]")).Estado, "no objeto");
        Afirmar.Igual(400, (await Enviar(s, "application/json", "{roto")).Estado, "json roto");
    }
}
