using System.Net.Sockets;
using Cero.Http;

namespace Casos;

public static class Protocolo
{
    static readonly Servidor banco = Banco.Nuevo();

    static async Task<Visto> Estado(int esperado, string crudo)
    {
        var visto = await Cliente.Pedir(banco.Puerto, crudo);
        Afirmar.Igual(esperado, visto.Estado, crudo.Split("\r\n")[0]);
        return visto;
    }

    public static Task Http_001_origin_form() => Estado(200, "GET /eco?a=1 HTTP/1.1\r\nHost: x\r\n\r\n");

    public static Task Http_002_absolute_form() => Estado(200, "GET http://x/eco HTTP/1.1\r\nHost: x\r\n\r\n");

    public static async Task Http_003_asterisk_form_para_options()
    {
        var visto = await Estado(200, "OPTIONS * HTTP/1.1\r\nHost: x\r\n\r\n");
        Afirmar.Verdad(visto.Cabecera("allow")!.Contains("GET"), "OPTIONS * enumera los métodos");
        await Estado(400, "GET * HTTP/1.1\r\nHost: x\r\n\r\n");
    }

    public static Task Http_004_sin_version() => Estado(400, "GET /eco\r\nHost: x\r\n\r\n");

    public static async Task Http_005_version_que_no_existe()
    {
        await Estado(505, "GET /eco HTTP/9.9\r\nHost: x\r\n\r\n");
        await Estado(400, "GET /eco HTTP/1\r\nHost: x\r\n\r\n");
    }

    public static Task Http_006_metodo_desconocido() => Estado(501, "INVENTADO /eco HTTP/1.1\r\nHost: x\r\n\r\n");

    public static Task Http_007_metodo_en_minusculas() => Estado(501, "get /eco HTTP/1.1\r\nHost: x\r\n\r\n");

    public static Task Http_008_espacio_antes_de_los_dos_puntos() => Estado(400, "GET /eco HTTP/1.1\r\nHost : x\r\n\r\n");

    public static Task Http_009_cabecera_plegada() => Estado(400, "GET /eco HTTP/1.1\r\nHost: x\r\nX-A: uno\r\n dos\r\n\r\n");

    public static Task Http_010_nombre_fuera_del_token() => Estado(400, "GET /eco HTTP/1.1\r\nHost: x\r\nX@raro: v\r\n\r\n");

    public static async Task Http_011_valor_con_byte_nulo()
    {
        await Estado(400, "GET /eco HTTP/1.1\r\nHost: x\r\nX-A: a\0b\r\n\r\n");
        await Estado(400, "GET /eco HTTP/1.1\r\nHost: x\r\nX-A: a\rb\r\n\r\n");
    }

    public static async Task Http_012_espacio_alrededor_del_valor_se_ignora()
    {
        var visto = await Estado(200, "GET /cabecera/x-a HTTP/1.1\r\nHost: x\r\nX-A: \t  uno dos \t \r\n\r\n");
        Afirmar.Igual("[uno dos]", visto.Texto);
    }

    public static Task Http_013_http11_sin_host() => Estado(400, "GET /eco HTTP/1.1\r\n\r\n");

    public static async Task Http_014_host_duplicado()
    {
        await Estado(400, "GET /eco HTTP/1.1\r\nHost: a\r\nHost: b\r\n\r\n");
        await Estado(400, "GET /eco HTTP/1.0\r\nHost: a\r\nHost: a\r\n\r\n");
    }

    public static Task Http_015_http10_sin_host() => Estado(200, "GET /eco HTTP/1.0\r\n\r\n");

