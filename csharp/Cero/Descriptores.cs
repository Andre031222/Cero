using System.Runtime.InteropServices;

namespace Cero;

static class Descriptores
{
    [DllImport("libc", EntryPoint = "getrlimit")]
    static extern int Leer(int recurso, [Out] ulong[] limite);

    public static long? Limite()
    {
        if (OperatingSystem.IsWindows())
            return null;
        var limite = new ulong[2];
        var recurso = OperatingSystem.IsLinux() ? 7 : 8;
        return Leer(recurso, limite) == 0 && limite[0] < int.MaxValue ? (long)limite[0] : null;
    }
}
