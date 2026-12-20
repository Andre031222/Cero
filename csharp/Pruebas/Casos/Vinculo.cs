using System.Text;
using Cero;

namespace Casos;

public static class VinculoPruebas
{
    static string? Cabecera(Respuesta r, string nombre) =>
        r.Cabeceras.FirstOrDefault(c => c.Nombre.Equals(nombre, StringComparison.OrdinalIgnoreCase)).Valor;

    public static async Task Rut_014_rut_015_variables_con_tipo()
    {
        var s = new Servidor()
            .Get("/n/{id}", p => new { id = p.VariableEntero("id") })
            .Get("/p/{precio}", p => new { precio = p.VariableNumero("precio") })
            .Get("/b/{activo}", p => new { activo = p.VariableBool("activo") });

        Afirmar.Igual(200, (await s.Responder(new Peticion("GET", "/n/42"))).Estado, "entero ok");
        Afirmar.Igual(400, (await s.Responder(new Peticion("GET", "/n/abc"))).Estado, "entero mal");
        Afirmar.Igual(200, (await s.Responder(new Peticion("GET", "/p/3.5"))).Estado, "número ok");
        Afirmar.Igual(400, (await s.Responder(new Peticion("GET", "/p/mal"))).Estado, "número mal");
        Afirmar.Igual(200, (await s.Responder(new Peticion("GET", "/b/true"))).Estado, "bool ok");
        Afirmar.Igual(400, (await s.Responder(new Peticion("GET", "/b/talvez"))).Estado, "bool mal");
    }

    public static async Task Rut_016_parametro_con_defecto_distingue_ausente_de_vacio()
    {
        var s = new Servidor().Get("/buscar", p => $"[{p.Parametro("q", "todo")}]");
        Afirmar.Igual("[todo]", Encoding.UTF8.GetString((await s.Responder(new Peticion("GET", "/buscar"))).Cuerpo), "ausente");
        Afirmar.Igual("[]", Encoding.UTF8.GetString((await s.Responder(new Peticion("GET", "/buscar?q="))).Cuerpo), "vacío");
        Afirmar.Igual("[cero]", Encoding.UTF8.GetString((await s.Responder(new Peticion("GET", "/buscar?q=cero"))).Cuerpo), "presente");
    }

    public static async Task Rut_018_cabecera_ausente_sin_fallo()
    {
        var s = new Servidor().Get("/cab", p => $"[{p.Cabecera("x-opcional")}]");
        var r = await s.Responder(new Peticion("GET", "/cab"));
        Afirmar.Igual(200, r.Estado, "estado");
        Afirmar.Igual("[]", Encoding.UTF8.GetString(r.Cuerpo), "vacía");
    }

    public static async Task Rut_022_descarga_sanea_el_nombre()
    {
        var s = new Servidor().Get("/bajar", _ => Respuesta.Descarga("hola"u8.ToArray(), "../../etc/passwd\r\nSet-Cookie: x=1", "text/plain"));
        var r = await s.Responder(new Peticion("GET", "/bajar"));
        Afirmar.Igual(200, r.Estado, "estado");
        Afirmar.Igual("hola", Encoding.UTF8.GetString(r.Cuerpo), "cuerpo");
        var disp = Cabecera(r, "Content-Disposition") ?? "";
        Afirmar.Verdad(disp.StartsWith("attachment; filename=\"") && !disp.Contains('\r') && !disp.Contains('\n') && !disp.Contains(".."), disp);
    }

    public static async Task Rut_027_manejador_de_error_declarado()
    {
        var s = new Servidor()
            .AlFallar((_, fallo) => fallo is KeyNotFoundException ? Respuesta.Texto("bloqueado", 423) : Respuesta.Texto("otro", 500))
            .Get("/dom", _ => throw new KeyNotFoundException("secreto"));
        var r = await s.Responder(new Peticion("GET", "/dom"));
        Afirmar.Igual(423, r.Estado, "estado");
        Afirmar.Igual("bloqueado", Encoding.UTF8.GetString(r.Cuerpo), "cuerpo");
    }

    public static async Task Rut_028_rut_029_middleware_en_orden_y_en_404()
    {
        List<string> orden = [];
        var s = new Servidor()
            .Usar(async (_, sig) => { orden.Add("1-antes"); var r = (await sig()).Con("X-Uno", "1"); orden.Add("1-despues"); return r; })
            .Usar(async (_, sig) => { orden.Add("2-antes"); var r = (await sig()).Con("X-Dos", "2"); orden.Add("2-despues"); return r; })
            .Get("/ok", _ => { orden.Add("accion"); return "ok"; });
        await s.Responder(new Peticion("GET", "/ok"));
        Afirmar.Igual("1-antes,2-antes,accion,2-despues,1-despues", string.Join(",", orden), "orden");
        var r404 = await s.Responder(new Peticion("GET", "/no-existe"));
        Afirmar.Igual(404, r404.Estado, "404");
        Afirmar.Igual("1", Cabecera(r404, "X-Uno"), "medio 1 en 404");
        Afirmar.Igual("2", Cabecera(r404, "X-Dos"), "medio 2 en 404");
    }

    public static async Task Rut_030_rut_031_por_defecto_no_altera_405()
    {
        var s = new Servidor()
            .Usar(async (_, sig) => (await sig()).Con("X-Medio", "ok"))
            .Get("/solo-get", _ => "get")
            .PorDefecto(_ => Respuesta.Texto("defecto", 200));
        var r = await s.Responder(new Peticion("GET", "/cualquier-cosa"));
        Afirmar.Igual(200, r.Estado, "fallback estado");
        Afirmar.Igual("defecto", Encoding.UTF8.GetString(r.Cuerpo), "fallback cuerpo");
        Afirmar.Igual("ok", Cabecera(r, "X-Medio"), "medio en fallback");
        Afirmar.Igual(405, (await s.Responder(new Peticion("POST", "/solo-get"))).Estado, "405 se conserva");
    }
}