    public static Task Http_016_content_length_y_transfer_encoding() =>
        Estado(400, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 1\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n");

    public static async Task Http_017_content_length_distintos()
    {
        await Estado(400, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 1\r\nContent-Length: 2\r\n\r\na");
        await Estado(400, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 1, 2\r\n\r\na");
        var igual = await Estado(200, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 1\r\nContent-Length: 1\r\n\r\na");
        Afirmar.Igual("a", igual.Texto, "dos iguales valen por uno:");
    }

    public static async Task Http_018_content_length_negativo()
    {
        await Estado(400, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: -1\r\n\r\n");
        await Estado(400, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: +1\r\n\r\na");
    }

    public static async Task Http_019_content_length_que_no_es_numero()
    {
        await Estado(400, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: ocho\r\n\r\n");
        await Estado(400, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 1234567890123456\r\n\r\n");
    }

    public static async Task Http_020_chunked_al_final()
    {
        await Estado(400, "POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked, gzip\r\n\r\n0\r\n\r\n");
        await Estado(400, "POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked, chunked\r\n\r\n0\r\n\r\n");
        await Estado(501, "POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: gzip, chunked\r\n\r\n0\r\n\r\n");
    }

    public static async Task Http_021_trozo_no_hexadecimal()
    {
        await Estado(400, "POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\nzz\r\n");
        await Estado(400, "POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabcd\r\n0\r\n\r\n");
    }

    public static async Task Http_022_chunked_bien_formado()
    {
        var visto = await Estado(200, "POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n5;x=1\r\nhola \r\n4\r\nqué\r\n0\r\nX-Fin: 1\r\n\r\n");
        Afirmar.Igual("hola qué", visto.Texto);
    }

    public static async Task Http_023_linea_desmedida()
    {
        await Estado(431, $"GET /{new string('a', 9000)} HTTP/1.1\r\nHost: x\r\n\r\n");
        await Estado(431, $"GET / HTTP/1.1\r\nHost: x\r\nX-A: {new string('a', 9000)}\r\n\r\n");
        var muchas = string.Concat(Enumerable.Range(0, 101).Select(i => $"X-{i}: v\r\n"));
        await Estado(431, $"GET / HTTP/1.1\r\nHost: x\r\n{muchas}\r\n");
    }

    public static async Task Keep_alive_y_peticiones_canalizadas_en_orden()
    {
        using var cliente = await Cliente.Abrir(banco.Puerto);
        await cliente.Mandar("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 3\r\n\r\nunoPOST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 3\r\n\r\ndos");
        Afirmar.Igual("uno", (await cliente.Respuesta()).Texto);
        Afirmar.Igual("dos", (await cliente.Respuesta()).Texto);
        await cliente.Mandar("GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        var ultima = await cliente.Respuesta();
        Afirmar.Igual("close", ultima.Cabecera("connection"));
        Afirmar.Verdad(await cliente.Cerrada(TimeSpan.FromSeconds(2)), "Connection: close cierra");
    }

    public static async Task Http10_cierra_salvo_keep_alive()
    {
        using var cliente = await Cliente.Abrir(banco.Puerto);
        await cliente.Mandar("GET / HTTP/1.0\r\nConnection: keep-alive\r\n\r\n");
        Afirmar.Igual("keep-alive", (await cliente.Respuesta()).Cabecera("connection"));
        await cliente.Mandar("GET / HTTP/1.0\r\n\r\n");
        Afirmar.Igual("close", (await cliente.Respuesta()).Cabecera("connection"));
        Afirmar.Verdad(await cliente.Cerrada(TimeSpan.FromSeconds(2)), "HTTP/1.0 sin keep-alive cierra");
    }

    public static async Task Rut_011_head_sin_cuerpo_y_con_su_longitud()
    {
        using var cliente = await Cliente.Abrir(banco.Puerto);
        await cliente.Mandar("HEAD / HTTP/1.1\r\nHost: x\r\n\r\n");
        var visto = await cliente.Respuesta(sinCuerpo: true);
        Afirmar.Igual(200, visto.Estado);
        Afirmar.Igual("2", visto.Cabecera("content-length"));
        await cliente.Mandar("GET / HTTP/1.1\r\nHost: x\r\n\r\n");
        Afirmar.Igual("ok", (await cliente.Respuesta()).Texto, "tras HEAD no quedan octetos de cuerpo:");
    }

    public static async Task Expect_100_continue()
    {
        using var cliente = await Cliente.Abrir(banco.Puerto);
        await cliente.Mandar("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 4\r\nExpect: 100-continue\r\n\r\n");
        Afirmar.Igual(100, (await cliente.Respuesta()).Estado);
        await cliente.Mandar("hola");
        Afirmar.Igual("hola", (await cliente.Respuesta()).Texto);
        await Estado(417, "POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 1\r\nExpect: otra-cosa\r\n\r\na");
    }

    public static async Task Cuerpo_mas_corto_de_lo_anunciado_da_400()
    {
        using var cliente = await Cliente.Abrir(banco.Puerto);
        await cliente.Mandar("POST /eco HTTP/1.1\r\nHost: x\r\nContent-Length: 10\r\n\r\nabc");
        cliente.Socket.Shutdown(SocketShutdown.Send);
        Afirmar.Igual(400, (await cliente.Respuesta()).Estado);
    }
}
