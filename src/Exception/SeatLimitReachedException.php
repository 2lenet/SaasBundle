<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Exception;

use RuntimeException;

/**
 * The plan of the customer allows fewer users than requested (metadata "max_seats" of the Stripe price).
 */
class SeatLimitReachedException extends RuntimeException
{
    public const MESSAGE = 'The plan allows %d users at most, %d requested.';

    public function __construct(
        protected int $maxSeats,
        protected int $requestedSeats,
    ) {
        parent::__construct(sprintf(self::MESSAGE, $maxSeats, $requestedSeats));
    }

    public function getMaxSeats(): int
    {
        return $this->maxSeats;
    }

    public function getRequestedSeats(): int
    {
        return $this->requestedSeats;
    }
}
