<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Exception;

use InvalidArgumentException;

/**
 * Neither the id of a local customer nor the id of a Stripe customer ("cus_...").
 */
class UnknownCustomerReferenceException extends InvalidArgumentException
{
    public const MESSAGE = 'No customer for the reference ';

    public function __construct(string $reference)
    {
        parent::__construct(self::MESSAGE . '"' . $reference . '"');
    }
}
