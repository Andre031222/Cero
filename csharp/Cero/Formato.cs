using System.Text.Encodings.Web;
using System.Text.Json;

namespace Cero;

static class Formato
{
    public static readonly JsonSerializerOptions Json = new()
    {
        PropertyNamingPolicy = JsonNamingPolicy.CamelCase,
        PropertyNameCaseInsensitive = true,
        RespectNullableAnnotations = true,
        RespectRequiredConstructorParameters = true,
        AllowDuplicateProperties = false,
        Encoder = JavaScriptEncoder.UnsafeRelaxedJsonEscaping,
    };

    public static readonly JsonDocumentOptions Documento = new() { AllowDuplicateProperties = false, MaxDepth = 64 };

    public static readonly Dictionary<int, string> Frases = new()
    {
        [100] = "Continue", [200] = "OK", [201] = "Created", [202] = "Accepted", [204] = "No Content",
        [301] = "Moved Permanently", [302] = "Found", [303] = "See Other", [304] = "Not Modified",
        [307] = "Temporary Redirect", [308] = "Permanent Redirect", [400] = "Bad Request",
        [401] = "Unauthorized", [403] = "Forbidden", [404] = "Not Found", [405] = "Method Not Allowed",
        [408] = "Request Timeout", [409] = "Conflict", [413] = "Content Too Large",
        [415] = "Unsupported Media Type", [417] = "Expectation Failed", [422] = "Unprocessable Content",
        [429] = "Too Many Requests", [431] = "Request Header Fields Too Large",
        [500] = "Internal Server Error", [501] = "Not Implemented", [503] = "Service Unavailable",
        [505] = "HTTP Version Not Supported",
    };
}
