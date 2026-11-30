<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Exception;

use RuntimeException;

/**
 * A customer with a subscription still running (billed by Stripe) is not anonymized: cancel it in Stripe first.
 */
class CustomerStillSubscribedException extends RuntimeException
{
    public const MESSAGE = 'The customer still has a running subscription: cancel it in Stripe first.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
