<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Crudit\Datasource;

use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Lle\CruditBundle\Datasource\AbstractDoctrineDatasource;
use Lle\CruditBundle\Datasource\DatasourceFilter;
use Lle\CruditBundle\Datasource\DatasourceParams;
use Lle\SaasBundle\Contracts\CustomerInterface;

/**
 * Journal (webhooks, API calls) holding the Stripe customer id, not a relation to the local customer.
 *
 * A Crudit sublist of the customer screen filters on the field "customer" with the local id: the filter is applied on
 * the customer joined by its Stripe id.
 *
 * @internal not part of the public API of the bundle: may change without notice
 */
abstract class AbstractCustomerJournalDatasource extends AbstractDoctrineDatasource
{
    /** Field of the sublist filter: the local customer. */
    public const CUSTOMER_FIELD = 'customer';
    public const CUSTOMER_ALIAS = 'saas_journal_customer';
    public const ROOT_ALIAS = 'root';

    public function buildQueryBuilder(?DatasourceParams $requestParams): QueryBuilder
    {
        $byCustomer = false;
        if ($requestParams !== null) {
            $filters = [];
            foreach ($requestParams->getFilters() as $filter) {
                if ($filter->getAlias() === self::ROOT_ALIAS && $filter->getField() === self::CUSTOMER_FIELD) {
                    $filter = new DatasourceFilter('id', $filter->getValue(), self::CUSTOMER_ALIAS, $filter->getOperator());
                }
                $byCustomer = $byCustomer || $filter->getAlias() === self::CUSTOMER_ALIAS;
                $filters[] = $filter;
            }
            $requestParams->setFilters($filters);
        }

        $queryBuilder = parent::buildQueryBuilder($requestParams);
        if ($byCustomer) {
            $queryBuilder->innerJoin(
                CustomerInterface::class,
                self::CUSTOMER_ALIAS,
                Join::WITH,
                self::CUSTOMER_ALIAS . '.stripeCustomerId = ' . self::ROOT_ALIAS . '.stripeCustomerId',
            );
        }

        return $queryBuilder;
    }
}
