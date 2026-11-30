<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Tests\Service;

use Lle\SaasBundle\Entity\Customer;
use Lle\SaasBundle\Entity\Plan;
use Lle\SaasBundle\Entity\Subscription;
use Lle\SaasBundle\Enum\SubscriptionStatus;
use Lle\SaasBundle\Exception\SeatLimitReachedException;
use Lle\SaasBundle\Repository\SubscriptionRepository;
use Lle\SaasBundle\Service\SeatManager;
use Lle\SaasBundle\Service\SubscriptionSynchronizer;
use Lle\SaasBundle\Stripe\StripeGatewayInterface;
use Lle\SaasBundle\Tests\Entity\CustomerTest;
use Lle\SaasBundle\Tests\Fixtures\Entity\User;
use Lle\SaasBundle\Tests\Fixtures\Stripe\StripeEventPayload;
use Lle\SaasBundle\Tests\Repository\DatabaseTestCase;
use Stripe\Subscription as StripeSubscription;

class SeatManagerTest extends DatabaseTestCase
{
    public const PLAN_CODE = 'team';

    protected int $userCount = 0;

    public function testCountsTheUsersOfTheCustomerOnly(): void
    {
        $customer = $this->givenCustomer(3);
        $this->givenCustomer(2);

        $seats = $this->manager()->countSeats($customer);

        $this->assertSame(3, $seats);
    }

    public function testLimitComesFromThePlanOfTheRunningSubscription(): void
    {
        $customer = $this->givenCustomer(1);
        $this->givenSubscription($customer, perSeat: true, maxSeats: 2, quantity: 1);
        $manager = $this->manager();

        $this->assertSame(2, $manager->getMaxSeats($customer));
        $this->assertTrue($manager->canAddSeats($customer));
        $this->assertFalse($manager->canAddSeats($customer, 2));
    }

    public function testNoLimitWithoutLimitOnThePlanOrWithoutSubscription(): void
    {
        $unlimited = $this->givenCustomer(5);
        $this->givenSubscription($unlimited, perSeat: true, maxSeats: null, quantity: 5);
        $unsubscribed = $this->givenCustomer(5);
        $manager = $this->manager();

        $this->assertNull($manager->getMaxSeats($unlimited));
        $this->assertTrue($manager->canAddSeats($unlimited, 100));
        $this->assertNull($manager->getMaxSeats($unsubscribed));
        $this->assertTrue($manager->canAddSeats($unsubscribed));
    }

    public function testAddingASeatBeyondTheLimitIsRefused(): void
    {
        $customer = $this->givenCustomer(2);
        $this->givenSubscription($customer, perSeat: true, maxSeats: 2, quantity: 2);
        $manager = $this->manager();

        $caught = null;
        try {
            $manager->assertCanAddSeats($customer);
        } catch (SeatLimitReachedException $exception) {
            $caught = $exception;
        }

        $this->assertNotNull($caught);
        $this->assertSame(2, $caught->getMaxSeats());
        $this->assertSame(3, $caught->getRequestedSeats());
    }

    public function testSynchronizeSetsTheQuantityOfThePerSeatSubscriptionInStripe(): void
    {
        $customer = $this->givenCustomer(3);
        $this->givenSubscription($customer, perSeat: true, maxSeats: null, quantity: 1);
        $gateway = $this->createMock(StripeGatewayInterface::class);
        $gateway->method('retrieveSubscription')->willReturn($this->stripeSubscription(1));
        $gateway->expects($this->once())
            ->method('updateSubscription')
            ->with(StripeEventPayload::SUBSCRIPTION_ID, [
                'items' => [['id' => 'si_1', 'quantity' => 3]],
                'proration_behavior' => SeatManager::PRORATION_CREATE,
            ])
            ->willReturn($this->stripeSubscription(3));

        $subscription = $this->manager($gateway)->synchronize($customer);

        $this->assertSame(3, $subscription?->getQuantity());
        $this->entityManager->clear();
        $stored = $this->service(SubscriptionRepository::class)->findOneByStripeSubscriptionId(StripeEventPayload::SUBSCRIPTION_ID);
        $this->assertSame(3, $stored?->getQuantity());
    }

