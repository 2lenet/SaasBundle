<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Tests\Crudit;

use Lle\CruditBundle\Dto\Icon;
use Lle\CruditBundle\Dto\Path;
use Lle\SaasBundle\Crudit\Config\AbstractReadOnlyCrudConfig;
use Lle\CruditBundle\Dto\Action\ItemAction;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;
use Twig\TwigFilter;

class PostActionTemplateTest extends TestCase
{
    public const ROUTE = 'lle_saas_crudit_stripeevent_replay';

    public function testPostsTheActionWithACsrfTokenOfItsRoute(): void
    {
        $html = $this->render(false);

        $this->assertStringContainsString('<form method="post" action="/saas/stripeevent/replay/7"', $html);
        $this->assertStringContainsString('name="_token" value="token-of-' . self::ROUTE . '"', $html);
        $this->assertStringContainsString('<i class="fa fa-redo"></i>', $html);
        $this->assertStringContainsString('translated:action.replay', $html);
        $this->assertStringNotContainsString('disabled', $html);
    }

    public function testDisabledActionCannotBeSubmitted(): void
    {
        $html = $this->render(true);

        $this->assertStringContainsString('disabled', $html);
    }

    protected function render(bool $disabled): string
    {
        $action = ItemAction::new('action.replay', Path::new(self::ROUTE), Icon::new('redo'))->setCssClass('btn btn-sm');

        return $this->twig()->render(AbstractReadOnlyCrudConfig::POST_ACTION_TEMPLATE, [
            'action' => $action,
            'params' => ['id' => 7],
            'disabled' => $disabled,
            'view' => ['config' => ['translation_domain' => AbstractReadOnlyCrudConfig::TRANSLATION_DOMAIN]],
        ]);
    }

    protected function twig(): Environment
    {
        $loader = new FilesystemLoader();
        $loader->addPath(dirname(__DIR__, 3) . '/src/Resources/views', 'LleSaas');
        $twig = new Environment($loader, ['strict_variables' => true, 'autoescape' => 'html']);
        $twig->addFunction(new TwigFunction('path', static fn (string $route, array $params): string => '/saas/stripeevent/replay/' . $params['id']));
        $twig->addFunction(new TwigFunction('csrf_token', static fn (string $id): string => 'token-of-' . $id));
        $twig->addFilter(new TwigFilter('trans', static fn (string $key, array $arguments = [], ?string $domain = null): string => 'translated:' . $key));

        return $twig;
    }
}
