<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Controller\Crudit;

use BackedEnum;
use Lle\CruditBundle\Controller\AbstractCrudController;
use Lle\CruditBundle\Controller\TraitCrudController;
use Lle\SaasBundle\Crudit\Config\AbstractReadOnlyCrudConfig;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Workflow\Registry;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Crudit controller limited to the list, the show page and the export (routes _index, _show, _export), plus the
 * actions of the show page declared by the screen (POST, CSRF token, Credential role).
 *
 * The other actions of TraitCrudController are redeclared here without #[Route]: their routes do not exist, whatever
 * the roles granted. "autocomplete" goes too: Crudit does not check any role on it.
 *
 * @internal not part of the public API of the bundle: may change without notice
 */
abstract class AbstractReadOnlyCrudController extends AbstractCrudController
{
    use TraitCrudController;

    /** Flash of an action that could not be done: %error%. */
    public const FLASH_FAILED = 'flash.action_failed';
    public const FLASH_SUCCESS = 'success';
    public const FLASH_INFO = 'info';
    public const FLASH_DANGER = 'danger';

    protected TranslatorInterface $translator;

    public function new(Request $request): Response
    {
        throw $this->readOnly();
    }

    public function edit(Request $request, mixed $id): Response
    {
        throw $this->readOnly();
    }

    public function delete(Request $request): Response
    {
        throw $this->readOnly();
    }

    public function sort(Request $request): JsonResponse
    {
        throw $this->readOnly();
    }

    public function autocomplete(Request $request): Response
    {
        throw $this->readOnly();
    }

    public function editdata(string $id, Request $request, TranslatorInterface $translator, ValidatorInterface $validator): Response
    {
        throw $this->readOnly();
    }

    public function workflowTransition(Request $request, Registry $wfRegistry, mixed $id): Response
    {
        throw $this->readOnly();
    }

    protected function readOnly(): NotFoundHttpException
    {
        return $this->createNotFoundException();
    }

    /**
     * Resource of the show page targeted by an action.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    protected function findResource(string $id, string $class): object
    {
        $resource = $this->config->getDatasource()->get($id);
        if (!$resource instanceof $class) {
            throw $this->createNotFoundException();
        }

        return $resource;
    }

    protected function redirectToShow(string $id): RedirectResponse
    {
        return $this->redirectToRoute($this->config->getRootRoute() . '_show', ['id' => $id]);
    }

    /**
     * Crudit prints the flash messages as they are (raw HTML, not translated): translated here, in the bundle domain,
     * with escaped parameters (a Stripe error message is not trusted).
     *
     * @param array<string, string> $params
     */
    protected function flashMessage(string $type, string $key, array $params = []): void
    {
        $escaped = array_map(static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES), $params);
        $this->addFlash($type, $this->translator->trans($key, $escaped, AbstractReadOnlyCrudConfig::TRANSLATION_DOMAIN));
    }

    protected function enumLabel(BackedEnum $case): string
    {
        return $this->translator->trans(
            AbstractReadOnlyCrudConfig::ENUM_TRANSLATION_PREFIX . $case->value,
            [],
            AbstractReadOnlyCrudConfig::TRANSLATION_DOMAIN,
        );
    }
}
