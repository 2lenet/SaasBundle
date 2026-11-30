<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Tests\Service;

use Lle\SaasBundle\Entity\Customer;
use Lle\SaasBundle\Entity\StripeApiCall;
use Lle\SaasBundle\Entity\StripeEvent;
use Lle\SaasBundle\Entity\Subscription;
use Lle\SaasBundle\Enum\SubscriptionStatus;
use Lle\SaasBundle\Exception\CustomerStillSubscribedException;
use Lle\SaasBundle\Exception\UnknownCustomerReferenceException;
use Lle\SaasBundle\Repository\CustomerRepository;
use Lle\SaasBundle\Service\PersonalDataAnonymizer;
use Lle\SaasBundle\Tests\Repository\DatabaseTestCase;

class PersonalDataAnonymizerTest extends DatabaseTestCase
{
    public const STRIPE_CUSTOMER_ID = 'cus_erased';
    public const OTHER_STRIPE_CUSTOMER_ID = 'cus_kept';
    public const EMAIL = 'jane@acme.test';

    public function testPersonalDataOfTheStripeObjectsIsReplacedAndTheRestKept(): void
    {
        $payload = [
            'id' => 'evt_1',
            'type' => 'invoice.paid',
            'data' => ['object' => [
                'id' => 'in_1',
                'object' => 'invoice',
                'customer' => self::STRIPE_CUSTOMER_ID,
                'customer_email' => self::EMAIL,
                'customer_name' => 'Jane Doe',
                'customer_address' => ['line1' => '1 rue de la Paix', 'city' => 'Paris'],
                'customer_phone' => null,
                'amount_paid' => 1900,
                'metadata' => ['lle_saas_customer_id' => '7'],
                'lines' => ['data' => [['id' => 'il_1', 'amount' => 1900]]],
            ]],
        ];

        $anonymized = $this->anonymizer()->anonymizePayload($payload);

        $object = $anonymized['data']['object'];
        $this->assertSame(PersonalDataAnonymizer::ANONYMIZED, $object['customer_email']);
        $this->assertSame(PersonalDataAnonymizer::ANONYMIZED, $object['customer_name']);
        $this->assertSame(PersonalDataAnonymizer::ANONYMIZED, $object['customer_address']);
        $this->assertNull($object['customer_phone']);
        $this->assertSame(self::STRIPE_CUSTOMER_ID, $object['customer']);
        $this->assertSame(1900, $object['amount_paid']);
        $this->assertSame(['lle_saas_customer_id' => '7'], $object['metadata']);
        $this->assertSame([['id' => 'il_1', 'amount' => 1900]], $object['lines']['data']);
        $this->assertSame('invoice.paid', $anonymized['type']);
    }

    public function testNestedCustomerDetailsAreReplaced(): void
    {
        $payload = ['object' => 'checkout.session', 'customer_details' => ['email' => self::EMAIL, 'name' => 'Jane Doe', 'address' => null]];

        $anonymized = $this->anonymizer()->anonymizePayload($payload);

        $this->assertSame(PersonalDataAnonymizer::ANONYMIZED, $anonymized['customer_details']);
        $this->assertSame('checkout.session', $anonymized['object']);
    }

    public function testJournalsOfTheStripeCustomerOnlyAreAnonymized(): void
    {
        $this->persistAndFlush(
            $this->event('evt_erased', self::STRIPE_CUSTOMER_ID),
            $this->event('evt_kept', self::OTHER_STRIPE_CUSTOMER_ID),
            $this->apiCall(self::STRIPE_CUSTOMER_ID),
            $this->apiCall(self::OTHER_STRIPE_CUSTOMER_ID),
        );

        $report = $this->anonymizer()->anonymize(self::STRIPE_CUSTOMER_ID, false, false);

        $this->assertSame(1, $report->getStripeEvents());
        $this->assertSame(1, $report->getStripeApiCalls());
        $this->assertFalse($report->isCustomerAnonymized());
        $this->entityManager->clear();
        $events = $this->eventsByStripeCustomer();
        $this->assertSame(PersonalDataAnonymizer::ANONYMIZED, $events[self::STRIPE_CUSTOMER_ID]['data']['object']['email']);
        $this->assertSame(self::EMAIL, $events[self::OTHER_STRIPE_CUSTOMER_ID]['data']['object']['email']);
        $calls = $this->callsByStripeCustomer();
        $this->assertSame(PersonalDataAnonymizer::ANONYMIZED, $calls[self::STRIPE_CUSTOMER_ID]->getRequestPayload()['email'] ?? null);
        $this->assertSame(PersonalDataAnonymizer::ANONYMIZED, $calls[self::STRIPE_CUSTOMER_ID]->getErrorMessage());
        $this->assertSame(self::EMAIL, $calls[self::OTHER_STRIPE_CUSTOMER_ID]->getRequestPayload()['email'] ?? null);
    }

