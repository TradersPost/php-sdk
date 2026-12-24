<?php

declare(strict_types=1);

namespace TradersPost\Internal;

use Psr\Http\Message\ResponseInterface;
use TradersPost\RequestOptions;

/**
 * What belongs to one call, from `Guard::run()` to the transport and back. Calls overlap (amphp, a fiber), so none of it is shared.
 *
 * @internal
 */
final class CallState
{
    /** The 2xx answer of this call: null until it arrives, and for any other. */
    public ?ResponseInterface $answer = null;

    /** The body of that answer: null for an operation that answers a secret, whose success is kept on no error. */
    public ?string $body = null;

    public ?string $idempotencyKey = null;

    /** Whether the answer is that of a write that was applied. */
    public bool $applied = false;

    public function __construct(public readonly ?RequestOptions $options)
    {
    }
}
