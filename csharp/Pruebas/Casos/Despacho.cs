using System.Text;
using System.Text.Json.Nodes;
using Cero;

namespace Casos;

public static class Despacho
{
    public sealed record Alta(string Nombre, int Edad);

    public sealed record Medida(double Valor);

    static readonly Servidor servidor = new Servidor()
        .Get("/texto", _ => "hola")
        .Get("/objeto", _ => new { hola = "mundo", n = 3 })
        .Get("/nada", _ => null)
        .Get("/ir", _ => Respuesta.Redirigir("/destino"))
        .Post("/alta", p => p.Json<Alta>())
        .Post("/eco", p => Respuesta.Json(p.Json()))
        .Get("/falla", _ => throw new InvalidOperationException("SECRETO-7f3"))
        .Get("/prohibido", _ => throw new Rechazo(403, "no puedes"))
        .Delete("/texto", _ => "borrado")
        .Post("/medida", p => p.Json<Medida>().Valor.ToString())
        .Post("/campo", p => p.Json<JsonObject>()["a"]?.ToString());

    static Respuesta Pedir(string verbo, string destino, string? cuerpo = null) =>
        servidor.Responder(new Peticion(verbo, destino, [], cuerpo is null ? null : Encoding.UTF8.GetBytes(cuerpo))).GetAwaiter().GetResult();

    static string Tipo(Respuesta respuesta) => respuesta.Cabeceras.First(c => c.Nombre == "Content-Type").Valor;

    public static void Rut_012_ruta_inexistente_da_404() => Afirmar.Igual(404, Pedir("GET", "/no-existe").Estado);

    public static void Rut_013_verbo_no_admitido_da_405_con_allow()
    {
        var respuesta = Pedir("PUT", "/texto");
        Afirmar.Igual(405, respuesta.Estado);
        Afirmar.Igual("DELETE, GET, HEAD", respuesta.Cabeceras.First(c => c.Nombre == "Allow").Valor);
    }

    public static void Rut_017_cuerpo_json_a_un_tipo()
    {
        var respuesta = Pedir("POST", "/alta", """{"nombre":"Ana","edad":30}""");
        Afirmar.Igual(200, respuesta.Estado);
        Afirmar.Igual("""{"nombre":"Ana","edad":30}""", Encoding.UTF8.GetString(respuesta.Cuerpo));
        Afirmar.Igual(400, Pedir("POST", "/alta", """{"nombre":"Ana"}""").Estado, "sin un campo obligatorio:");
        Afirmar.Igual(400, Pedir("POST", "/alta", "{no es json").Estado, "con JSON roto:");
    }

    public static void Rut_019_cadena_es_texto_y_objeto_es_json()
    {
        var texto = Pedir("GET", "/texto");
        Afirmar.Igual("text/plain; charset=utf-8", Tipo(texto));
        Afirmar.Igual("hola", Encoding.UTF8.GetString(texto.Cuerpo));
        var objeto = Pedir("GET", "/objeto");
        Afirmar.Igual("application/json", Tipo(objeto));
        Afirmar.Igual("""{"hola":"mundo","n":3}""", Encoding.UTF8.GetString(objeto.Cuerpo));
    }

    public static void Rut_020_nada_da_204()
    {
        var respuesta = Pedir("GET", "/nada");
        Afirmar.Igual(204, respuesta.Estado);
        Afirmar.Igual(0, respuesta.Cuerpo.Length);
    }

    public static void Rut_021_redireccion_302_con_location()
    {
        var respuesta = Pedir("GET", "/ir");
        Afirmar.Igual(302, respuesta.Estado);
        Afirmar.Igual("/destino", respuesta.Cabeceras.First(c => c.Nombre == "Location").Valor);
    }

    public static async Task Rut_023_cuerpo_binario_integro()
    {
        using var banco = Banco.Nuevo();
        var octetos = Enumerable.Range(0, 256).Select(i => (byte)i).Concat(Encoding.UTF8.GetBytes("\r\n\r\nñ")).ToArray();
        using var cliente = await Cliente.Abrir(banco.Puerto);
        await cliente.Mandar($"POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: {octetos.Length}\r\n\r\n");
        await cliente.Mandar(octetos);
        var visto = await cliente.Respuesta();
        Afirmar.Verdad(visto.Cuerpo.SequenceEqual(octetos), "el eco devuelve los mismos octetos");
        Afirmar.Igual("application/octet-stream", visto.Cabecera("content-type"));
    }

    public static void Rut_024_excepcion_da_500_sin_filtrar_el_mensaje()
    {
        var respuesta = Pedir("GET", "/falla");
        Afirmar.Igual(500, respuesta.Estado);
        Afirmar.Verdad(!Encoding.UTF8.GetString(respuesta.Cuerpo).Contains("SECRETO"), "el mensaje interno no sale");
    }

    public static void Rut_025_el_500_identifica_la_ruta() =>
        Afirmar.Verdad(Encoding.UTF8.GetString(Pedir("GET", "/falla").Cuerpo).Contains("GET /falla"), "el cuerpo nombra la ruta");

    public static void Rut_026_fallo_con_estado_conserva_estado_y_mensaje()
    {
        var respuesta = Pedir("GET", "/prohibido");
        Afirmar.Igual(403, respuesta.Estado);
        Afirmar.Igual("no puedes", Encoding.UTF8.GetString(respuesta.Cuerpo));
    }

