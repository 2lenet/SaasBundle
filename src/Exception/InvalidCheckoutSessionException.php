<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Exception;

use RuntimeException;
use Throwable;

/**
 * The Checkout session given back to the success page (its id comes from the URL) is unknown, or is not a
 * subscription checkout of this customer in this application: answer 404.
 */
class InvalidCheckoutSessionException extends RuntimeException
{
    public const MESSAGE = 'No subscription checkout of this customer for the session ';

    public function __construct(string $sessionId, ?Throwable $previous = null)
    {
        parent::__construct(self::MESSAGE . $sessionId, 0, $previous);
    }
}
