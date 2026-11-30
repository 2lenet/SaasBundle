<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Lle\SaasBundle\Contracts\CustomerInterface;
use Lle\SaasBundle\Contracts\SaasUserInterface;
use Lle\SaasBundle\DependencyInjection\LleSaasExtension;
use Lle\SaasBundle\Entity\Subscription;
use Lle\SaasBundle\Exception\ForeignStripeObjectException;
use Lle\SaasBundle\Exception\SeatLimitReachedException;
use Lle\SaasBundle\Exception\UnknownCustomerException;
use Lle\SaasBundle\Repository\SubscriptionRepository;
use Lle\SaasBundle\Stripe\StripeGatewayInterface;
use Stripe\Exception\ApiErrorException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Seats of a customer = its users (SaasUserInterface linked to it).
 *
 * - Limit: "max_seats" metadata of the Stripe price of the plan (Plan::getMaxSeats()). The application checks it
 *   before adding a user (canAddSeats() / assertCanAddSeats()). Without a subscription giving access, or on a plan
 *   without limit, the bundle sets none.
 * - Billing: on a plan billed per seat ("per_seat" metadata), synchronize() sets the quantity of the Stripe
 *   subscription to the number of users. The application calls it once a user is added or removed (and flushed).
 *   synchronize() does not check the limit: billing follows the users actually there.
 */
class SeatManager
{
    public const PRORATION_CREATE = 'create_prorations';
    public const PRORATION_ALWAYS_INVOICE = 'always_invoice';
    public const PRORATION_NONE = 'none';
    public const PRORATION_BEHAVIORS = [self::PRORATION_CREATE, self::PRORATION_ALWAYS_INVOICE, self::PRORATION_NONE];
    /** A subscription is billed one seat at least (an account without user yet). */
    public const MIN_SEATS = 1;

    public function __construct(
        protected SubscriptionRepository $subscriptionRepository,
        protected EntityManagerInterface $entityManager,
        protected StripeGatewayInterface $gateway,
        protected SubscriptionSynchronizer $subscriptionSynchronizer,
        #[Autowire(param: LleSaasExtension::PARAMETER_SEATS_PRORATION_BEHAVIOR)]
        protected string $prorationBehavior,
    ) {
    }

    /**
     * Users of the customer, as stored (count query: the users are not loaded).
     */
    public function countSeats(CustomerInterface $customer): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(user.id)')
            ->from(SaasUserInterface::class, 'user')
            ->andWhere('user.customer = :customer')
            ->setParameter('customer', $customer)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Most users allowed by the plan of the subscription giving access; null: no limit.
     */
    public function getMaxSeats(CustomerInterface $customer): ?int
    {
        return $this->currentSubscription($customer)?->getPlan()?->getMaxSeats();
    }

    public function canAddSeats(CustomerInterface $customer, int $seats = 1): bool
    {
        $maxSeats = $this->getMaxSeats($customer);

        return $maxSeats === null || $this->countSeats($customer) + $seats <= $maxSeats;
    }

    /**
     * @throws SeatLimitReachedException
     */
    public function assertCanAddSeats(CustomerInterface $customer, int $seats = 1): void
    {
        $maxSeats = $this->getMaxSeats($customer);
        $requestedSeats = $this->countSeats($customer) + $seats;
        if ($maxSeats !== null && $requestedSeats > $maxSeats) {
            throw new SeatLimitReachedException($maxSeats, $requestedSeats);
        }
    }

    /**
     * Sets the quantity of the per-seat subscription to the number of users, in Stripe then locally (lifecycle
     * events dispatched). The quantity is compared with Stripe, not with the local copy (a webhook may be late).
     *
     * @return Subscription|null the subscription, or null when the customer has no subscription billed per seat
     *
     * @throws ApiErrorException
     * @throws ForeignStripeObjectException
     * @throws UnknownCustomerException
     */
    public function synchronize(CustomerInterface $customer): ?Subscription
    {
        $subscription = $this->currentSubscription($customer);
        if ($subscription?->getPlan()?->isPerSeat() !== true) {
            return null;
        }

        $stripeSubscriptionId = (string) $subscription->getStripeSubscriptionId();
        $stripeSubscription = $this->gateway->retrieveSubscription($stripeSubscriptionId);
        $item = $stripeSubscription->items->data[0] ?? null;
        $seats = max(self::MIN_SEATS, $this->countSeats($customer));
        if ($item !== null && $item->quantity !== $seats) {
            $stripeSubscription = $this->gateway->updateSubscription($stripeSubscriptionId, [
                'items' => [['id' => $item->id, 'quantity' => $seats]],
                'proration_behavior' => $this->prorationBehavior,
            ]);
        }

        return $this->subscriptionSynchronizer->synchronize($stripeSubscription);
    }

    /**
     * The most recent subscription giving access.
     */
    protected function currentSubscription(CustomerInterface $customer): ?Subscription
    {
        return $this->subscriptionRepository->findAccessGrantingForCustomer($customer)[0] ?? null;
    }
}
