# Cómo se trabaja en Cero

Estas reglas valen para cualquier cambio, en cualquier lenguaje, y también para quien implemente
Cero en un lenguaje nuevo. Las comprobaciones automáticas están en `./cero verificar`.

## El contrato manda

- El comportamiento lo define [`spec/`](spec/), no el código de otro lenguaje. Cada implementación
  se escribe contra los requisitos numerados.
- Cada prueba cita el requisito que comprueba (por ejemplo `HTTP-012`), para que la cuenta de
  requisitos se pueda hacer automáticamente.
- Si una implementación encuentra un comportamiento que el contrato no dice, primero se escribe el
  requisito en `spec/` y después el código.
- Una implementación está completa cuando pasa el banco (`spec/banco/correr.py`), los ataques
  (`spec/banco/ataques.py`), h2spec si habla HTTP/2, y cita todos los requisitos aplicables.

## La ley de la simplicidad

Cero tiene que ser simple y fácil de usar, sin redundancia, en cada lenguaje. Es la primera regla
y se revisa antes que las demás: un cambio que funciona pero obliga a escribir de más no entra.

1. **La aplicación mínima tiene la misma forma en todos los lenguajes:** una línea para traer
   Cero, `servidor()` (o lo que el lenguaje llame así), las rutas encadenadas y `escuchar()`.
   Nada de armar un enrutador aparte, de anidar las rutas en otra llamada ni de arrancar en dos
   pasos.
2. **Lo que toda aplicación repetiría, lo hace Cero:**
   - `escuchar()` sin argumentos toma el puerto de `PUERTO`, o 8080, y atiende en `127.0.0.1`.
   - Devolver un mapa, un objeto o una lista es JSON; devolver texto es texto; `null` es 204.
   - Un JSON mal formado en el cuerpo es 400, sin `try` en la aplicación.
3. **Una sola forma de hacer cada cosa.** Si dos funciones hacen lo mismo, sobra una.
4. **Los ejemplos son la prueba:** `ejemplos/<lenguaje>` cabe en una pantalla y no tiene nada que
   la ley mande quitar. Si un ejemplo necesita un ayudante, ese ayudante va en Cero.
5. **Cada lenguaje, con lo suyo y sin ceremonia:**
   - Java: `void main()` de instancia, `var` cuando el tipo es obvio, `import` en vez de nombres
     completos. Los puntos de entrada de los jar publicados conservan su firma.
   - Rust: `use` en vez de rutas largas; sin `vec![(...)]` ni `Json::objeto` para lo que una macro
     o un `From` resuelven.
   - C++: `using namespace std;` solo en los `.cpp`; en las cabeceras, alias propios
     (`tipos.hpp`). Sin `::` delante de los nombres: las llamadas al sistema que chocan con un
     nombre propio se envuelven con otro nombre, como `enlazar()`. Sin `return 0;` en `main`.
   - Python: `from cero import servidor, json`, sin rutas de submódulos en la aplicación.
   - PHP: sin `::`. Lo que no necesita un objeto es una función o una `const` del espacio `Cero`,
     no un método estático ni una constante de clase; se trae con `use function` y `use const`. Se
     quedan `::class`, `parent::`, `Attribute::` y las constantes de PDO.
   - Go, TypeScript y C#: lo idiomático de cada uno, con la misma forma de la regla 1.
6. **Simple no es incompleto.** Menos líneas no justifica quitar una validación, un límite o un
   plazo.

## Código

- **Cero dependencias en ejecución.** Solo la biblioteca estándar del lenguaje. Las herramientas de
  construcción (Maven, cargo, CMake, pip) no cuentan. El driver JDBC lo pone la aplicación.
- **Sin comentarios en el código.** Lo que haga falta explicar va en un `.md`. Lo comprueba
  `herramientas/comentarios.py`.
- **La API publicada no se rompe** dentro de una versión. Si hay que romperla, se anota en
  [`docs/versiones.md`](docs/versiones.md).
- Las pruebas escuchan en `127.0.0.1`, nunca en `0.0.0.0`.

## Seguridad

- Toda entrada que llega de la red tiene un límite de tamaño, de cantidad y de tiempo.
- Un fallo en el código de la aplicación devuelve 500; nunca tumba el proceso.
- Los logs no guardan datos personales por omisión (Ley 29733 y RGPD).
- Ninguna clave, contraseña ni correo personal entra al repositorio.
- Las vulnerabilidades se informan como dice [SECURITY.md](SECURITY.md).

## Cifras

- No se escribe ninguna cifra que no se haya medido. Junto a cada cifra va el comando que la
  produce y la máquina donde se midió.
- Las comparaciones valen dentro de la misma corrida. Si una cifra es mala para Cero, se escribe
  igual.

## Repositorio

- Todo en castellano: código, documentación y commits. El README tiene además un resumen en
  inglés.
- Los mensajes de commit dicen qué cambia y por qué, en una línea. Sin líneas de coautor.
- No se reescribe historia que ya está en GitHub.
- Antes de subir: `./cero verificar` con todas sus líneas en ✓.
- Publicar en Maven Central, crates.io o PyPI, o subir a GitHub, lo decide el autor.

## Cómo se revisa un cambio

Cada cambio pasa por una revisión con estos focos, en este orden:

1. **La simplicidad:** ¿cumple [la ley](#la-ley-de-la-simplicidad)? Sin comentarios, sin ceremonia,
   sin código repetido, y la aplicación no escribe nada que Cero podría hacer.
2. **El contrato:** ¿cumple los requisitos que toca y no rompe otros?
3. **La seguridad:** límites, plazos, errores que no tumban el proceso y datos personales.
4. **La concurrencia:** hilos, sockets, bloqueos y recursos que se liberan.
5. **Las cifras:** cada número del cambio se puede repetir con el comando que lo acompaña.
