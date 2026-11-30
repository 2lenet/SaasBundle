<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Tests\Command;

use Lle\SaasBundle\Command\GdprAnonymizeCommand;
use Lle\SaasBundle\Dto\AnonymizeReport;
use Lle\SaasBundle\Exception\CustomerStillSubscribedException;
use Lle\SaasBundle\Exception\UnknownCustomerReferenceException;
use Lle\SaasBundle\Service\PersonalDataAnonymizer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class GdprAnonymizeCommandTest extends TestCase
{
    public const STRIPE_CUSTOMER_ID = 'cus_erased';

    public function testAnonymizesOnceConfirmed(): void
    {
        $anonymizer = $this->createMock(PersonalDataAnonymizer::class);
        $anonymizer->expects($this->once())
            ->method('anonymize')
            ->with('42', true, false)
            ->willReturn(new AnonymizeReport(self::STRIPE_CUSTOMER_ID, 3, 5, true, false));
        $tester = new CommandTester(new GdprAnonymizeCommand($anonymizer));
        $tester->setInputs(['yes']);

        $exitCode = $tester->execute([
            GdprAnonymizeCommand::ARGUMENT_CUSTOMER => '42',
            '--' . GdprAnonymizeCommand::OPTION_CUSTOMER => true,
        ]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('3 webhook event(s)', $display);
        $this->assertStringContainsString('5 API call(s)', $display);
        $this->assertStringContainsString('local customer anonymized', $display);
    }

    public function testNothingIsDoneWithoutConfirmation(): void
    {
        $anonymizer = $this->createMock(PersonalDataAnonymizer::class);
        $anonymizer->expects($this->never())->method('anonymize');
        $tester = new CommandTester(new GdprAnonymizeCommand($anonymizer));
        $tester->setInputs(['no']);

        $exitCode = $tester->execute([GdprAnonymizeCommand::ARGUMENT_CUSTOMER => self::STRIPE_CUSTOMER_ID]);

        $this->assertSame(Command::FAILURE, $exitCode);
    }

    public function testDryRunNeedsNoConfirmation(): void
    {
        $anonymizer = $this->createMock(PersonalDataAnonymizer::class);
        $anonymizer->expects($this->once())
            ->method('anonymize')
            ->with(self::STRIPE_CUSTOMER_ID, false, true)
            ->willReturn(new AnonymizeReport(self::STRIPE_CUSTOMER_ID, 2, 0, false, true));
        $tester = new CommandTester(new GdprAnonymizeCommand($anonymizer));

        $exitCode = $tester->execute([
            GdprAnonymizeCommand::ARGUMENT_CUSTOMER => self::STRIPE_CUSTOMER_ID,
            '--' . GdprAnonymizeCommand::OPTION_DRY_RUN => true,
        ]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('Dry run', $tester->getDisplay());
    }

    public function testUnknownCustomerIsInvalid(): void
    {
        $anonymizer = $this->createStub(PersonalDataAnonymizer::class);
        $anonymizer->method('anonymize')->willThrowException(new UnknownCustomerReferenceException('999'));
        $tester = new CommandTester(new GdprAnonymizeCommand($anonymizer));

        $exitCode = $tester->execute([GdprAnonymizeCommand::ARGUMENT_CUSTOMER => '999'], ['interactive' => false]);

        $this->assertSame(Command::INVALID, $exitCode);
    }

    public function testCustomerStillSubscribedFails(): void
    {
        $anonymizer = $this->createStub(PersonalDataAnonymizer::class);
        $anonymizer->method('anonymize')->willThrowException(new CustomerStillSubscribedException());
        $tester = new CommandTester(new GdprAnonymizeCommand($anonymizer));

        $exitCode = $tester->execute(
            [GdprAnonymizeCommand::ARGUMENT_CUSTOMER => '42', '--' . GdprAnonymizeCommand::OPTION_CUSTOMER => true],
            ['interactive' => false],
        );

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('running subscription', $tester->getDisplay());
    }
}
