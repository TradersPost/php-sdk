<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

/** Streaming's packages are Composer `suggest`s, so a missing one has to say what to install and not fail on a class that cannot be found. */
final class Dependencies
{
    public const PACKAGE = 'amphp/websocket-client';

    /**
     * @param string $probe a class the package provides
     *
     * @throws StreamingDependencyException
     */
    public static function require(string $probe = \Amp\Websocket\Client\WebsocketHandshake::class, string $package = self::PACKAGE): void
    {
        if (!class_exists($probe) && !interface_exists($probe)) {
            throw new StreamingDependencyException(sprintf('Streaming needs the package %s: run "composer require %s".', $package, $package));
        }
    }
}
