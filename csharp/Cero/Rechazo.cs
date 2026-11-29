namespace Cero;

public sealed class Rechazo(int estado, string motivo) : Exception(motivo)
{
    public int Estado { get; } = estado;
}
