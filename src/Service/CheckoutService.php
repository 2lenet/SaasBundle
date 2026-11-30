<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Service;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\OptimisticLockException;
use Lle\SaasBundle\Contracts\CustomerInterface;
use Lle\SaasBundle\Doctrine\EntityManagerResetter;
use Lle\SaasBundle\Entity\Plan;
use Lle\SaasBundle\Entity\Subscription;
use Lle\SaasBundle\Enum\SubscriptionStatus;
use Lle\SaasBundle\Exception\AlreadySubscribedException;
use Lle\SaasBundle\Exception\InvalidCheckoutSessionException;
use Lle\SaasBundle\Exception\PlanNotAvailableException;
use Lle\SaasBundle\Exception\SeatLimitReachedException;
use Lle\SaasBundle\Exception\UnknownCustomerException;
use Lle\SaasBundle\Repository\SubscriptionRepository;
use Lle\SaasBundle\Stripe\StripeAppScope;
use Lle\SaasBundle\Stripe\StripeGatewayInterface;
use Lle\SaasBundle\Stripe\StripeObjects;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Subscription as StripeSubscription;

/**
 * Opens a Stripe Checkout session to subscribe a customer to a plan.
 *
 * The local subscription is not created when the session is opened: it comes from the webhooks once the payment is
 * confirmed, or from confirm() on the success page (the customer often comes back before the webhook).
 * A plan billed per seat starts with the users of the customer; a plan allowing fewer users is refused.
 * One subscription per customer: refused while one is running, locally or in Stripe (two tabs can still both open a
 * session before paying: enable "limit customers to one subscription" in the Stripe Checkout settings).
 */
class CheckoutService
{
    public const MODE_SUBSCRIPTION = 'subscription';
    public const METADATA_PLAN_CODE = 'lle_saas_plan_code';
    public const SESSION_ID_QUERY = 'session_id={CHECKOUT_SESSION_ID}';
    /** Quantity of a plan not billed per seat. */
    public const QUANTITY = 1;

    public function __construct(
        protected StripeGatewayInterface $gateway,
        protected CustomerSynchronizer $customerSynchronizer,
        protected SubscriptionRepository $subscriptionRepository,
        protected StripeAppScope $appScope,
        protected SubscriptionSynchronizer $subscriptionSynchronizer,
        protected EntityManagerResetter $entityManagers,
        protected SeatManager $seatManager,
    ) {
    }

    /**
     * @param string $successUrl absolute URL; the Checkout session id is appended as "session_id"
     *
     * @throws PlanNotAvailableException
     * @throws SeatLimitReachedException the plan allows fewer users than the customer has
     * @throws AlreadySubscribedException
     * @throws ApiErrorException
     */
    public function createSubscriptionSession(
        CustomerInterface $customer,
        Plan $plan,
        string $successUrl,
        string $cancelUrl,
    ): Session {
        if (!$plan->isActive()) {
            throw new PlanNotAvailableException();
        }
        $seats = $this->seatManager->countSeats($customer);
        $maxSeats = $plan->getMaxSeats();
        if ($maxSeats !== null && $seats > $maxSeats) {
            throw new SeatLimitReachedException($maxSeats, $seats);
        }
        if ($this->subscriptionRepository->findAccessGrantingForCustomer($customer) !== []) {
            throw new AlreadySubscribedException();
        }
        $stripeCustomerId = $customer->getStripeCustomerId();
        if ($stripeCustomerId === null) {
            $this->customerSynchronizer->synchronize($customer);
        } elseif ($this->hasRunningStripeSubscription($stripeCustomerId)) {
            throw new AlreadySubscribedException();
        }

        $metadata = [
            CustomerSynchronizer::METADATA_CUSTOMER_ID => (string) $customer->getId(),
            self::METADATA_PLAN_CODE => (string) $plan->getCode(),
        ] + $this->appScope->metadata();

        return $this->gateway->createCheckoutSession([
            'mode' => self::MODE_SUBSCRIPTION,
            StripeGatewayInterface::PARAM_CUSTOMER => $customer->getStripeCustomerId(),
            'client_reference_id' => (string) $customer->getId(),
            'line_items' => [[
                'price' => $plan->getStripePriceId(),
                'quantity' => $plan->isPerSeat() ? max(SeatManager::MIN_SEATS, $seats) : self::QUANTITY,
            ]],
            'success_url' => $this->withSessionId($successUrl),
            'cancel_url' => $cancelUrl,
            'metadata' => $metadata,
            'subscription_data' => ['metadata' => $metadata],
        ]);
    }

