using System.Net;
using System.Net.Sockets;

namespace Cero;

sealed class Limitador(int cupo, TimeSpan ventana, int maximo = 100_000, Func<long>? ahora = null)
{
    sealed class Cuenta(string clave, long desde)
    {
        public string Clave { get; } = clave;
        public long Desde { get; } = desde;
        public int Usadas { get; set; }
    }

    readonly Lock cerrojo = new();
    readonly LinkedList<Cuenta> orden = new();
    readonly Dictionary<string, LinkedListNode<Cuenta>> cuentas = [];
    readonly long ventanaMs = Math.Max(1, (long)Math.Ceiling(ventana.TotalMilliseconds));
    readonly Func<long> reloj = ahora ?? (() => Environment.TickCount64);

    public (bool Admitida, (string Nombre, string Valor)[] Cabeceras) Pedir(string cliente)
    {
        var clave = Clave(cliente);
        var instante = reloj();
        int usadas;
        long desde;
        lock (cerrojo)
        {
            while (orden.First is { Value: var primera } && instante - primera.Desde > ventanaMs)
            {
                cuentas.Remove(primera.Clave);
                orden.RemoveFirst();
            }
            if (!cuentas.TryGetValue(clave, out var nodo))
            {
                while (cuentas.Count >= maximo && orden.First is { Value: var vieja })
                {
                    cuentas.Remove(vieja.Clave);
                    orden.RemoveFirst();
                }
                nodo = orden.AddLast(new Cuenta(clave, instante));
                cuentas[clave] = nodo;
            }
            nodo.Value.Usadas++;
            usadas = nodo.Value.Usadas;
            desde = nodo.Value.Desde;
        }

        var limite = ("X-RateLimit-Limit", cupo.ToString());
        var restante = ("X-RateLimit-Remaining", Math.Max(cupo - usadas, 0).ToString());
        if (usadas <= cupo)
            return (true, [limite, restante]);
        var espera = Math.Max((long)Math.Ceiling((desde + ventanaMs - instante) / 1000.0), 1);
        return (false, [limite, restante, ("Retry-After", espera.ToString())]);
    }

    public int Claves()
    {
        lock (cerrojo)
            return cuentas.Count;
    }

    public static string Clave(string cliente)
    {
        if (!IPAddress.TryParse(cliente, out var direccion))
            return cliente;
        if (direccion.IsIPv4MappedToIPv6)
            return direccion.MapToIPv4().ToString();
        if (direccion.AddressFamily == AddressFamily.InterNetworkV6)
        {
            var bytes = direccion.GetAddressBytes();
            Array.Clear(bytes, 8, 8);
            return $"{new IPAddress(bytes)}/64";
        }
        return direccion.ToString();
    }

    public static Respuesta ConCabeceras(Respuesta respuesta, (string Nombre, string Valor)[] extra)
    {
        List<(string Nombre, string Valor)> lista = [.. respuesta.Cabeceras];
        var cambiado = false;
        foreach (var par in extra)
        {
            var i = lista.FindIndex(c => c.Nombre.Equals(par.Nombre, StringComparison.OrdinalIgnoreCase));
            if (i < 0)
            {
                lista.Add(par);
                cambiado = true;
            }
            else if (par.Nombre.Equals("vary", StringComparison.OrdinalIgnoreCase))
            {
                lista[i] = (lista[i].Nombre, $"{lista[i].Valor}, {par.Valor}");
                cambiado = true;
            }
        }
        return cambiado ? respuesta with { Cabeceras = [.. lista] } : respuesta;
    }
}
