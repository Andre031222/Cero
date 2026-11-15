# Imágenes

Las imágenes del README se rehacen con un guion cada una, para que no se queden atrás de lo medido
o de lo publicado. Las tres se corren desde la raíz del repositorio.

| Imagen | Orden | De dónde sale |
|---|---|---|
| `banco.png`, `banco-claro.png` | `python3 docs/imagenes/banco.py` | `benchmarks/results/raw-docker.csv`, la mediana por framework y métrica |
| `instalar.gif`, `instalar-claro.gif` | `python3 docs/imagenes/instalar.py` | la instalación de Cero escribiéndose sola, con los colores de `.terminal` del sitio |
| `portada.png` | `sh docs/imagenes/portada.sh` | una captura de `cero.ginit.dev` (o de `CERO_SITIO`) con Chrome sin ventana |

- **`banco.py`** lee el CSV y no cifras escritas a mano. La imagen anterior se dibujó a mano y se
  quedó cuatro versiones atrás, todavía con «LuxCore» y cifras de agosto.
- **`instalar.py`** dibuja la misma terminal que la del sitio, pero como imagen, porque GitHub no
  ejecuta JavaScript en el README. Hay dos temas porque GitHub sirve uno u otro según el del lector.
  Se rehace cuando cambian las cifras.
- **`portada.sh`** captura al doble de tamaño y después reduce, para que el texto salga nítido en
  pantallas normales y en retina. La anterior seguía anunciando la 0.5.0 y una pestaña «Migrar» que
  ya no existe.

Los tres usan Pillow, y `banco.py` e `instalar.py` además la fuente Menlo de macOS. Son
herramientas del repositorio, no de Cero, así que esa dependencia no llega a ninguna
implementación. `portada.sh` necesita también Google Chrome (`CHROME` cambia la ruta).
