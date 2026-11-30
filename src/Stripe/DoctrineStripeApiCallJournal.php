<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Stripe;

use Doctrine\ORM\EntityManagerInterface;
use Lle\SaasBundle\Entity\StripeApiCall;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Throwable;

/**
 * Writes the journal with a direct insert rather than persist()/flush(): flushing here would also write the pending
 * changes of the application in the middle of its own work.
 *
 * While a transaction is open, the entries are kept and written once it is over (release(), called by the bundle
 * after its own transactions, and at the end of the request / command): an entry written inside the transaction
 * would be lost on rollback, and on PostgreSQL a failing insert would abort the whole transaction.
 *
 * Columns and types come from the Doctrine metadata, so the naming strategy of the application is respected.
 * A failing insert is logged and skipped: the journal never breaks the caller, and the other entries are written.
 *
 * @internal not part of the public API of the bundle: may change without notice
 */
#[WithMonologChannel(StripeApiCallRecorder::LOG_CHANNEL)]
class DoctrineStripeApiCallJournal implements StripeApiCallJournalInterface, EventSubscriberInterface
{
    /** @var list<StripeApiCall> */
    protected array $pending = [];

    public function __construct(
        protected EntityManagerInterface $entityManager,
        protected LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::TERMINATE => 'release',
            ConsoleEvents::TERMINATE => 'release',
        ];
    }

    public function write(StripeApiCall $call): void
    {
        $this->pending[] = $call;
        $this->release();
    }

    public function release(): void
    {
        $connection = $this->entityManager->getConnection();
        if ($connection->isTransactionActive()) {
            return;
        }

        $pending = $this->pending;
        $this->pending = [];
        foreach ($pending as $call) {
            try {
                $this->insert($call);
            } catch (Throwable $exception) {
                $this->logger->warning(
                    'Stripe API call ' . $call->getOperation() . ' could not be journaled: ' . $exception->getMessage(),
                    ['exception' => $exception, 'stripe_request_id' => $call->getStripeRequestId()],
                );
            }
        }
    }

    protected function insert(StripeApiCall $call): void
    {
        $metadata = $this->entityManager->getClassMetadata(StripeApiCall::class);

        $data = [];
        $types = [];
        foreach ($metadata->getFieldNames() as $field) {
            if ($metadata->isIdentifier($field)) {
                continue;
            }
            $column = $metadata->getColumnName($field);
            $data[$column] = $metadata->getFieldValue($call, $field);
            $types[$column] = $metadata->getTypeOfField($field) ?? '';
        }

        $this->entityManager->getConnection()->insert($metadata->getTableName(), $data, $types);
    }
}
