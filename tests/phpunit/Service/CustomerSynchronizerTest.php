<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Tests\Service;

use Lle\SaasBundle\Entity\Customer;
use Lle\SaasBundle\Exception\CustomerNotPersistedException;
use Lle\SaasBundle\Service\CustomerSynchronizer;
use Lle\SaasBundle\Stripe\StripeAppScope;
use Lle\SaasBundle\Stripe\StripeGatewayInterface;
use Lle\SaasBundle\Tests\Entity\CustomerTest;
use Lle\SaasBundle\Tests\Repository\DatabaseTestCase;
use Stripe\Customer as StripeCustomer;
use Stripe\Exception\ApiConnectionException;

class CustomerSynchronizerTest extends DatabaseTestCase
{
    public const APP_ID = 'app_test';
    public const STRIPE_CUSTOMER_ID = 'cus_sync';
    public const BILLING_EMAIL = 'billing@acme.test';
    public const OTHER_STRIPE_CUSTOMER_ID = 'cus_other_request';
    public const NEW_BILLING_EMAIL = 'accounting@acme.test';

    public function testCreatesTheStripeCustomerWithStableParamsThenSetsItsNameAndEmail(): void
    {
        $customer = $this->givenCustomer();
        $customerId = (int) $customer->getId();
        $gateway = $this->createMock(StripeGatewayInterface::class);
        $gateway->expects($this->once())
            ->method('createCustomer')
            ->with(['metadata' => $this->expectedMetadata($customerId)], 'lle_saas_' . self::APP_ID . '_customer_create_' . $customerId)
            ->willReturn(StripeCustomer::constructFrom(['id' => self::STRIPE_CUSTOMER_ID]));
        $gateway->expects($this->once())
            ->method('updateCustomer')
            ->with(self::STRIPE_CUSTOMER_ID, $this->expectedParams($customerId))
            ->willReturn(StripeCustomer::constructFrom(['id' => self::STRIPE_CUSTOMER_ID]));

        $this->synchronizer($gateway)->synchronize($customer);

        $this->assertSame(self::STRIPE_CUSTOMER_ID, $customer->getStripeCustomerId());
        $this->assertSame(self::STRIPE_CUSTOMER_ID, $this->storedStripeCustomerId($customerId));
    }

    public function testCallsStripeWithoutHoldingATransaction(): void
    {
        $customer = $this->givenCustomer();
        $connection = $this->entityManager->getConnection();
        $transactionActive = null;
        $gateway = $this->createStub(StripeGatewayInterface::class);
        $gateway->method('createCustomer')->willReturnCallback(
            static function () use ($connection, &$transactionActive): StripeCustomer {
                $transactionActive = $connection->isTransactionActive();

                return StripeCustomer::constructFrom(['id' => self::STRIPE_CUSTOMER_ID]);
            },
        );

        $this->synchronizer($gateway)->synchronize($customer);

        $this->assertFalse($transactionActive);
    }

    public function testDoesNotFlushThePendingChangesOfTheApplication(): void
    {
        $customer = $this->givenCustomer();
        $customer->setName('Renamed, not flushed yet');
        $gateway = $this->createStub(StripeGatewayInterface::class);
        $gateway->method('createCustomer')->willReturn(StripeCustomer::constructFrom(['id' => self::STRIPE_CUSTOMER_ID]));

        $this->synchronizer($gateway)->synchronize($customer);

        $storedName = $this->entityManager->getConnection()->fetchOne('SELECT name FROM lle_saas_customer WHERE id = ?', [$customer->getId()]);
        $this->assertSame(CustomerTest::CUSTOMER_NAME, $storedName);
        $this->entityManager->flush();
        $this->assertSame(self::STRIPE_CUSTOMER_ID, $this->storedStripeCustomerId((int) $customer->getId()));
    }

    public function testReusesTheStripeCustomerStoredBeforeTheCall(): void
    {
        $customer = $this->givenCustomer();
        $this->storeStripeCustomerId((int) $customer->getId(), self::STRIPE_CUSTOMER_ID);
        $gateway = $this->createMock(StripeGatewayInterface::class);
        $gateway->expects($this->never())->method('createCustomer');
        $gateway->expects($this->once())->method('updateCustomer')->with(self::STRIPE_CUSTOMER_ID);

        $this->synchronizer($gateway)->synchronize($customer);

        $this->assertSame(self::STRIPE_CUSTOMER_ID, $customer->getStripeCustomerId());
    }

    public function testKeepsTheStripeCustomerStoredDuringTheCallByAnotherRequest(): void
    {
        $customer = $this->givenCustomer();
        $customerId = (int) $customer->getId();
        $gateway = $this->createMock(StripeGatewayInterface::class);
        $gateway->method('createCustomer')->willReturnCallback(
            function () use ($customerId): StripeCustomer {
                $this->storeStripeCustomerId($customerId, self::OTHER_STRIPE_CUSTOMER_ID);

                return StripeCustomer::constructFrom(['id' => self::STRIPE_CUSTOMER_ID]);
            },
        );
        $gateway->expects($this->once())->method('updateCustomer')->with(self::OTHER_STRIPE_CUSTOMER_ID);

        $this->synchronizer($gateway)->synchronize($customer);

        $this->assertSame(self::OTHER_STRIPE_CUSTOMER_ID, $customer->getStripeCustomerId());
        $this->assertSame(self::OTHER_STRIPE_CUSTOMER_ID, $this->storedStripeCustomerId($customerId));
    }

