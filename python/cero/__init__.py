import sys


def comprobar_version(version=sys.version_info):
    if tuple(version[:2]) < (3, 12):
        actual = ".".join(str(n) for n in version[:3])
        raise RuntimeError(f"Cero necesita Python 3.12 o posterior, y este es {actual}")


comprobar_version()

from cero.dependencias import Ciclo, Dependencias
from cero.observabilidad import Acceso, Metricas, Registro, Salud
from cero.pagos import Claves
from cero.peticion import Peticion, Rechazo
from cero.respuesta import Respuesta, descarga, json, redirigir, texto
from cero.saneado import sanear_html, sanear_nombre, sanear_texto
from cero.seguridad import Cabeceras, Cors, Csrf, Limitador
from cero.servidor import Servidor, contexto_tls, servidor
from cero.sesion import Memoria, Sesion, SesionInvalidada, Tabla
from cero.validacion import Campo, validado
from cero.vinculo import Cabecera, vincular