    public function testDryRunCountsWithoutChangingAnything(): void
    {
        $customer = $this->givenCustomer();
        $this->persistAndFlush($this->event('evt_erased', self::STRIPE_CUSTOMER_ID), $this->apiCall(self::STRIPE_CUSTOMER_ID));

        $report = $this->anonymizer()->anonymize((string) $customer->getId(), true, true);

        $this->assertSame(1, $report->getStripeEvents());
        $this->assertSame(1, $report->getStripeApiCalls());
        $this->assertTrue($report->isCustomerAnonymized());
        $this->assertTrue($report->isDryRun());
        $this->entityManager->clear();
        $this->assertSame(self::EMAIL, $this->eventsByStripeCustomer()[self::STRIPE_CUSTOMER_ID]['data']['object']['email']);
        $this->assertSame(self::EMAIL, $this->service(CustomerRepository::class)->find($customer->getId())?->getBillingEmail());
    }

    public function testLocalCustomerIsAnonymizedAndUnlinkedOnRequest(): void
    {
        $customer = $this->givenCustomer();
        $this->persistAndFlush($this->event('evt_erased', self::STRIPE_CUSTOMER_ID));

        $report = $this->anonymizer()->anonymize((string) $customer->getId(), true, false);

        $this->assertSame(1, $report->getStripeEvents());
        $this->assertTrue($report->isCustomerAnonymized());
        $this->entityManager->clear();
        $stored = $this->service(CustomerRepository::class)->find($customer->getId());
        $this->assertNotNull($stored);
        $this->assertSame(PersonalDataAnonymizer::ANONYMIZED, $stored->getName());
        $this->assertNull($stored->getBillingEmail());
        $this->assertNull($stored->getStripeCustomerId());
    }

    public function testCustomerStillSubscribedIsNotAnonymized(): void
    {
        $customer = $this->givenCustomer();
        $subscription = (new Subscription())->setCustomer($customer)->setStripeSubscriptionId('sub_running')->setStatus(SubscriptionStatus::PastDue);
        $this->persistAndFlush($subscription);
        $anonymizer = $this->anonymizer();
        $reference = (string) $customer->getId();

        $this->expectException(CustomerStillSubscribedException::class);

        $anonymizer->anonymize($reference, true, false);
    }

    public function testUnknownLocalCustomerIsRefused(): void
    {
        $anonymizer = $this->anonymizer();

        $this->expectException(UnknownCustomerReferenceException::class);

        $anonymizer->anonymize('999', false, false);
    }

    protected function anonymizer(): PersonalDataAnonymizer
    {
        return new PersonalDataAnonymizer($this->entityManager, $this->service(CustomerRepository::class));
    }

    protected function givenCustomer(): Customer
    {
        $customer = (new Customer())->setName('Jane Doe')->setBillingEmail(self::EMAIL)->setStripeCustomerId(self::STRIPE_CUSTOMER_ID);
        $this->entityManager->persist($customer);
        $this->entityManager->flush();

        return $customer;
    }

    protected function event(string $stripeEventId, string $stripeCustomerId): StripeEvent
    {
        return (new StripeEvent())
            ->setStripeEventId($stripeEventId)
            ->setType('customer.updated')
            ->setStripeCustomerId($stripeCustomerId)
            ->setPayload([
                'id' => $stripeEventId,
                'data' => ['object' => ['id' => $stripeCustomerId, 'object' => 'customer', 'name' => 'Jane Doe', 'email' => self::EMAIL]],
            ]);
    }

    protected function apiCall(string $stripeCustomerId): StripeApiCall
    {
        return (new StripeApiCall())
            ->setOperation('customers.update')
            ->setStripeCustomerId($stripeCustomerId)
            ->setRequestPayload(['name' => 'Jane Doe', 'email' => self::EMAIL])
            ->setSuccess(false)
            ->setErrorMessage('Invalid email: ' . self::EMAIL);
    }

    /**
     * @return array<string, array<string, mixed>> payload by Stripe customer
     */
    protected function eventsByStripeCustomer(): array
    {
        $payloads = [];
        foreach ($this->entityManager->getRepository(StripeEvent::class)->findAll() as $event) {
            $payloads[(string) $event->getStripeCustomerId()] = $event->getPayload();
        }

        return $payloads;
    }

    /**
     * @return array<string, StripeApiCall>
     */
    protected function callsByStripeCustomer(): array
    {
        $calls = [];
        foreach ($this->entityManager->getRepository(StripeApiCall::class)->findAll() as $call) {
            $calls[(string) $call->getStripeCustomerId()] = $call;
        }

        return $calls;
    }
}