    public function testStripeFailureStoresNothing(): void
    {
        $customer = $this->givenCustomer();
        $gateway = $this->createStub(StripeGatewayInterface::class);
        $gateway->method('createCustomer')->willThrowException(new ApiConnectionException('Stripe unreachable'));
        $synchronizer = $this->synchronizer($gateway);

        $caught = null;
        try {
            $synchronizer->synchronize($customer);
        } catch (ApiConnectionException $exception) {
            $caught = $exception;
        }

        $this->assertNotNull($caught);
        $this->assertNull($customer->getStripeCustomerId());
        $this->assertNull($this->storedStripeCustomerId((int) $customer->getId()));
        $this->assertFalse($this->entityManager->getConnection()->isTransactionActive());
    }

    public function testUpdatesAnAlreadyLinkedStripeCustomer(): void
    {
        $customer = $this->givenCustomer();
        $customer->setStripeCustomerId(self::STRIPE_CUSTOMER_ID);
        $gateway = $this->createMock(StripeGatewayInterface::class);
        $gateway->expects($this->never())->method('createCustomer');
        $gateway->expects($this->once())
            ->method('updateCustomer')
            ->with(self::STRIPE_CUSTOMER_ID, $this->expectedParams((int) $customer->getId()))
            ->willReturn(StripeCustomer::constructFrom(['id' => self::STRIPE_CUSTOMER_ID]));

        $this->synchronizer($gateway)->synchronize($customer);
    }

    public function testRefusesACustomerNotYetPersisted(): void
    {
        $customer = (new Customer())->setName(CustomerTest::CUSTOMER_NAME);
        $gateway = $this->createMock(StripeGatewayInterface::class);
        $gateway->expects($this->never())->method('createCustomer');
        $synchronizer = $this->synchronizer($gateway);

        $this->expectException(CustomerNotPersistedException::class);

        $synchronizer->synchronize($customer);
    }

    public function testPullFromStripeCopiesTheBillingEmailOfTheStripeCustomer(): void
    {
        $customer = $this->givenCustomer();
        $customer->setStripeCustomerId(self::STRIPE_CUSTOMER_ID);
        $gateway = $this->createMock(StripeGatewayInterface::class);
        $gateway->expects($this->once())
            ->method('retrieveCustomer')
            ->with(self::STRIPE_CUSTOMER_ID)
            ->willReturn(StripeCustomer::constructFrom(['id' => self::STRIPE_CUSTOMER_ID, 'email' => self::NEW_BILLING_EMAIL]));

        $this->synchronizer($gateway)->pullFromStripe($customer);

        $this->assertSame(self::NEW_BILLING_EMAIL, $customer->getBillingEmail());
        $this->assertSame(CustomerTest::CUSTOMER_NAME, $customer->getName());
    }

    public function testPullFromStripeUnlinksADeletedStripeCustomer(): void
    {
        $customer = $this->givenCustomer();
        $customer->setStripeCustomerId(self::STRIPE_CUSTOMER_ID);
        $gateway = $this->createStub(StripeGatewayInterface::class);
        $gateway->method('retrieveCustomer')->willReturn(StripeCustomer::constructFrom(['id' => self::STRIPE_CUSTOMER_ID, 'deleted' => true]));

        $this->synchronizer($gateway)->pullFromStripe($customer);

        $this->assertNull($customer->getStripeCustomerId());
        $this->assertSame(self::BILLING_EMAIL, $customer->getBillingEmail());
    }

    public function testPullFromStripeIgnoresACustomerNotLinkedToStripe(): void
    {
        $customer = $this->givenCustomer();
        $gateway = $this->createMock(StripeGatewayInterface::class);
        $gateway->expects($this->never())->method('retrieveCustomer');

        $this->synchronizer($gateway)->pullFromStripe($customer);

        $this->assertNull($customer->getStripeCustomerId());
    }

    protected function synchronizer(StripeGatewayInterface $gateway): CustomerSynchronizer
    {
        return new CustomerSynchronizer($gateway, $this->entityManager, new StripeAppScope(self::APP_ID));
    }

    protected function givenCustomer(): Customer
    {
        $customer = new Customer();
        $customer->setName(CustomerTest::CUSTOMER_NAME)->setBillingEmail(self::BILLING_EMAIL);
        $this->entityManager->persist($customer);
        $this->entityManager->flush();

        return $customer;
    }

    protected function storedStripeCustomerId(int $customerId): ?string
    {
        $value = $this->entityManager->getConnection()->fetchOne('SELECT stripe_customer_id FROM lle_saas_customer WHERE id = ?', [$customerId]);

        return is_string($value) ? $value : null;
    }

    protected function storeStripeCustomerId(int $customerId, string $stripeCustomerId): void
    {
        $this->entityManager->getConnection()->update('lle_saas_customer', ['stripe_customer_id' => $stripeCustomerId], ['id' => $customerId]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function expectedParams(int $customerId): array
    {
        return [
            'name' => CustomerTest::CUSTOMER_NAME,
            'email' => self::BILLING_EMAIL,
            'metadata' => $this->expectedMetadata($customerId),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function expectedMetadata(int $customerId): array
    {
        return [
            CustomerSynchronizer::METADATA_CUSTOMER_ID => (string) $customerId,
            StripeAppScope::METADATA_APP => self::APP_ID,
        ];
    }
}
