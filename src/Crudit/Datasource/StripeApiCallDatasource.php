<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Crudit\Datasource;

use Lle\SaasBundle\Entity\StripeApiCall;
use Lle\SaasBundle\Crudit\Datasource\Filterset\StripeApiCallFilterSet;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Listed alone, or in a tab of the customer screen (see AbstractCustomerJournalDatasource).
 *
 * @internal not part of the public API of the bundle: may change without notice
 */
class StripeApiCallDatasource extends AbstractCustomerJournalDatasource
{
    public function getClassName(): string
    {
        return StripeApiCall::class;
    }

    #[Required]
    public function setFilterset(StripeApiCallFilterSet $filterSet): void
    {
        $this->filterset = $filterSet;
    }
}
