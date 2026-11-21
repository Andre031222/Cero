<?php

foreach (['Vinculo', 'Dependencias', 'Ruta', 'Sesion', 'Peticion', 'Respuesta', 'Http', 'Enlace', 'Hpack', 'Http2', 'Conexion', 'Tls', 'Servidor', 'Observabilidad', 'Seguridad', 'Saneado', 'Validacion', 'Datos'] as $archivo) {
    require_once __DIR__ . "/cero/$archivo.php";
}
