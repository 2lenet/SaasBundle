<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Tests\Security;

use Lle\SaasBundle\Security\IsSubscribedAttributeListener;
use Lle\SaasBundle\Security\SubscriptionVoter;
use Lle\SaasBundle\Tests\Fixtures\Controller\SubscribersOnlyController;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

class IsSubscribedAttributeListenerTest extends TestCase
{
    public function testSubscriberReachesTheController(): void
    {
        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->expects($this->once())
            ->method('isGranted')
            ->with(SubscriptionVoter::SUBSCRIBED, null)
            ->willReturn(true);
        $listener = new IsSubscribedAttributeListener($checker);
        $event = $this->event([new SubscribersOnlyController(), 'dashboard']);

        $listener->onKernelControllerArguments($event);

        $this->assertSame([], $event->getArguments());
    }

    public function testPlanOfTheMethodIsCheckedToo(): void
    {
        $checked = [];
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturnCallback(static function (string $attribute, mixed $subject) use (&$checked): bool {
            $checked[] = $subject;

            return true;
        });
        $listener = new IsSubscribedAttributeListener($checker);

        $listener->onKernelControllerArguments($this->event([new SubscribersOnlyController(), 'proFeature']));

        $this->assertSame([null, SubscribersOnlyController::PLAN_CODE], $checked);
    }

    public function testNonSubscriberIsDenied(): void
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturn(false);
        $listener = new IsSubscribedAttributeListener($checker);
        $event = $this->event([new SubscribersOnlyController(), 'dashboard']);

        $this->expectException(AccessDeniedException::class);

        $listener->onKernelControllerArguments($event);
    }

    protected function event(callable $controller): ControllerArgumentsEvent
    {
        $kernel = $this->createStub(HttpKernelInterface::class);

        return new ControllerArgumentsEvent(
            $kernel,
            $controller,
            [],
            new Request(),
            HttpKernelInterface::MAIN_REQUEST,
        );
    }
}
