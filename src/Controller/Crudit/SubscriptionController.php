<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Controller\Crudit;

use Lle\SaasBundle\Crudit\Config\SubscriptionCrudConfig;
use Lle\SaasBundle\Entity\Subscription;
use Lle\SaasBundle\Exception\ForeignStripeObjectException;
use Lle\SaasBundle\Exception\UnknownCustomerException;
use Lle\SaasBundle\Security\SaasRole;
use Lle\SaasBundle\Service\SubscriptionSynchronizer;
use Stripe\Exception\ApiErrorException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Routes lle_saas_crudit_subscription_index, _show, _export, and _resync (POST).
 *
 * @internal not part of the public API of the bundle: may change without notice
 */
#[Route('/subscription')]
class SubscriptionController extends AbstractReadOnlyCrudController
{
    public const ROUTE_RESYNC = 'lle_saas_crudit_subscription_resync';
    /** %status% of the subscription once read again from Stripe. */
    public const FLASH_RESYNCED = 'flash.subscription.resynced';

    public function __construct(
        SubscriptionCrudConfig $config,
        protected SubscriptionSynchronizer $subscriptionSynchronizer,
        TranslatorInterface $translator,
    ) {
        $this->config = $config;
        $this->translator = $translator;
    }

    /**
     * Reads the subscription again from Stripe (lost webhook): lifecycle events dispatched if it changed.
     */
    #[Route('/resync/{id}', name: self::ROUTE_RESYNC, methods: [Request::METHOD_POST])]
    #[IsGranted(SaasRole::SUBSCRIPTION_ACTION_RESYNC)]
    #[IsCsrfTokenValid(self::ROUTE_RESYNC)]
    public function resync(string $id): RedirectResponse
    {
        $subscription = $this->findResource($id, Subscription::class);
        try {
            $subscription = $this->subscriptionSynchronizer->resynchronize($subscription);
        } catch (ApiErrorException | UnknownCustomerException | ForeignStripeObjectException $exception) {
            $this->flashMessage(self::FLASH_DANGER, self::FLASH_FAILED, ['%error%' => $exception->getMessage()]);

            return $this->redirectToShow($id);
        }

        $this->flashMessage(self::FLASH_SUCCESS, self::FLASH_RESYNCED, ['%status%' => $this->enumLabel($subscription->getStatus())]);

        return $this->redirectToShow($id);
    }
}
