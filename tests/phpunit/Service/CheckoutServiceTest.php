<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Tests\Service;

use Doctrine\ORM\OptimisticLockException;
use Lle\SaasBundle\Doctrine\EntityManagerResetter;
use Lle\SaasBundle\Entity\Customer;
use Lle\SaasBundle\Entity\Plan;
use Lle\SaasBundle\Entity\Subscription;
use Lle\SaasBundle\Exception\AlreadySubscribedException;
use Lle\SaasBundle\Exception\InvalidCheckoutSessionException;
use Lle\SaasBundle\Exception\PlanNotAvailableException;
use Lle\SaasBundle\Exception\SeatLimitReachedException;
use Lle\SaasBundle\Repository\SubscriptionRepository;
use Lle\SaasBundle\Service\CheckoutService;
use Lle\SaasBundle\Service\CustomerSynchronizer;
use Lle\SaasBundle\Service\SeatManager;
use Lle\SaasBundle\Service\SubscriptionSynchronizer;
use Lle\SaasBundle\Stripe\StripeAppScope;
use Lle\SaasBundle\Stripe\StripeGatewayInterface;
use Lle\SaasBundle\Stripe\StripeObjects;
use Lle\SaasBundle\Tests\Entity\CustomerTest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Stripe\Checkout\Session;
use Stripe\Exception\InvalidRequestException;
use Stripe\Subscription as StripeSubscription;

class CheckoutServiceTest extends TestCase
{
    public const CUSTOMER_ID = 3;
    public const STRIPE_CUSTOMER_ID = 'cus_checkout';
    public const PLAN_CODE = 'pro';
    public const APP_ID = 'app_checkout';
    public const STRIPE_PRICE_ID = 'price_pro';
    public const SUCCESS_URL = 'https://app.test/billing/success';
    public const CANCEL_URL = 'https://app.test/pricing?from=checkout';
    public const SESSION_URL = 'https://checkout.stripe.com/c/pay/cs_1';
    public const SESSION_ID = 'cs_1';
    public const STRIPE_SUBSCRIPTION_ID = 'sub_checkout';

    public function testCreatesASubscriptionCheckoutSession(): void
    {
        $customer = $this->customer(self::STRIPE_CUSTOMER_ID);
        $gateway = $this->createMock(StripeGatewayInterface::class);
        $gateway->expects($this->once())
            ->method('createCheckoutSession')
            ->with([
                'mode' => CheckoutService::MODE_SUBSCRIPTION,
                'customer' => self::STRIPE_CUSTOMER_ID,
                'client_reference_id' => (string) self::CUSTOMER_ID,
                'line_items' => [['price' => self::STRIPE_PRICE_ID, 'quantity' => 1]],
                'success_url' => self::SUCCESS_URL . '?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => self::CANCEL_URL,
                'metadata' => $this->expectedMetadata(),
                'subscription_data' => ['metadata' => $this->expectedMetadata()],
            ])
            ->willReturn(Session::constructFrom(['id' => 'cs_1', 'url' => self::SESSION_URL]));
        $customerSynchronizer = $this->createMock(CustomerSynchronizer::class);
        $customerSynchronizer->expects($this->never())->method('synchronize');
        $service = $this->service($gateway, $customerSynchronizer, $this->subscriptions([]));

        $session = $service->createSubscriptionSession($customer, $this->plan(true), self::SUCCESS_URL, self::CANCEL_URL);

        $this->assertSame(self::SESSION_URL, $session->url);
    }

    public function testCreatesTheStripeCustomerFirstWhenMissing(): void
    {
        $customer = $this->customer(null);
        $customerSynchronizer = $this->createMock(CustomerSynchronizer::class);
        $customerSynchronizer->expects($this->once())
            ->method('synchronize')
            ->with($customer)
            ->willReturnCallback(static function (Customer $customer): void {
                $customer->setStripeCustomerId(self::STRIPE_CUSTOMER_ID);
            });
        $gateway = $this->createMock(StripeGatewayInterface::class);
        $gateway->expects($this->once())
            ->method('createCheckoutSession')
            ->with($this->callback(static fn (array $params): bool => $params['customer'] === self::STRIPE_CUSTOMER_ID))
            ->willReturn(Session::constructFrom(['id' => 'cs_1', 'url' => self::SESSION_URL]));
        $service = $this->service($gateway, $customerSynchronizer, $this->subscriptions([]));

        $service->createSubscriptionSession($customer, $this->plan(true), self::SUCCESS_URL, self::CANCEL_URL);
    }