    public function testSynchronizeBillsOneSeatAtLeast(): void
    {
        $customer = $this->givenCustomer(0);
        $this->givenSubscription($customer, perSeat: true, maxSeats: null, quantity: 2);
        $gateway = $this->createMock(StripeGatewayInterface::class);
        $gateway->method('retrieveSubscription')->willReturn($this->stripeSubscription(2));
        $gateway->expects($this->once())
            ->method('updateSubscription')
            ->with(StripeEventPayload::SUBSCRIPTION_ID, $this->callback(static fn (array $params): bool => $params['items'][0]['quantity'] === 1))
            ->willReturn($this->stripeSubscription(1));

        $this->manager($gateway)->synchronize($customer);
    }

    public function testSynchronizeChangesNothingWhenStripeAlreadyHasTheQuantity(): void
    {
        $customer = $this->givenCustomer(2);
        $this->givenSubscription($customer, perSeat: true, maxSeats: null, quantity: 1);
        $gateway = $this->createMock(StripeGatewayInterface::class);
        $gateway->method('retrieveSubscription')->willReturn($this->stripeSubscription(2));
        $gateway->expects($this->never())->method('updateSubscription');

        $subscription = $this->manager($gateway)->synchronize($customer);

        $this->assertSame(2, $subscription?->getQuantity());
    }

    public function testSynchronizeIgnoresAPlanNotBilledPerSeat(): void
    {
        $customer = $this->givenCustomer(4);
        $this->givenSubscription($customer, perSeat: false, maxSeats: 10, quantity: 1);
        $gateway = $this->createMock(StripeGatewayInterface::class);
        $gateway->expects($this->never())->method('retrieveSubscription');
        $gateway->expects($this->never())->method('updateSubscription');

        $subscription = $this->manager($gateway)->synchronize($customer);

        $this->assertNull($subscription);
    }

    protected function manager(?StripeGatewayInterface $gateway = null): SeatManager
    {
        return new SeatManager(
            $this->service(SubscriptionRepository::class),
            $this->entityManager,
            $gateway ?? $this->createStub(StripeGatewayInterface::class),
            $this->service(SubscriptionSynchronizer::class),
            SeatManager::PRORATION_CREATE,
        );
    }

    protected function givenCustomer(int $users): Customer
    {
        $customer = (new Customer())->setName(CustomerTest::CUSTOMER_NAME);
        $this->entityManager->persist($customer);
        for ($index = 0; $index < $users; ++$index) {
            ++$this->userCount;
            $user = new User('user' . $this->userCount . '@acme.test');
            $user->setCustomer($customer);
            $this->entityManager->persist($user);
        }
        $this->entityManager->flush();

        return $customer;
    }

    protected function givenSubscription(Customer $customer, bool $perSeat, ?int $maxSeats, int $quantity): void
    {
        $customer->setStripeCustomerId(StripeEventPayload::STRIPE_CUSTOMER_ID);
        $plan = (new Plan())
            ->setCode(self::PLAN_CODE)
            ->setLabel('Team')
            ->setStripeProductId('prod_team')
            ->setStripePriceId(StripeEventPayload::STRIPE_PRICE_ID)
            ->setPerSeat($perSeat)
            ->setMaxSeats($maxSeats);
        $subscription = (new Subscription())
            ->setCustomer($customer)
            ->setPlan($plan)
            ->setStripeSubscriptionId(StripeEventPayload::SUBSCRIPTION_ID)
            ->setStripePriceId(StripeEventPayload::STRIPE_PRICE_ID)
            ->setStatus(SubscriptionStatus::Active)
            ->setQuantity($quantity);
        $this->entityManager->persist($plan);
        $this->entityManager->persist($subscription);
        $this->entityManager->flush();
    }

    protected function stripeSubscription(int $quantity): StripeSubscription
    {
        $payload = StripeEventPayload::subscription();
        $payload['items']['data'][0]['quantity'] = $quantity;

        return StripeSubscription::constructFrom($payload);
    }
}
