<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Dto;

/**
 * Outcome of PersonalDataAnonymizer::anonymize(): rows anonymized (or to anonymize, in a dry run).
 */
class AnonymizeReport
{
    public function __construct(
        protected ?string $stripeCustomerId,
        protected int $stripeEvents,
        protected int $stripeApiCalls,
        protected bool $customerAnonymized,
        protected bool $dryRun,
    ) {
    }

    public function getStripeCustomerId(): ?string
    {
        return $this->stripeCustomerId;
    }

    public function getStripeEvents(): int
    {
        return $this->stripeEvents;
    }

    public function getStripeApiCalls(): int
    {
        return $this->stripeApiCalls;
    }

    public function isCustomerAnonymized(): bool
    {
        return $this->customerAnonymized;
    }

    public function isDryRun(): bool
    {
        return $this->dryRun;
    }
}
