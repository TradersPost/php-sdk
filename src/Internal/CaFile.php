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
     * @throws ConfigurationException when the file cannot be read
     */
    public static function check(?string $path): ?string
    {
        if ($path === null || trim($path) === '') {
            return null;
        }

        if (! is_file($path) || ! is_readable($path)) {
            throw new ConfigurationException('caFile is not a file that can be read: ' . $path);
        }

        return $path;
    }
}
