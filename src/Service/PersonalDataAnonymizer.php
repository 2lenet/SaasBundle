<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Lle\SaasBundle\Contracts\CustomerInterface;
use Lle\SaasBundle\Dto\AnonymizeReport;
use Lle\SaasBundle\Entity\StripeApiCall;
use Lle\SaasBundle\Entity\StripeEvent;
use Lle\SaasBundle\Exception\CustomerStillSubscribedException;
use Lle\SaasBundle\Exception\UnknownCustomerReferenceException;
use Lle\SaasBundle\Repository\CustomerRepository;

/**
 * Right to erasure for one customer: the personal data of the Stripe journals (webhook payloads, parameters and
 * error messages of the API calls) is replaced by a marker, the technical data is kept (ids, types, statuses,
 * amounts, dates). Optionally, the local customer is anonymized and unlinked from Stripe.
 *
 * Not covered: the data kept by Stripe (delete the customer in Stripe), the users of the customer (entities of the
 * application), the log files and the backups.
 */
class PersonalDataAnonymizer
{
    public const ANONYMIZED = '[anonymized]';
    public const STRIPE_CUSTOMER_PREFIX = 'cus_';

    /**
     * Fields of the Stripe objects (customer, invoice, checkout session, payment...) holding personal data, at any
     * depth of a payload. Free texts ("description") are included: they may hold anything.
     */
    public const PERSONAL_FIELDS = [
        'name',
        'email',
        'phone',
        'address',
        'shipping',
        'description',
        'tax_ids',
        'billing_details',
        'customer_details',
        'customer_email',
        'customer_name',
        'customer_phone',
        'customer_address',
        'customer_shipping',
        'customer_tax_ids',
        'receipt_email',
    ];

    public function __construct(
        protected EntityManagerInterface $entityManager,
        protected CustomerRepository $customerRepository,
    ) {
    }

    /**
     * @param string $reference id of the local customer, or id of the Stripe customer ("cus_...")
     * @param bool $includeCustomer also anonymize the local customer and unlink it from Stripe
     *
     * @throws UnknownCustomerReferenceException
     * @throws CustomerStillSubscribedException
     */
    public function anonymize(string $reference, bool $includeCustomer, bool $dryRun): AnonymizeReport
    {
        [$customer, $stripeCustomerId] = $this->resolve($reference);
        if ($includeCustomer) {
            if ($customer === null) {
                throw new UnknownCustomerReferenceException($reference);
            }
            $this->assertNoRunningSubscription($customer);
        }

        $stripeEvents = 0;
        $stripeApiCalls = 0;
        if ($stripeCustomerId !== null) {
            foreach ($this->journal(StripeEvent::class, $stripeCustomerId) as $event) {
                ++$stripeEvents;
                if (!$dryRun) {
                    $event->setPayload($this->anonymizePayload($event->getPayload()));
                }
            }
            foreach ($this->journal(StripeApiCall::class, $stripeCustomerId) as $call) {
                ++$stripeApiCalls;
                if (!$dryRun) {
                    $this->anonymizeApiCall($call);
                }
            }
        }

        if ($includeCustomer && !$dryRun) {
            $customer->setName(self::ANONYMIZED)->setBillingEmail(null)->setStripeCustomerId(null);
        }
        if (!$dryRun) {
            $this->entityManager->flush();
        }

        return new AnonymizeReport($stripeCustomerId, $stripeEvents, $stripeApiCalls, $includeCustomer, $dryRun);
    }

    /**
     * @param array<mixed> $payload
     *
     * @return array<mixed>
     */
    public function anonymizePayload(array $payload): array
    {
        foreach ($payload as $key => $value) {
            if (in_array($key, self::PERSONAL_FIELDS, true)) {
                $payload[$key] = $value === null ? null : self::ANONYMIZED;
            } elseif (is_array($value)) {
                $payload[$key] = $this->anonymizePayload($value);
            }
        }

        return $payload;
    }

    protected function anonymizeApiCall(StripeApiCall $call): void
    {
        $requestPayload = $call->getRequestPayload();
        if ($requestPayload !== null) {
            $call->setRequestPayload($this->anonymizePayload($requestPayload));
        }
        // Stripe may repeat a parameter in its message ("Invalid email: ...")
        if ($call->getErrorMessage() !== null) {
            $call->setErrorMessage(self::ANONYMIZED);
        }
    }

    /**
     * @return array{0: CustomerInterface|null, 1: string|null}
     *
     * @throws UnknownCustomerReferenceException
     */
    protected function resolve(string $reference): array
    {
        if (str_starts_with($reference, self::STRIPE_CUSTOMER_PREFIX)) {
            return [$this->customerRepository->findOneByStripeCustomerId($reference), $reference];
        }

        $customer = ctype_digit($reference) ? $this->customerRepository->find((int) $reference) : null;
        if (!$customer instanceof CustomerInterface) {
            throw new UnknownCustomerReferenceException($reference);
        }

        return [$customer, $customer->getStripeCustomerId()];
    }

    /**
     * @throws CustomerStillSubscribedException
     */
    protected function assertNoRunningSubscription(CustomerInterface $customer): void
    {
        foreach ($customer->getSubscriptions() as $subscription) {
            if (!$subscription->getStatus()->isTerminal()) {
                throw new CustomerStillSubscribedException();
            }
        }
    }

    /**
     * @template T of StripeEvent|StripeApiCall
     *
     * @param class-string<T> $class
     *
     * @return iterable<T>
     */
    protected function journal(string $class, string $stripeCustomerId): iterable
    {
        /** @var iterable<T> $entries */
        $entries = $this->entityManager->createQueryBuilder()
            ->select('entry')
            ->from($class, 'entry')
            ->andWhere('entry.stripeCustomerId = :stripeCustomerId')
            ->setParameter('stripeCustomerId', $stripeCustomerId)
            ->getQuery()
            ->toIterable();

        return $entries;
    }
}
