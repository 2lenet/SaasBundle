<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Crudit\Datasource\Filterset;

use Lle\CruditBundle\Datasource\AbstractFilterSet;
use Lle\CruditBundle\Filter\FilterType\AbstractFilterType;
use Lle\CruditBundle\Filter\FilterType\StringFilterType;

/**
 * @internal not part of the public API of the bundle: may change without notice
 */
class CustomerFilterSet extends AbstractFilterSet
{
    /**
     * @return list<AbstractFilterType>
     */
    public function getFilters(): array
    {
        return [
            StringFilterType::new('name'),
            StringFilterType::new('billingEmail'),
            StringFilterType::new('stripeCustomerId'),
        ];
    }
}