    public function testRefusesAnInactivePlan(): void
    {
        $gateway = $this->createMock(StripeGatewayInterface::class);
        $gateway->expects($this->never())->method('createCheckoutSession');
        $service = $this->service($gateway);
        $customer = $this->customer(self::STRIPE_CUSTOMER_ID);
        $plan = $this->plan(false);

        $this->expectException(PlanNotAvailableException::class);

        $service->createSubscriptionSession($customer, $plan, self::SUCCESS_URL, self::CANCEL_URL);
    }

    public function testRefusesACustomerAlreadySubscribed(): void
    {
        $gateway = $this->createMock(StripeGatewayInterface::class);
        $gateway->expects($this->never())->method('createCheckoutSession');
        $service = $this->service($gateway, subscriptions: $this->subscriptions([new Subscription()]));
        $customer = $this->customer(self::STRIPE_CUSTOMER_ID);
        $plan = $this->plan(true);

        $this->expectException(AlreadySubscribedException::class);

        $service->createSubscriptionSession($customer, $plan, self::SUCCESS_URL, self::CANCEL_URL);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function stripeSubscriptionStatuses(): iterable
    {
        yield 'paid in another tab' => ['active', true];
        yield 'payment pending' => ['incomplete', true];
        yield 'unpaid' => ['unpaid', true];
        yield 'paused' => ['paused', true];
        yield 'canceled' => ['canceled', false];
        yield 'expired' => ['incomplete_expired', false];
    }

    #[DataProvider('stripeSubscriptionStatuses')]
    public function testOnlyAnEndedStripeSubscriptionAllowsANewCheckout(string $status, bool $refused): void
    {
        $gateway = $this->createMock(StripeGatewayInterface::class);
        $gateway->expects($this->once())->method('listCustomerSubscriptions')
            ->with(self::STRIPE_CUSTOMER_ID)
            ->willReturn([StripeSubscription::constructFrom(['id' => 'sub_1', 'status' => $status])]);
        $gateway->expects($refused ? $this->never() : $this->once())
            ->method('createCheckoutSession')
            ->willReturn(Session::constructFrom(['id' => 'cs_1', 'url' => self::SESSION_URL]));
        $service = $this->service($gateway);
        $customer = $this->customer(self::STRIPE_CUSTOMER_ID);
        $plan = $this->plan(true);

        $caught = null;
        try {
            $service->createSubscriptionSession($customer, $plan, self::SUCCESS_URL, self::CANCEL_URL);
        } catch (AlreadySubscribedException $exception) {
            $caught = $exception;
        }

        $this->assertSame($refused, $caught !== null);
    }

    public function testPerSeatPlanStartsWithTheUsersOfTheCustomer(): void
    {
        $gateway = $this->createMock(StripeGatewayInterface::class);
        $gateway->expects($this->once())
            ->method('createCheckoutSession')
            ->with($this->callback(static fn (array $params): bool => $params['line_items'] === [['price' => self::STRIPE_PRICE_ID, 'quantity' => 4]]))
            ->willReturn(Session::constructFrom(['id' => 'cs_1', 'url' => self::SESSION_URL]));
        $service = $this->service($gateway, seatManager: $this->seats(4));

        $service->createSubscriptionSession($this->customer(self::STRIPE_CUSTOMER_ID), $this->plan(true)->setPerSeat(true), self::SUCCESS_URL, self::CANCEL_URL);
    }

    public function testPlanAllowingFewerUsersThanTheCustomerHasIsRefused(): void
    {
        $gateway = $this->createMock(StripeGatewayInterface::class);
        $gateway->expects($this->never())->method('createCheckoutSession');
        $service = $this->service($gateway, seatManager: $this->seats(4));
        $customer = $this->customer(self::STRIPE_CUSTOMER_ID);
        $plan = $this->plan(true)->setMaxSeats(3);

        $this->expectException(SeatLimitReachedException::class);

        $service->createSubscriptionSession($customer, $plan, self::SUCCESS_URL, self::CANCEL_URL);
    }

    public function testConfirmSynchronizesTheSubscriptionOfACompletedCheckout(): void
    {
        $stripeSubscription = StripeSubscription::constructFrom(['id' => self::STRIPE_SUBSCRIPTION_ID, 'status' => 'active']);
        $gateway = $this->createMock(StripeGatewayInterface::class);
        $gateway->expects($this->once())->method('retrieveCheckoutSession')->with(self::SESSION_ID)->willReturn($this->session([]));
        $gateway->expects($this->once())->method('retrieveSubscription')->with(self::STRIPE_SUBSCRIPTION_ID)->willReturn($stripeSubscription);
        $subscription = new Subscription();
        $subscriptionSynchronizer = $this->createMock(SubscriptionSynchronizer::class);
        $subscriptionSynchronizer->expects($this->once())->method('synchronize')->with($stripeSubscription)->willReturn($subscription);
        $service = $this->service($gateway, subscriptionSynchronizer: $subscriptionSynchronizer);

        $confirmed = $service->confirm($this->customer(self::STRIPE_CUSTOMER_ID), self::SESSION_ID);

        $this->assertSame($subscription, $confirmed);
    }

    public function testConfirmReturnsNullWhileTheCheckoutIsNotComplete(): void
    {
        $gateway = $this->createStub(StripeGatewayInterface::class);
        $gateway->method('retrieveCheckoutSession')->willReturn($this->session(['status' => 'open', 'subscription' => null]));
        $subscriptionSynchronizer = $this->createMock(SubscriptionSynchronizer::class);
        $subscriptionSynchronizer->expects($this->never())->method('synchronize');
        $service = $this->service($gateway, subscriptionSynchronizer: $subscriptionSynchronizer);

        $confirmed = $service->confirm($this->customer(self::STRIPE_CUSTOMER_ID), self::SESSION_ID);

        $this->assertNull($confirmed);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function foreignSessions(): iterable
    {
        yield 'another customer' => [['client_reference_id' => '99']];
        yield 'another application' => [['metadata' => [StripeAppScope::METADATA_APP => 'other_app']]];
        yield 'not a subscription' => [['mode' => 'payment']];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('foreignSessions')]
    public function testConfirmRefusesASessionThatIsNotACheckoutOfTheCustomer(array $overrides): void
    {
        $gateway = $this->createStub(StripeGatewayInterface::class);
        $gateway->method('retrieveCheckoutSession')->willReturn($this->session($overrides));
        $service = $this->service($gateway);
        $customer = $this->customer(self::STRIPE_CUSTOMER_ID);

        $this->expectException(InvalidCheckoutSessionException::class);

        $service->confirm($customer, self::SESSION_ID);
    }

    public function testConfirmRefusesAnUnknownSession(): void
    {
        $gateway = $this->createStub(StripeGatewayInterface::class);
        $gateway->method('retrieveCheckoutSession')->willThrowException(
            InvalidRequestException::factory('No such checkout.session', 404, null, null, null, StripeObjects::ERROR_RESOURCE_MISSING),
        );
        $service = $this->service($gateway);
        $customer = $this->customer(self::STRIPE_CUSTOMER_ID);

        $this->expectException(InvalidCheckoutSessionException::class);

        $service->confirm($customer, self::SESSION_ID);
    }

    public function testConfirmRunsOnceMoreWhenTheWebhookSynchronizedTheSubscriptionMeanwhile(): void
    {
        $gateway = $this->createStub(StripeGatewayInterface::class);
        $gateway->method('retrieveCheckoutSession')->willReturn($this->session([]));
        $gateway->method('retrieveSubscription')->willReturn(StripeSubscription::constructFrom(['id' => self::STRIPE_SUBSCRIPTION_ID]));
        $subscription = new Subscription();
        $subscriptionSynchronizer = $this->createMock(SubscriptionSynchronizer::class);
        $subscriptionSynchronizer->expects($this->exactly(2))
            ->method('synchronize')
            ->willReturnOnConsecutiveCalls(
                $this->throwException(new OptimisticLockException('Subscription changed meanwhile', null)),
                $subscription,
            );
        $entityManagers = $this->createMock(EntityManagerResetter::class);
        $entityManagers->expects($this->once())->method('openManagerFor')->with(Subscription::class);
        $service = $this->service($gateway, subscriptionSynchronizer: $subscriptionSynchronizer, entityManagers: $entityManagers);

        $confirmed = $service->confirm($this->customer(self::STRIPE_CUSTOMER_ID), self::SESSION_ID);

        $this->assertSame($subscription, $confirmed);
    }

    protected function service(
        StripeGatewayInterface $gateway,
        ?CustomerSynchronizer $customerSynchronizer = null,
        ?SubscriptionRepository $subscriptions = null,
        ?SubscriptionSynchronizer $subscriptionSynchronizer = null,
        ?EntityManagerResetter $entityManagers = null,
        ?SeatManager $seatManager = null,
    ): CheckoutService {
        return new CheckoutService(
            $gateway,
            $customerSynchronizer ?? $this->createStub(CustomerSynchronizer::class),
            $subscriptions ?? $this->subscriptions([]),
            $this->appScope(),
            $subscriptionSynchronizer ?? $this->createStub(SubscriptionSynchronizer::class),
            $entityManagers ?? $this->createStub(EntityManagerResetter::class),
            $seatManager ?? $this->seats(1),
        );
    }

    protected function seats(int $users): SeatManager
    {
        $seatManager = $this->createStub(SeatManager::class);
        $seatManager->method('countSeats')->willReturn($users);

        return $seatManager;
    }

    /**
     * Checkout session of the customer, completed, as Stripe returns it on the success page.
     *
     * @param array<string, mixed> $overrides
     */
    protected function session(array $overrides): Session
    {
        return Session::constructFrom($overrides + [
            'id' => self::SESSION_ID,
            'object' => 'checkout.session',
            'mode' => CheckoutService::MODE_SUBSCRIPTION,
            'status' => 'complete',
            'client_reference_id' => (string) self::CUSTOMER_ID,
            'customer' => self::STRIPE_CUSTOMER_ID,
            'metadata' => $this->expectedMetadata(),
            'subscription' => self::STRIPE_SUBSCRIPTION_ID,
        ]);
    }

    protected function appScope(): StripeAppScope
    {
        return new StripeAppScope(self::APP_ID);
    }

    /**
     * @return array<string, string>
     */
    protected function expectedMetadata(): array
    {
        return [
            CustomerSynchronizer::METADATA_CUSTOMER_ID => (string) self::CUSTOMER_ID,
            CheckoutService::METADATA_PLAN_CODE => self::PLAN_CODE,
            StripeAppScope::METADATA_APP => self::APP_ID,
        ];
    }

    /**
     * @param list<Subscription> $subscriptions
     */
    protected function subscriptions(array $subscriptions): SubscriptionRepository
    {
        $repository = $this->createStub(SubscriptionRepository::class);
        $repository->method('findAccessGrantingForCustomer')->willReturn($subscriptions);

        return $repository;
    }

    protected function customer(?string $stripeCustomerId): Customer
    {
        $customer = new Customer();
        $customer->setName(CustomerTest::CUSTOMER_NAME)->setStripeCustomerId($stripeCustomerId);
        (new ReflectionProperty(Customer::class, 'id'))->setValue($customer, self::CUSTOMER_ID);

        return $customer;
    }

    protected function plan(bool $active): Plan
    {
        $plan = new Plan();
        $plan
            ->setCode(self::PLAN_CODE)
            ->setLabel('Pro')
            ->setStripeProductId('prod_pro')
            ->setStripePriceId(self::STRIPE_PRICE_ID)
            ->setActive($active);

        return $plan;
    }
}
