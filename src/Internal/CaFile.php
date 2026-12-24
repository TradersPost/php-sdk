<?php

declare(strict_types=1);

namespace TradersPost\Internal;

use TradersPost\Exception\ConfigurationException;

/**
 * The `caFile` option of the client and the OAuth helpers: a PEM bundle of the certificate authorities to trust.
 *
 * @internal
 */
final class CaFile
{
    /**
     * @return string|null null when it is left out or empty
     *
     * @throws ConfigurationException when the file cannot be read or holds no certificate
     */
    public static function check(?string $path): ?string
    {
        if ($path === null || trim($path) === '') {
            return null;
        }

        if (! is_file($path) || ! is_readable($path)) {
            throw new ConfigurationException('caFile is not a file that can be read: ' . $path);
        }

        // the labels OpenSSL reads a certificate under: an empty or a wrong file would only show as a TLS error at the first call
        if (preg_match('/-----BEGIN (TRUSTED |X509 )?CERTIFICATE-----/', (string) file_get_contents($path)) !== 1) {
            throw new ConfigurationException('caFile holds no certificate in PEM form: ' . $path);
        }

        return $path;
    }
}
