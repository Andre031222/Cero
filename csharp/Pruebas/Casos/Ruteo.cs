using Cero;

namespace Casos;

public static class Ruteo
{
    static Func<Peticion, Task<object?>?> Accion(string nombre) => _ => Task.FromResult<object?>(nombre);

    static Router DeUsuarios() => new Router()
        .Agregar("GET", "/usuarios", Accion("lista"))
        .Agregar("GET", "/usuarios/nuevo", Accion("form"))
        .Agregar("GET", "/usuarios/{id}", Accion("uno"))
        .Agregar("GET", "/usuarios/{id}/posts/{slug}", Accion("post"))
        .Agregar("POST", "/usuarios", Accion("creado"))
        .Agregar("DELETE", "/usuarios/{id}", Accion("borrado"));

    static object? Atiende(Router router, string verbo, string camino) =>
        ((Resuelto)router.Resolver(verbo, camino)).Accion(new Peticion(verbo, camino))!.Result;

    public static void Rut_001_mismo_numero_de_segmentos()
    {
        Afirmar.Verdad(new Patron("/").Casar("/") is { Count: 0 }, "/ casa /");
        Afirmar.Verdad(new Patron("/").Casar("/a") is null, "/ no casa /a");
        var patron = new Patron("/usuarios/{id}");
        Afirmar.Verdad(patron.Casar("/usuarios/7") is not null, "casa /usuarios/7");
        Afirmar.Verdad(patron.Casar("/usuarios/7/x") is null, "no casa con un segmento de más");
        Afirmar.Verdad(patron.Casar("/usuarios") is null, "no casa con un segmento de menos");
        Afirmar.Verdad(patron.Casar("/clientes/7") is null, "un literal distinto no casa");
    }

    public static void Rut_002_variable_por_su_nombre() =>
        Afirmar.Igual("7", new Patron("/usuarios/{id}").Casar("/usuarios/7")!["id"]);

    public static void Rut_003_varias_variables()
    {
        var variables = new Patron("/a/{x}/b/{y}").Casar("/a/1/b/2")!;
        Afirmar.Igual("1", variables["x"]);
        Afirmar.Igual("2", variables["y"]);
    }

    public static void Rut_004_barra_final()
    {
        Afirmar.Igual("7", new Patron("/a/{n}").Casar("/a/7/")!["n"]);
        Afirmar.Igual("7", new Patron("/a/{n}/").Casar("/a/7")!["n"]);
        Afirmar.Verdad(new Patron("/eco").Casar("//eco") is null, "una barra de más al principio no es la misma ruta");
        Afirmar.Verdad(new Patron("/a/{n}").Casar("/a/7//") is null, "dos barras finales no son una");
    }

    public static void Rut_005_comodin_final()
    {
        var patron = new Patron("/estaticos/*");
        Afirmar.Igual("css/a.css", patron.Casar("/estaticos/css/a.css")!["*"]);
        Afirmar.Igual("a.css", patron.Casar("/estaticos/a.css")!["*"]);
        Afirmar.Verdad(patron.Casar("/estaticos") is null, "el comodín pide al menos un segmento");
    }

    public static void Rut_006_comodin_en_medio_falla_al_construir() =>
        Afirmar.Lanza<ArgumentException>(() => new Patron("/a/*/b"));

    public static void Rut_007_patron_mal_formado_falla_al_construir()
    {
        foreach (var malo in new[] { "/a/{id", "/a/id}", "/a/{}", "/a/{i{d}", "sin-barra", "/a/b*" })
            Afirmar.Lanza<ArgumentException>(() => new Patron(malo));
    }

    public static void Rut_008_literal_gana_a_variable()
    {
        var router = DeUsuarios();
        Afirmar.Igual("form", Atiende(router, "GET", "/usuarios/nuevo"));
        Afirmar.Igual("uno", Atiende(router, "GET", "/usuarios/otro"));
        var alReves = new Router().Agregar("GET", "/u/{id}", Accion("uno")).Agregar("GET", "/u/nuevo", Accion("form"));
        Afirmar.Igual("form", Atiende(alReves, "GET", "/u/nuevo"), "el orden de registro no importa:");
        var otroVerbo = new Router().Agregar("GET", "/u/{id}", Accion("uno")).Agregar("DELETE", "/u/nuevo", Accion("borrar"));
        Afirmar.Igual("uno", Atiende(otroVerbo, "GET", "/u/nuevo"), "el literal de otro verbo no tapa la variable:");
    }

    public static void Rut_009_sin_ruta_no_es_verbo_no_admitido()
    {
        var router = DeUsuarios();
        Afirmar.Verdad(router.Resolver("GET", "/nada") is NoEncontrado, "un camino sin ruta es NoEncontrado");
        Afirmar.Verdad(router.Resolver("PUT", "/usuarios") is NoPermitido, "un verbo sin ruta es NoPermitido");
    }

    public static void Rut_010_enumera_los_verbos_admitidos()
    {
        var resultado = (NoPermitido)DeUsuarios().Resolver("PUT", "/usuarios/7");
        Afirmar.Igual("DELETE, GET, HEAD", string.Join(", ", resultado.Verbos));
    }

    public static void Rut_011_head_resuelve_contra_get()
    {
        var router = DeUsuarios();
        Afirmar.Igual("uno", Atiende(router, "HEAD", "/usuarios/7"));
        var propio = new Router().Agregar("GET", "/x", Accion("get")).Agregar("HEAD", "/x", Accion("head"));
        Afirmar.Igual("head", Atiende(propio, "HEAD", "/x"), "una ruta HEAD propia gana:");
    }

    public static void Ruta_duplicada_falla_al_registrar() =>
        Afirmar.Lanza<ArgumentException>(() => new Router().Agregar("GET", "/a/{x}", Accion("a")).Agregar("GET", "/a/{y}", Accion("b")));
}
