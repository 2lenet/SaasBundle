<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Tests\Crudit;

use Lle\CruditBundle\Contracts\DatasourceInterface;
use Lle\CruditBundle\Datasource\DatasourceFilter;
use Lle\CruditBundle\Datasource\DatasourceParams;
use Lle\CruditBundle\Filter\FilterState;
use Lle\SaasBundle\Crudit\Datasource\AbstractCustomerJournalDatasource;
use Lle\SaasBundle\Crudit\Datasource\StripeApiCallDatasource;
use Lle\SaasBundle\Crudit\Datasource\StripeEventDatasource;
use Lle\SaasBundle\Entity\Customer;
use Lle\SaasBundle\Entity\StripeApiCall;
use Lle\SaasBundle\Entity\StripeEvent;
use Lle\SaasBundle\Tests\Entity\CustomerTest;
use Lle\SaasBundle\Tests\Repository\DatabaseTestCase;

/**
 * Tabs of the customer screen: the journals hold the Stripe customer id, the sublist filters on the local customer id.
 */
class CustomerJournalDatasourceTest extends DatabaseTestCase
{
    public const STRIPE_CUSTOMER_ID = 'cus_journal';
    public const OTHER_STRIPE_CUSTOMER_ID = 'cus_other_journal';

    public function testWebhooksOfTheCustomerAreListedByItsLocalId(): void
    {
        $customer = $this->givenCustomers();
        $this->persistAndFlush(
            $this->event('evt_1', self::STRIPE_CUSTOMER_ID),
            $this->event('evt_2', self::OTHER_STRIPE_CUSTOMER_ID),
            $this->event('evt_3', null),
        );
        $datasource = new StripeEventDatasource($this->entityManager, $this->createStub(FilterState::class));

        $listed = $this->listFor($datasource, $customer);

        $this->assertCount(1, $listed);
        $this->assertInstanceOf(StripeEvent::class, $listed[0]);
        $this->assertSame('evt_1', $listed[0]->getStripeEventId());
        $this->assertSame(1, $datasource->count($this->paramsFor($customer)));
    }

    public function testApiCallsOfTheCustomerAreListedByItsLocalId(): void
    {
        $customer = $this->givenCustomers();
        $this->persistAndFlush(
            (new StripeApiCall())->setOperation('customers.update')->setStripeCustomerId(self::STRIPE_CUSTOMER_ID),
            (new StripeApiCall())->setOperation('customers.update')->setStripeCustomerId(self::OTHER_STRIPE_CUSTOMER_ID),
        );
        $datasource = new StripeApiCallDatasource($this->entityManager, $this->createStub(FilterState::class));

        $listed = $this->listFor($datasource, $customer);

        $this->assertCount(1, $listed);
        $this->assertInstanceOf(StripeApiCall::class, $listed[0]);
        $this->assertSame(self::STRIPE_CUSTOMER_ID, $listed[0]->getStripeCustomerId());
    }

    protected function givenCustomers(): Customer
    {
        $customer = (new Customer())->setName(CustomerTest::CUSTOMER_NAME)->setStripeCustomerId(self::STRIPE_CUSTOMER_ID);
        $other = (new Customer())->setName('Other')->setStripeCustomerId(self::OTHER_STRIPE_CUSTOMER_ID);
        $this->entityManager->persist($customer);
        $this->entityManager->persist($other);
        $this->entityManager->flush();

        return $customer;
    }

    /**
     * @return list<object>
     */
    protected function listFor(DatasourceInterface $datasource, Customer $customer): array
    {
        $listed = [];
        foreach ($datasource->list($this->paramsFor($customer)) as $resource) {
            $listed[] = $resource;
        }

        return $listed;
    }

    /**
     * Filter set by a Crudit sublist on the field "customer" with the id of the shown resource.
     */
    protected function paramsFor(Customer $customer): DatasourceParams
    {
        $filter = new DatasourceFilter(AbstractCustomerJournalDatasource::CUSTOMER_FIELD, (string) $customer->getId());
        $filter->setOperator('IN');

        return new DatasourceParams(filters: [$filter]);
    }

    protected function event(string $stripeEventId, ?string $stripeCustomerId): StripeEvent
    {
        return (new StripeEvent())
            ->setStripeEventId($stripeEventId)
            ->setType('customer.updated')
            ->setStripeCustomerId($stripeCustomerId)
            ->setPayload([]);
    }
}
