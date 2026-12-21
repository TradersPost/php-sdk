<?php

declare(strict_types=1);

namespace TradersPost\Tests\Support;

use Amp\Socket\Certificate;

/** A throwaway certificate authority and a server certificate for 127.0.0.1 it signed, in a temporary directory: the stand-in for a development stack's own CA. */
final class TestCa
{
    public readonly string $directory;

    /** The CA certificate (PEM): what a client is told to trust. */
    public readonly string $caFile;

    /** The server certificate and key, as the TLS servers of the tests take them. */
    public readonly Certificate $server;

    public readonly string $serverCertFile;

    public readonly string $serverKeyFile;

    public function __construct()
    {
        $this->directory = sys_get_temp_dir() . '/tp-ca-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0700);

        $config = $this->directory . '/openssl.cnf';
        file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n[server]\nbasicConstraints=CA:FALSE\nsubjectAltName=IP:127.0.0.1,DNS:localhost\nextendedKeyUsage=serverAuth\n");
        $key = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $config, 'digest_alg' => 'sha256'];

        $caKey  = openssl_pkey_new($key);
        $caCsr  = openssl_csr_new(['commonName' => 'TradersPost test CA'], $caKey, $key + ['x509_extensions' => 'ca', 'req_extensions' => 'ca']);
        $caCert = openssl_csr_sign($caCsr, null, $caKey, 2, $key + ['x509_extensions' => 'ca']);

        $serverKey  = openssl_pkey_new($key);
        $serverCsr  = openssl_csr_new(['commonName' => '127.0.0.1'], $serverKey, $key);
        $serverCert = openssl_csr_sign($serverCsr, $caCert, $caKey, 2, $key + ['x509_extensions' => 'server']);

        openssl_x509_export($caCert, $caPem);
        openssl_x509_export($serverCert, $serverPem);
        openssl_pkey_export($serverKey, $serverKeyPem, null, $key);

        $this->caFile         = $this->directory . '/ca.pem';
        $this->serverCertFile = $this->directory . '/server.pem';
        $this->serverKeyFile  = $this->directory . '/server.key';
        file_put_contents($this->caFile, $caPem);
        file_put_contents($this->serverCertFile, $serverPem);
        file_put_contents($this->serverKeyFile, $serverKeyPem);

        $this->server = new Certificate($this->serverCertFile, $this->serverKeyFile);
    }

    public function __destruct()
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }
}
