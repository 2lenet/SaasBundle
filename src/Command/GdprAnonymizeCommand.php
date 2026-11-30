<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Command;

use Lle\SaasBundle\Exception\CustomerStillSubscribedException;
use Lle\SaasBundle\Exception\UnknownCustomerReferenceException;
use Lle\SaasBundle\Service\PersonalDataAnonymizer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal not part of the public API of the bundle: may change without notice
 */
#[AsCommand(name: self::NAME, description: 'Anonymizes the personal data of a customer in the Stripe journals (right to erasure)')]
class GdprAnonymizeCommand extends Command
{
    public const NAME = 'lle:saas:gdpr:anonymize';
    public const ARGUMENT_CUSTOMER = 'customer';
    public const OPTION_CUSTOMER = 'customer';
    public const OPTION_DRY_RUN = 'dry-run';

    public function __construct(
        protected PersonalDataAnonymizer $anonymizer,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument(self::ARGUMENT_CUSTOMER, InputArgument::REQUIRED, 'Id of the local customer, or of the Stripe customer ("cus_...")')
            ->addOption(self::OPTION_CUSTOMER, null, InputOption::VALUE_NONE, 'Also anonymize the local customer and unlink it from Stripe')
            ->addOption(self::OPTION_DRY_RUN, null, InputOption::VALUE_NONE, 'Count what would be anonymized, change nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $reference = (string) $input->getArgument(self::ARGUMENT_CUSTOMER);
        $includeCustomer = $input->getOption(self::OPTION_CUSTOMER) === true;
        $dryRun = $input->getOption(self::OPTION_DRY_RUN) === true;

        // asked when interactive only (like doctrine:migrations:migrate): -n runs it at once
        $question = 'Anonymize the personal data of the customer "' . $reference . '"? This cannot be undone.';
        if (!$dryRun && $input->isInteractive() && !$io->confirm($question, false)) {
            return Command::FAILURE;
        }

        try {
            $report = $this->anonymizer->anonymize($reference, $includeCustomer, $dryRun);
        } catch (UnknownCustomerReferenceException $exception) {
            $io->error($exception->getMessage());

            return Command::INVALID;
        } catch (CustomerStillSubscribedException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $message = sprintf(
            '%s: %d webhook event(s) and %d API call(s) of the Stripe customer %s%s.',
            $report->isDryRun() ? 'Dry run, to anonymize' : 'Anonymized',
            $report->getStripeEvents(),
            $report->getStripeApiCalls(),
            $report->getStripeCustomerId() ?? '(none)',
            $report->isCustomerAnonymized() ? ', local customer anonymized' : '',
        );
        $io->success($message);
        $io->note('Not covered: the Stripe customer (delete it in Stripe), the users of the customer, the log files and the backups.');

        return Command::SUCCESS;
    }
}
