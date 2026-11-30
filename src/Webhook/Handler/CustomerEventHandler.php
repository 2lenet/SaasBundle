<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Webhook\Handler;

use Lle\SaasBundle\Exception\ForeignStripeObjectException;
use Lle\SaasBundle\Repository\CustomerRepository;
use Lle\SaasBundle\Service\CustomerSynchronizer;
use Lle\SaasBundle\Webhook\StripeEventHandlerInterface;
use Lle\SaasBundle\Webhook\StripeEventType;
use Stripe\Customer as StripeCustomer;
use Stripe\Event;

/**
 * Billing email changed in the Customer Portal is copied locally; a Stripe customer deleted is unlinked
 * (its subscriptions end through their own events). The name stays owned by the application.
 * A Stripe customer unknown locally belongs to another application of the account.
 *
 * @internal not part of the public API of the bundle: may change without notice
 */
class CustomerEventHandler implements StripeEventHandlerInterface
{
    public function __construct(
        protected CustomerRepository $customerRepository,
        protected CustomerSynchronizer $customerSynchronizer,
    ) {
    }

    public function supports(string $eventType): bool
    {
        return $eventType === StripeEventType::CUSTOMER_UPDATED || $eventType === StripeEventType::CUSTOMER_DELETED;
    }

    public function handle(Event $event): void
    {
        $stripeCustomer = $event->data->object;
        if (!$stripeCustomer instanceof StripeCustomer) {
            return;
        }

        $customer = $this->customerRepository->findOneByStripeCustomerId($stripeCustomer->id);
        if ($customer === null) {
            throw new ForeignStripeObjectException($stripeCustomer->id);
        }

        if ($event->type === StripeEventType::CUSTOMER_DELETED) {
            $customer->setStripeCustomerId(null);

            return;
        }

        // events are not ordered: the current email is read from Stripe rather than from an old payload
        $this->customerSynchronizer->pullFromStripe($customer);
    }
}
