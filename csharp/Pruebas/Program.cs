using System.Diagnostics;
using System.Reflection;

var filtro = args.FirstOrDefault() ?? "";
var casos = typeof(Afirmar).Assembly.GetTypes()
    .Where(t => t.Namespace == "Casos")
    .OrderBy(t => t.Name)
    .SelectMany(t => t.GetMethods(BindingFlags.Public | BindingFlags.Static | BindingFlags.DeclaredOnly).OrderBy(m => m.MetadataToken))
    .Where(m => m.GetParameters().Length == 0 && $"{m.DeclaringType!.Name}.{m.Name}".Contains(filtro, StringComparison.OrdinalIgnoreCase))
    .ToList();

var fallos = 0;
var reloj = Stopwatch.StartNew();
foreach (var caso in casos)
{
    var nombre = $"{caso.DeclaringType!.Name}.{caso.Name}";
    try
    {
        if (caso.Invoke(null, null) is Task tarea)
            await tarea.WaitAsync(TimeSpan.FromSeconds(30));
        Console.WriteLine($"  OK {nombre}");
    }
    catch (Exception fallo)
    {
        var causa = fallo is TargetInvocationException { InnerException: { } interna } ? interna : fallo;
        Console.WriteLine($"  XX {nombre}: {causa.GetType().Name}: {causa.Message}");
        fallos++;
    }
}

Console.WriteLine($"\n{casos.Count} pruebas · {casos.Count - fallos} pasan · {fallos} fallan · {reloj.Elapsed.TotalSeconds:0.0} s");
return fallos == 0 ? 0 : 1;
