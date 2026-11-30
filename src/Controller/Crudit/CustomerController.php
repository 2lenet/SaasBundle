<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Controller\Crudit;

use Lle\SaasBundle\Contracts\CustomerInterface;
use Lle\SaasBundle\Crudit\Config\CustomerCrudConfig;
use Lle\SaasBundle\Security\SaasRole;
use Lle\SaasBundle\Service\CustomerSynchronizer;
use Stripe\Exception\ApiErrorException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Routes lle_saas_crudit_customer_index, _show, _export, and _resync (POST).
 *
 * @internal not part of the public API of the bundle: may change without notice
 */
#[Route('/customer')]
class CustomerController extends AbstractReadOnlyCrudController
{
    public const ROUTE_RESYNC = 'lle_saas_crudit_customer_resync';
    public const FLASH_RESYNCED = 'flash.customer.resynced';

    public function __construct(
        CustomerCrudConfig $config,
        protected CustomerSynchronizer $customerSynchronizer,
        TranslatorInterface $translator,
    ) {
        $this->config = $config;
        $this->translator = $translator;
    }

    /**
     * Reads the Stripe customer again: billing email, or unlink of a Stripe customer deleted meanwhile.
     */
    #[Route('/resync/{id}', name: self::ROUTE_RESYNC, methods: [Request::METHOD_POST])]
    #[IsGranted(SaasRole::CUSTOMER_ACTION_RESYNC)]
    #[IsCsrfTokenValid(self::ROUTE_RESYNC)]
    public function resync(string $id): RedirectResponse
    {
        $customer = $this->findResource($id, CustomerInterface::class);
        try {
            $this->customerSynchronizer->pullFromStripe($customer);
        } catch (ApiErrorException $exception) {
            $this->flashMessage(self::FLASH_DANGER, self::FLASH_FAILED, ['%error%' => $exception->getMessage()]);

            return $this->redirectToShow($id);
        }

        $this->flashMessage(self::FLASH_SUCCESS, self::FLASH_RESYNCED);

        return $this->redirectToShow($id);
    }
}
