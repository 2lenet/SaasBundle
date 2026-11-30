<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Controller\Crudit;

use Lle\SaasBundle\Crudit\Config\StripeEventCrudConfig;
use Lle\SaasBundle\Entity\StripeEvent;
use Lle\SaasBundle\Enum\StripeEventStatus;
use Lle\SaasBundle\Security\SaasRole;
use Lle\SaasBundle\Webhook\WebhookProcessor;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Routes lle_saas_crudit_stripeevent_index, _show, _export, and _replay (POST).
 *
 * @internal not part of the public API of the bundle: may change without notice
 */
#[Route('/stripe-event')]
class StripeEventController extends AbstractReadOnlyCrudController
{
    public const ROUTE_REPLAY = 'lle_saas_crudit_stripeevent_replay';
    /** %status% of the event once replayed. */
    public const FLASH_REPLAYED = 'flash.stripeevent.replayed';

    public function __construct(
        StripeEventCrudConfig $config,
        protected WebhookProcessor $webhookProcessor,
        TranslatorInterface $translator,
    ) {
        $this->config = $config;
        $this->translator = $translator;
    }

    /**
     * Processes the stored payload again, whatever its status (like lle:saas:webhook:replay).
     */
    #[Route('/replay/{id}', name: self::ROUTE_REPLAY, methods: [Request::METHOD_POST])]
    #[IsGranted(SaasRole::STRIPEEVENT_ACTION_REPLAY)]
    #[IsCsrfTokenValid(self::ROUTE_REPLAY)]
    public function replay(string $id): RedirectResponse
    {
        $journal = $this->webhookProcessor->replay($this->findResource($id, StripeEvent::class));

        $type = match ($journal->getStatus()) {
            StripeEventStatus::Failed => self::FLASH_DANGER,
            StripeEventStatus::Processing => self::FLASH_INFO,
            default => self::FLASH_SUCCESS,
        };
        $this->flashMessage($type, self::FLASH_REPLAYED, ['%status%' => $this->enumLabel($journal->getStatus())]);

        return $this->redirectToShow($id);
    }
}
