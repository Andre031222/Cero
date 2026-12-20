namespace Cero;

public sealed record CabecerasSeguridad(
    string? Enmarcado = "DENY",
    string? Csp = null,
    string? Hsts = "max-age=31536000; includeSubDomains")
{
    internal (string Nombre, string Valor)[] Para(bool segura)
    {
        List<(string, string)> lista =
        [
            ("X-Content-Type-Options", "nosniff"),
            ("Referrer-Policy", "strict-origin-when-cross-origin"),
            ("Permissions-Policy", "camera=(), microphone=(), geolocation=()"),
        ];
        if (!string.IsNullOrEmpty(Enmarcado))
            lista.Add(("X-Frame-Options", Enmarcado));
        if (segura && !string.IsNullOrEmpty(Hsts))
            lista.Add(("Strict-Transport-Security", Hsts));
        if (!string.IsNullOrEmpty(Csp))
            lista.Add(("Content-Security-Policy", Csp));
        return [.. lista];
    }
}