    public static void Eco_json_devuelve_lo_mismo_o_400()
    {
        var enviado = """{"a":[1,2],"b":{"c":"ñ"}}""";
        var respuesta = Pedir("POST", "/eco", enviado);
        Afirmar.Igual(200, respuesta.Estado);
        Afirmar.Verdad(JsonNode.DeepEquals(JsonNode.Parse(enviado), JsonNode.Parse(respuesta.Cuerpo)), "el eco es el mismo JSON");
        Afirmar.Igual(400, Pedir("POST", "/eco", "no es json").Estado);
        Afirmar.Igual(400, Pedir("POST", "/eco").Estado, "sin cuerpo:");
    }

    public static async Task Http_033_cabecera_de_respuesta_con_salto_de_linea_da_500()
    {
        using var banco = Banco.Nuevo(s => s.Get("/inyeccion", _ => Respuesta.Texto("x").Con("X-A", "a\r\nSet-Cookie: b=1")));
        var visto = await Cliente.Get(banco.Puerto, "/inyeccion");
        Afirmar.Igual(500, visto.Estado);
        Afirmar.Verdad(visto.Cabecera("set-cookie") is null, "no se inyecta la cabecera");
    }

    public static void Json_con_claves_repetidas_da_400()
    {
        Afirmar.Igual(400, Pedir("POST", "/eco", """{"a":1,"a":2}""").Estado, "JsonNode:");
        Afirmar.Igual(400, Pedir("POST", "/alta", """{"nombre":"Ana","edad":1,"edad":2}""").Estado, "un tipo:");
    }

    public static void Json_con_un_numero_infinito_da_400()
    {
        Afirmar.Igual("2.5", Encoding.UTF8.GetString(Pedir("POST", "/medida", """{"valor":2.5}""").Cuerpo));
        Afirmar.Igual(400, Pedir("POST", "/medida", """{"valor":1e400}""").Estado, "un tipo:");
        Afirmar.Igual(400, Pedir("POST", "/eco", """{"n":-1e400}""").Estado, "JsonNode:");
    }

    public static void Json_con_otra_forma_da_400()
    {
        Afirmar.Igual("1", Encoding.UTF8.GetString(Pedir("POST", "/campo", """{"a":1}""").Cuerpo));
        Afirmar.Igual(400, Pedir("POST", "/campo", "[1]").Estado, "una lista:");
        Afirmar.Igual(400, Pedir("POST", "/campo", "null").Estado, "null:");
    }

    public static void Con_reemplaza_la_cabecera_del_mismo_nombre()
    {
        var respuesta = Respuesta.Texto("x").Con("content-type", "text/html").Con("X-A", "1").Con("x-a", "2");
        Afirmar.Igual("content-type: text/html | x-a: 2", string.Join(" | ", respuesta.Cabeceras.Select(c => $"{c.Nombre}: {c.Valor}")));
    }

    public static void Eco_de_null_y_sin_reescapar()
    {
        var nulo = Pedir("POST", "/eco", "null");
        Afirmar.Igual(200, nulo.Estado, "null:");
        Afirmar.Igual("null", Encoding.UTF8.GetString(nulo.Cuerpo));
        Afirmar.Igual("application/json", Tipo(nulo));
        var texto = """{"a":"ñ<&>'é"}""";
        Afirmar.Igual(texto, Encoding.UTF8.GetString(Pedir("POST", "/eco", texto).Cuerpo));
        Afirmar.Igual(400, Pedir("POST", "/eco", "\"\\ud800\"").Estado, "un sustituto suelto:");
        Afirmar.Igual(400, Pedir("POST", "/alta", """{"nombre":"\ud800","edad":1}""").Estado, "un sustituto suelto en un tipo:");
    }

    public static async Task Una_accion_async_se_espera()
    {
        var asincrono = new Servidor()
            .Get("/tarde", async _ =>
            {
                await Task.Delay(10);
                return new { listo = true };
            })
            .Get("/falla", async _ =>
            {
                await Task.Yield();
                throw new Rechazo(409, "ocupado");
            })
            .Get("/sin-await", _ => Task.FromResult("x"));
        var tarde = await asincrono.Responder(new Peticion("GET", "/tarde"));
        Afirmar.Igual("""{"listo":true}""", Encoding.UTF8.GetString(tarde.Cuerpo));
        Afirmar.Igual(409, (await asincrono.Responder(new Peticion("GET", "/falla"))).Estado);
        Afirmar.Igual(500, (await asincrono.Responder(new Peticion("GET", "/sin-await"))).Estado, "una Task sin esperar:");
    }

    public static async Task Respuesta_con_nulos_da_500()
    {
        using var banco = Banco.Nuevo(s => s
            .Get("/valor", _ => Respuesta.Texto("x").Con("X-A", null!))
            .Get("/cuerpo", _ => new Respuesta(200, [], null!)));
        Afirmar.Igual(500, (await Cliente.Get(banco.Puerto, "/valor")).Estado, "valor null:");
        Afirmar.Igual(500, (await Cliente.Get(banco.Puerto, "/cuerpo")).Estado, "cuerpo null:");
    }
}
