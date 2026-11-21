<?php

namespace Cero;

use InvalidArgumentException;

final class Tls
{
    public function __construct(private readonly string $certificado, private readonly string $clave)
    {
    }

    public function opciones(): array
    {
        return [
            'local_cert' => $this->certificado,
            'local_pk' => $this->clave,
            'alpn_protocols' => 'h2,http/1.1',
            'ciphers' => 'ECDHE+AESGCM:ECDHE+CHACHA20',
            'honor_cipher_order' => true,
            'disable_compression' => true,
            'verify_peer' => false,
        ];
    }

    public function comprobar(): void
    {
        $certificado = @openssl_x509_read((string) @file_get_contents($this->certificado));
        if ($certificado === false) {
            throw new InvalidArgumentException("el certificado {$this->certificado} no existe o no es un certificado PEM");
        }
        $clave = @openssl_pkey_get_private((string) @file_get_contents($this->clave));
        if ($clave === false) {
            throw new InvalidArgumentException("la clave {$this->clave} no existe, no es una clave PEM o lleva contraseña");
        }
        if (!openssl_x509_check_private_key($certificado, $clave)) {
            throw new InvalidArgumentException("la clave {$this->clave} no corresponde al certificado {$this->certificado}");
        }
        $detalles = openssl_pkey_get_details($clave);
        [$tipo, $minimo] = [OPENSSL_KEYTYPE_RSA => ['RSA', 2048], OPENSSL_KEYTYPE_EC => ['EC', 256]][$detalles['type']] ?? ['', 0];
        if ($detalles['bits'] < $minimo) {
            throw new InvalidArgumentException("la clave {$this->clave} es $tipo de {$detalles['bits']} bits, y OpenSSL rechaza en cada saludo las de menos de $minimo");
        }
        $vence = openssl_x509_parse($certificado)['validTo_time_t'];
        if ($vence < time()) {
            throw new InvalidArgumentException("el certificado {$this->certificado} venció el " . gmdate('Y-m-d', $vence));
        }
    }

    public function expuesta(): bool
    {
        return PHP_OS_FAMILY !== 'Windows' && (@fileperms($this->clave) & 0o077) !== 0;
    }
}

final class Saludo extends Enlace
{
    private const METODOS = STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;

    public function __construct(Servidor $servidor, float $ahora)
    {
        parent::__construct($servidor);
        $this->limiteLectura = $ahora + $servidor->plazoCabecera;
    }

    public function pendiente(): bool
    {
        return false;
    }

    public function ocupado(): int
    {
        return 0;
    }

    public function leyendo(): bool
    {
        return !$this->finLectura;
    }

    public function vencida(float $ahora): bool
    {
        return $ahora >= $this->limiteLectura;
    }

    public function avanzar($socket, float $ahora): Enlace
    {
        $hecho = @stream_socket_enable_crypto($socket, true, self::METODOS);
        if ($hecho !== true) {
            $this->finLectura = $hecho === false;
            return $this;
        }
        $h2 = (stream_get_meta_data($socket)['crypto']['alpn_protocol'] ?? null) === 'h2';
        if ($h2) {
            $enlace = new Http2($this->servidor, $ahora, '', $this->cliente);
        } else {
            $enlace = new Conexion($this->servidor, $ahora);
            $enlace->cliente = $this->cliente;
            $enlace->limiteLectura = $this->limiteLectura;
        }
        $enlace->segura = true;
        return $enlace;
    }
}
