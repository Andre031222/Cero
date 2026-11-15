<?php

foreach (['Ruta', 'Peticion', 'Respuesta', 'Http', 'Conexion', 'Servidor'] as $archivo) {
    require_once __DIR__ . "/cero/$archivo.php";
}
