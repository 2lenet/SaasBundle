<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Lle\SaasBundle\Contracts\CustomerInterface;
use Lle\SaasBundle\Exception\CustomerNotPersistedException;
use Lle\SaasBundle\Stripe\StripeAppScope;
use Lle\SaasBundle\Stripe\StripeGatewayInterface;
use Lle\SaasBundle\Stripe\StripeObjects;
use Stripe\Exception\ApiErrorException;

/**
 * Creates or updates the Stripe customer matching a local customer, or reads back what Stripe owns (pullFromStripe).
 *
 * Creation is safe against a double submit (two tabs, double click) without holding a transaction or a lock during
 * the Stripe call:
 *  - the idempotency key is derived from the local id, and the creation only sends stable params (metadata): a
 *    retried creation gets the same Stripe customer for 24 h, even if the name or email changed meanwhile (the same
 *    key with different params would be refused by Stripe); the name and email are set by an update right after;
 *  - the Stripe id is stored only if none is yet (conditional update): a concurrent request keeps the id stored first.
 * The Stripe id is written with a targeted update, without flushing the pending changes of the application.
 */
class CustomerSynchronizer
{
    /** Metadata set on the Stripe customer to find the local customer back. */
    public const METADATA_CUSTOMER_ID = 'lle_saas_customer_id';
    public const IDEMPOTENCY_KEY_FORMAT = 'lle_saas_%s_customer_create_%d';

    public function __construct(
        protected StripeGatewayInterface $gateway,
        protected EntityManagerInterface $entityManager,
        protected StripeAppScope $appScope,
    ) {
    }

    /**
     * @throws CustomerNotPersistedException
     * @throws ApiErrorException
     */
    public function synchronize(CustomerInterface $customer): void
    {
        $customerId = $customer->getId();
        if ($customerId === null) {
            throw new CustomerNotPersistedException();
        }

        $stripeCustomerId = $customer->getStripeCustomerId()
            ?? $this->storedStripeCustomerId($customer, $customerId)
            ?? $this->create($customer, $customerId);
        $customer->setStripeCustomerId($stripeCustomerId);

        $this->gateway->updateCustomer($stripeCustomerId, $this->params($customer, $customerId));
    }

    /**
     * Reads the Stripe customer and copies what Stripe owns: the billing email (changed in the customer portal), or
     * the unlink of a Stripe customer deleted meanwhile. The name belongs to the application and is not copied.
     * Flushed.
     *
     * @throws ApiErrorException
     */
    public function pullFromStripe(CustomerInterface $customer): void
    {
        $stripeCustomerId = $customer->getStripeCustomerId();
        if ($stripeCustomerId === null) {
            return;
        }

        $stripeCustomer = $this->gateway->retrieveCustomer($stripeCustomerId);
        if (StripeObjects::isDeleted($stripeCustomer)) {
            $customer->setStripeCustomerId(null);
        } elseif ($stripeCustomer->email !== null && $stripeCustomer->email !== '') {
            $customer->setBillingEmail($stripeCustomer->email);
        }
        $this->entityManager->flush();
    }

    /**
     * @return string the Stripe id stored for the customer: the one created here, or the one stored meanwhile by a
     *                concurrent request
     *
     * @throws ApiErrorException
     */
    protected function create(CustomerInterface $customer, int $customerId): string
    {
        $stripeCustomerId = $this->gateway->createCustomer(
            ['metadata' => $this->metadata($customerId)],
            sprintf(self::IDEMPOTENCY_KEY_FORMAT, $this->appScope->getAppId(), $customerId),
        )->id;

        $metadata = $this->entityManager->getClassMetadata($customer::class);
        $column = $metadata->getColumnName('stripeCustomerId');
        $stored = $this->entityManager->getConnection()->executeStatement(
            sprintf(
                'UPDATE %1$s SET %2$s = :stripeCustomerId WHERE %3$s = :id AND %2$s IS NULL',
                $metadata->getTableName(),
                $column,
                $metadata->getSingleIdentifierColumnName(),
            ),
            ['stripeCustomerId' => $stripeCustomerId, 'id' => $customerId],
        );
        if ($stored === 1) {
            return $stripeCustomerId;
        }

        return $this->storedStripeCustomerId($customer, $customerId) ?? $stripeCustomerId;
    }

    protected function storedStripeCustomerId(CustomerInterface $customer, int $customerId): ?string
    {
        $stripeCustomerId = $this->entityManager->createQueryBuilder()
            ->select('customer.stripeCustomerId')
            ->from($customer::class, 'customer')
            ->andWhere('customer.id = :id')
            ->setParameter('id', $customerId)
            ->getQuery()
            ->getSingleScalarResult();

        return is_string($stripeCustomerId) && $stripeCustomerId !== '' ? $stripeCustomerId : null;
    }

    /**
     * @return array<string, mixed>
     */
    protected function params(CustomerInterface $customer, int $customerId): array
    {
        return [
            'name' => (string) $customer->getName(),
            'email' => $customer->getBillingEmail(),
            'metadata' => $this->metadata($customerId),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function metadata(int $customerId): array
    {
        return [self::METADATA_CUSTOMER_ID => (string) $customerId] + $this->appScope->metadata();
    }
}
