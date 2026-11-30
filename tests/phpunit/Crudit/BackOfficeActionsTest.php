<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Tests\Crudit;

use Doctrine\ORM\EntityManagerInterface;
use Lle\CruditBundle\Brick\SublistBrick\SublistConfig;
use Lle\CruditBundle\Contracts\CrudConfigInterface;
use Lle\CruditBundle\Filter\FilterState;
use Lle\SaasBundle\Controller\Crudit\CustomerController;
use Lle\SaasBundle\Controller\Crudit\StripeEventController;
use Lle\SaasBundle\Controller\Crudit\SubscriptionController;
use Lle\SaasBundle\Crudit\Config\AbstractReadOnlyCrudConfig;
use Lle\SaasBundle\Crudit\Config\CustomerCrudConfig;
use Lle\SaasBundle\Crudit\Config\PlanCrudConfig;
use Lle\SaasBundle\Crudit\Config\StripeApiCallCrudConfig;
use Lle\SaasBundle\Crudit\Config\StripeEventCrudConfig;
use Lle\SaasBundle\Crudit\Config\SubscriptionCrudConfig;
use Lle\SaasBundle\Crudit\Datasource\AbstractCustomerJournalDatasource;
use Lle\SaasBundle\Crudit\Datasource\CustomerDatasource;
use Lle\SaasBundle\Crudit\Datasource\PlanDatasource;
use Lle\SaasBundle\Crudit\Datasource\StripeApiCallDatasource;
use Lle\SaasBundle\Crudit\Datasource\StripeEventDatasource;
use Lle\SaasBundle\Crudit\Datasource\SubscriptionDatasource;
use Lle\SaasBundle\Entity\Customer;
use Lle\SaasBundle\Security\SaasRole;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Customer screen, and the actions of the show pages (POST + CSRF, Credential role of the action).
 */
class BackOfficeActionsTest extends TestCase
{
    public function testCustomerScreen(): void
    {
        $config = $this->configs()['customer'];

        $this->assertSame('SAAS_CUSTOMER', $config->getName());
        $this->assertSame('lle_saas_crudit_customer', $config->getRootRoute());
        $entity = new ReflectionClass(Customer::class);
        foreach ([CrudConfigInterface::INDEX, CrudConfigInterface::SHOW] as $key) {
            $this->assertNotEmpty($config->getFields($key));
            foreach ($config->getFields($key) as $field) {
                $property = explode('.', $field->getName())[0];
                $this->assertTrue($entity->hasProperty($property), Customer::class . '::$' . $property);
            }
        }
    }

