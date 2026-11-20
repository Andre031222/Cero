<?php

foreach (['Vinculo', 'Dependencias', 'Ruta', 'Sesion', 'Peticion', 'Respuesta', 'Http', 'Conexion', 'Servidor', 'Observabilidad'] as $archivo) {
    require_once __DIR__ . "/cero/$archivo.php";
}
