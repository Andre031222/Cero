<?php

$destino = $argv[1] ?? __DIR__ . '/cero.phar';
@unlink($destino);
$phar = new Phar($destino, 0, 'cero.phar');
$phar->startBuffering();
$phar->addFile(__DIR__ . '/cero.php', 'cero.php');
foreach (glob(__DIR__ . '/cero/*.php') as $archivo) {
    $phar->addFile($archivo, 'cero/' . basename($archivo));
}
$phar->setStub("<?php\nPhar::mapPhar('cero.phar');\nrequire 'phar://cero.phar/cero.php';\n__HALT_COMPILER();\n");
$phar->stopBuffering();
echo $destino, ' · ', filesize($destino), " octetos\n";