    public function testCustomerShowPageHasATabPerRelatedList(): void
    {
        $config = $this->configs()['customer'];

        $tabs = $config->getTabs();

        $this->assertSame([CustomerCrudConfig::TAB_SUBSCRIPTIONS, CustomerCrudConfig::TAB_STRIPE_EVENTS, CustomerCrudConfig::TAB_STRIPE_API_CALLS], array_keys($tabs));
        $expected = [
            CustomerCrudConfig::TAB_SUBSCRIPTIONS => 'SAAS_SUBSCRIPTION',
            CustomerCrudConfig::TAB_STRIPE_EVENTS => 'SAAS_STRIPEEVENT',
            CustomerCrudConfig::TAB_STRIPE_API_CALLS => 'SAAS_STRIPEAPICALL',
        ];
        foreach ($expected as $tab => $subScreen) {
            $sublist = $tabs[$tab];
            $this->assertInstanceOf(SublistConfig::class, $sublist);
            $this->assertSame(AbstractCustomerJournalDatasource::CUSTOMER_FIELD, $sublist->getFieldname());
            $this->assertSame($subScreen, $sublist->getSubCrudConfig()->getName());
            $this->assertNotEmpty($sublist->getFields());
            $this->assertSame([CrudConfigInterface::ACTION_SHOW], array_keys($sublist->getActions()));
        }
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function showActions(): iterable
    {
        yield 'customer' => ['customer', [CustomerCrudConfig::ACTION_RESYNC => SaasRole::CUSTOMER_ACTION_RESYNC]];
        yield 'subscription' => ['subscription', [SubscriptionCrudConfig::ACTION_RESYNC => SaasRole::SUBSCRIPTION_ACTION_RESYNC]];
        yield 'stripe event' => ['stripe_event', [StripeEventCrudConfig::ACTION_REPLAY => SaasRole::STRIPEEVENT_ACTION_REPLAY]];
        yield 'plan' => ['plan', []];
        yield 'stripe api call' => ['stripe_api_call', []];
    }

    /**
     * @param array<string, string> $postActions action => role
     */
    #[DataProvider('showActions')]
    public function testShowPageOffersItsActionsInPost(string $screen, array $postActions): void
    {
        $config = $this->configs()[$screen];

        $actions = $config->getShowActions();

        $this->assertSame([CrudConfigInterface::ACTION_LIST, ...array_keys($postActions)], array_keys($actions));
        foreach ($postActions as $name => $role) {
            $action = $actions[$name];
            $this->assertSame($role, $action->getRole());
            $this->assertSame(AbstractReadOnlyCrudConfig::POST_ACTION_TEMPLATE, $action->getTemplate());
            $this->assertSame($config->getRootRoute() . '_' . $name, $action->getPath()->getRoute());
            $this->assertSame(AbstractReadOnlyCrudConfig::ACTION_LABEL_PREFIX . $name, $action->getLabel());
        }
    }

    /**
     * @return iterable<string, array{class-string, string, string, string}>
     */
    public static function controllerActions(): iterable
    {
        yield 'replay a webhook' => [StripeEventController::class, 'replay', StripeEventController::ROUTE_REPLAY, SaasRole::STRIPEEVENT_ACTION_REPLAY];
        yield 'resync a subscription' => [SubscriptionController::class, 'resync', SubscriptionController::ROUTE_RESYNC, SaasRole::SUBSCRIPTION_ACTION_RESYNC];
        yield 'resync a customer' => [CustomerController::class, 'resync', CustomerController::ROUTE_RESYNC, SaasRole::CUSTOMER_ACTION_RESYNC];
    }

    /**
     * @param class-string $controller
     */
    #[DataProvider('controllerActions')]
    public function testActionIsAPostCheckedByRoleAndCsrfToken(string $controller, string $method, string $route, string $role): void
    {
        $reflection = new ReflectionMethod($controller, $method);

        $routes = $reflection->getAttributes(Route::class);
        $this->assertCount(1, $routes);
        $this->assertSame($route, $routes[0]->newInstance()->name);
        $this->assertSame([Request::METHOD_POST], $routes[0]->newInstance()->methods);
        $this->assertSame($role, $reflection->getAttributes(IsGranted::class)[0]->newInstance()->attribute);
        $this->assertSame($route, $reflection->getAttributes(IsCsrfTokenValid::class)[0]->newInstance()->id);
    }

    /**
     * @return array<string, AbstractReadOnlyCrudConfig>
     */
    protected function configs(): array
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $filterState = $this->createStub(FilterState::class);
        $subscription = new SubscriptionCrudConfig(new SubscriptionDatasource($entityManager, $filterState));
        $stripeEvent = new StripeEventCrudConfig(new StripeEventDatasource($entityManager, $filterState));
        $stripeApiCall = new StripeApiCallCrudConfig(new StripeApiCallDatasource($entityManager, $filterState));

        return [
            'customer' => new CustomerCrudConfig(
                new CustomerDatasource($entityManager, $filterState, Customer::class),
                $subscription,
                $stripeEvent,
                $stripeApiCall,
            ),
            'subscription' => $subscription,
            'stripe_event' => $stripeEvent,
            'stripe_api_call' => $stripeApiCall,
            'plan' => new PlanCrudConfig(new PlanDatasource($entityManager, $filterState)),
        ];
    }
}
