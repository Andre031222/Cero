<?php

foreach (['Vinculo', 'Dependencias', 'Ruta', 'Sesion', 'Peticion', 'Respuesta', 'Http', 'Cola', 'Enlace', 'Canal', 'Socket', 'Eventos', 'Hpack', 'Http2', 'Conexion', 'Tls', 'Tarea', 'Servidor', 'Pagos', 'Observabilidad', 'Seguridad', 'Saneado', 'Validacion', 'Datos', 'Estaticos', 'Multiparte', 'Compresion', 'Prueba'] as $archivo) {
    require_once __DIR__ . "/cero/$archivo.php";
}
