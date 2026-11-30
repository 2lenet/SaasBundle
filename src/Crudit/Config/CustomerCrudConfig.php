<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Crudit\Config;

use Lle\CruditBundle\Brick\SublistBrick\SublistConfig;
use Lle\CruditBundle\Contracts\CrudConfigInterface;
use Lle\CruditBundle\Dto\Action\ItemAction;
use Lle\CruditBundle\Dto\Field\Field;
use Lle\SaasBundle\Crudit\Datasource\AbstractCustomerJournalDatasource;
use Lle\SaasBundle\Crudit\Datasource\CustomerDatasource;
use Lle\SaasBundle\Security\SaasRole;

/**
 * Customers (tenants) of the application, with their subscriptions, webhooks and Stripe API calls in tabs.
 * Created and named by the application: consultation only, plus the "resync" action (billing email from Stripe).
 *
 * @internal not part of the public API of the bundle: may change without notice
 */
class CustomerCrudConfig extends AbstractReadOnlyCrudConfig
{
    public const SCREEN = 'CUSTOMER';
    public const ACTION_RESYNC = 'resync';
    public const TAB_SUBSCRIPTIONS = 'tab.subscriptions';
    public const TAB_STRIPE_EVENTS = 'tab.stripe_events';
    public const TAB_STRIPE_API_CALLS = 'tab.stripe_api_calls';
    public const USERS_TEMPLATE = '@LleSaas/crudit/field/users.html.twig';

    public function __construct(
        CustomerDatasource $datasource,
        protected SubscriptionCrudConfig $subscriptionConfig,
        protected StripeEventCrudConfig $stripeEventConfig,
        protected StripeApiCallCrudConfig $stripeApiCallConfig,
    ) {
        $this->datasource = $datasource;
    }

    protected function getScreen(): string
    {
        return self::SCREEN;
    }

    /**
     * @return list<Field>
     */
    public function getFields(string $key): array
    {
        $name = Field::new('name');
        $billingEmail = Field::new('billingEmail');
        $stripeCustomerId = Field::new('stripeCustomerId');
        $createdAt = Field::new('createdAt');

        return match ($key) {
            CrudConfigInterface::INDEX => [$name, $billingEmail, $stripeCustomerId, $createdAt],
            CrudConfigInterface::SHOW => [
                $name,
                $billingEmail,
                $stripeCustomerId,
                $createdAt,
                Field::new('users')->setTemplate(self::USERS_TEMPLATE),
            ],
            default => [],
        };
    }

    /**
     * @return array<string, ItemAction>
     */
    public function getShowActions(): array
    {
        return parent::getShowActions() + [self::ACTION_RESYNC => $this->postAction(self::ACTION_RESYNC, SaasRole::CUSTOMER_ACTION_RESYNC, 'sync')];
    }

    /**
     * Each tab lists the resources of the customer with the columns of their own screen (the customer column
     * dropped), and links to their show page.
     *
     * @return array<string, SublistConfig>
     */
    public function getTabs(): array
    {
        return [
            self::TAB_SUBSCRIPTIONS => $this->sublist($this->subscriptionConfig),
            self::TAB_STRIPE_EVENTS => $this->sublist($this->stripeEventConfig),
            self::TAB_STRIPE_API_CALLS => $this->sublist($this->stripeApiCallConfig),
        ];
    }

    protected function sublist(AbstractReadOnlyCrudConfig $config): SublistConfig
    {
        $fields = [];
        foreach ($config->getFields(CrudConfigInterface::INDEX) as $field) {
            if (!str_starts_with($field->getName(), AbstractCustomerJournalDatasource::CUSTOMER_FIELD)) {
                $fields[] = $field;
            }
        }
        $show = $config->getItemActions()[CrudConfigInterface::ACTION_SHOW];

        return SublistConfig::new(AbstractCustomerJournalDatasource::CUSTOMER_FIELD, $config)
            ->setFields($fields)
            ->setActions([CrudConfigInterface::ACTION_SHOW => $show]);
    }
}
