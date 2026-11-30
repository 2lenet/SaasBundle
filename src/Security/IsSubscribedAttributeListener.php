<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Security;

use Lle\SaasBundle\Security\Attribute\IsSubscribed;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Checks the #[IsSubscribed] attributes of the controller (class, then method) with the voter LLE_SAAS_SUBSCRIBED.
 * Runs after #[IsGranted] (priority 20): the roles are checked first.
 *
 * @internal not part of the public API of the bundle: may change without notice
 */
class IsSubscribedAttributeListener
{
    public function __construct(
        protected AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    #[AsEventListener(event: KernelEvents::CONTROLLER_ARGUMENTS, priority: 10)]
    public function onKernelControllerArguments(ControllerArgumentsEvent $event): void
    {
        /** @var list<IsSubscribed> $attributes */
        $attributes = $event->getAttributes(IsSubscribed::class);
        foreach ($attributes as $attribute) {
            if (!$this->authorizationChecker->isGranted(SubscriptionVoter::SUBSCRIBED, $attribute->plan)) {
                $exception = new AccessDeniedException();
                $exception->setAttributes([SubscriptionVoter::SUBSCRIBED]);
                $exception->setSubject($attribute->plan);

                throw $exception;
            }
        }
    }
}
