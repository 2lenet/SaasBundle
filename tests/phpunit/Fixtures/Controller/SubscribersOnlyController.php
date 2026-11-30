<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Tests\Fixtures\Controller;

use Lle\SaasBundle\Security\Attribute\IsSubscribed;

/**
 * Controller of the application reserved to the subscribers.
 */
#[IsSubscribed]
class SubscribersOnlyController
{
    public const PLAN_CODE = 'pro';

    public function dashboard(): void
    {
    }

    #[IsSubscribed(self::PLAN_CODE)]
    public function proFeature(): void
    {
    }
}