    /**
     * On the success page (route "checkout_success", ?session_id=...): synchronizes at once the subscription of a
     * completed checkout, without waiting for the webhook. The webhook arriving next finds nothing to change: the
     * lifecycle events (SubscriptionActivatedEvent...) are dispatched once, here.
     *
     * The session id comes from the URL: the session must be a subscription checkout of this customer, opened by this
     * application.
     *
     * Call it at the start of the controller: it flushes the entity manager, and a conflict with the webhook
     * synchronizing the same subscription at the same moment resets it before the second try.
     *
     * @return Subscription|null the local subscription (its status tells the access), or null while the checkout is
     *                           not complete
     *
     * @throws InvalidCheckoutSessionException
     * @throws UnknownCustomerException
     * @throws ApiErrorException
     */
    public function confirm(CustomerInterface $customer, string $sessionId): ?Subscription
    {
        $session = $this->retrieveSessionOf($customer, $sessionId);
        $subscription = $session->subscription;
        $stripeSubscriptionId = $subscription instanceof StripeSubscription ? $subscription->id : $subscription;
        if ($session->status !== Session::STATUS_COMPLETE || $stripeSubscriptionId === null) {
            return null;
        }

        $stripeSubscription = $this->gateway->retrieveSubscription($stripeSubscriptionId);
        try {
            return $this->subscriptionSynchronizer->synchronize($stripeSubscription);
        } catch (UniqueConstraintViolationException | OptimisticLockException) {
            // the webhook synchronized it meanwhile: the closed entity manager is reset, the subscription read again
            $this->entityManagers->openManagerFor(Subscription::class);

            return $this->subscriptionSynchronizer->synchronize($stripeSubscription);
        }
    }

    /**
     * @throws InvalidCheckoutSessionException
     * @throws ApiErrorException
     */
    protected function retrieveSessionOf(CustomerInterface $customer, string $sessionId): Session
    {
        try {
            $session = $this->gateway->retrieveCheckoutSession($sessionId);
        } catch (InvalidRequestException $exception) {
            if ($exception->getStripeCode() === StripeObjects::ERROR_RESOURCE_MISSING) {
                throw new InvalidCheckoutSessionException($sessionId, $exception);
            }

            throw $exception;
        }

        if (
            $session->mode !== self::MODE_SUBSCRIPTION
            || !$this->appScope->owns($session->metadata)
            || $session->client_reference_id !== (string) $customer->getId()
        ) {
            throw new InvalidCheckoutSessionException($sessionId);
        }

        return $session;
    }

    /**
     * Stripe is the reference: a subscription may exist there before its webhook arrives (checkout paid in another
     * tab), or be pending / unpaid / paused (no access, but still billed). Only an ended one allows a new checkout.
     *
     * @throws ApiErrorException
     */
    protected function hasRunningStripeSubscription(string $stripeCustomerId): bool
    {
        foreach ($this->gateway->listCustomerSubscriptions($stripeCustomerId) as $stripeSubscription) {
            if (SubscriptionStatus::tryFrom($stripeSubscription->status)?->isTerminal() !== true) {
                return true;
            }
        }

        return false;
    }

    protected function withSessionId(string $url): string
    {
        return $url . (str_contains($url, '?') ? '&' : '?') . self::SESSION_ID_QUERY;
    }
}
