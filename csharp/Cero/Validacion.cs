using System.Text.Json;
using System.Text.RegularExpressions;

namespace Cero;

public sealed record Campo(
    string Tipo = "texto",
    bool Requerido = true,
    double? Minimo = null,
    double? Maximo = null,
    Regex? Patron = null)
{
    public string? Motivo(JsonElement? elemento)
    {
        if (elemento is null || elemento.Value.ValueKind is JsonValueKind.Null or JsonValueKind.Undefined)
            return Requerido ? "es obligatorio" : null;
        var valor = elemento.Value;
        if (Tipo == "texto" && valor.ValueKind == JsonValueKind.String && string.IsNullOrWhiteSpace(valor.GetString()))
            return Requerido ? "es obligatorio" : null;
        double medida;
        string? unidad = null;
        switch (Tipo)
        {
            case "texto":
                if (valor.ValueKind != JsonValueKind.String)
                    return "debe ser texto";
                var texto = valor.GetString()!;
                medida = texto.Length;
                unidad = " caracteres";
                if (Patron is not null && !Patron.IsMatch(texto))
                    return "no tiene el formato esperado";
                break;
            case "entero":
                if (valor.ValueKind != JsonValueKind.Number || !valor.TryGetDouble(out var nInt) || !double.IsFinite(nInt) || Math.Truncate(nInt) != nInt)
                    return "debe ser un entero";
                medida = nInt;
                break;
            case "numero":
                if (valor.ValueKind != JsonValueKind.Number || !valor.TryGetDouble(out var nNum) || !double.IsFinite(nNum))
                    return "debe ser un número";
                medida = nNum;
                break;
            case "bool":
                return valor.ValueKind is JsonValueKind.True or JsonValueKind.False ? null : "debe ser verdadero o falso";
            case "lista":
                return valor.ValueKind == JsonValueKind.Array ? null : "debe ser una lista";
            case "objeto":
                return valor.ValueKind == JsonValueKind.Object ? null : "debe ser un objeto";
            default:
                return "tipo no reconocido";
        }
        if (Minimo is { } min && medida < min)
            return unidad is not null ? $"debe tener al menos {min}{unidad}" : $"debe ser al menos {min}";
        if (Maximo is { } max && medida > max)
            return unidad is not null ? $"debe tener como mucho {max}{unidad}" : $"debe ser como mucho {max}";
        return null;
    }
}

public static class Validacion
{
    public static Func<Peticion, object?> Validado(IReadOnlyDictionary<string, Campo> esquema, Func<Peticion, JsonElement, object?> accion) =>
        peticion =>
        {
            var tipo = peticion.Cabecera("content-type")?.Split(';')[0].Trim();
            if (!"application/json".Equals(tipo, StringComparison.OrdinalIgnoreCase))
                return Respuesta.Texto("el cuerpo debe ser application/json", 415);
            var datos = peticion.Json();
            if (datos.ValueKind != JsonValueKind.Object)
                return Respuesta.Json(new { error = "el cuerpo debe ser un objeto JSON", campos = new Dictionary<string, string>() }, 422);
            var campos = new Dictionary<string, string>();
            foreach (var (nombre, regla) in esquema)
            {
                JsonElement? valor = datos.TryGetProperty(nombre, out var prop) ? prop : null;
                if (regla.Motivo(valor) is { } motivo)
                    campos[nombre] = motivo;
            }
            foreach (var prop in datos.EnumerateObject())
            {
                if (!esquema.ContainsKey(prop.Name))
                    campos[prop.Name] = "no se admite";
            }
            return campos.Count > 0
                ? Respuesta.Json(new { error = "el cuerpo no es válido", campos }, 422)
                : accion(peticion, datos);
        };
}
