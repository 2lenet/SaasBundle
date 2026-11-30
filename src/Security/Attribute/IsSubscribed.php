<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Security\Attribute;

use Attribute;

/**
 * Reserves a controller (class or method) to the users whose customer has a subscription giving access, optionally
 * on a given plan: #[IsSubscribed] or #[IsSubscribed('pro')] (code = lookup_key of the Stripe price).
 *
 * Shortcut for the voter LLE_SAAS_SUBSCRIBED: with #[IsGranted], a string subject names an argument of the
 * controller, so the plan code cannot be passed directly.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
class IsSubscribed
{
    public function __construct(
        public ?string $plan = null,
    ) {
    }
}
