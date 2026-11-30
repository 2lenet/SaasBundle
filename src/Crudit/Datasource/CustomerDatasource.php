<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Crudit\Datasource;

use Doctrine\ORM\EntityManagerInterface;
use Lle\CruditBundle\Datasource\AbstractDoctrineDatasource;
use Lle\CruditBundle\Filter\FilterState;
use Lle\SaasBundle\Crudit\Datasource\Filterset\CustomerFilterSet;
use Lle\SaasBundle\DependencyInjection\LleSaasExtension;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Customers of the application: the entity of the bundle, or the one of "lle_saas.customer_class".
 *
 * @internal not part of the public API of the bundle: may change without notice
 */
class CustomerDatasource extends AbstractDoctrineDatasource
{
    /**
     * @param class-string $customerClass
     */
    public function __construct(
        EntityManagerInterface $entityManager,
        FilterState $filterState,
        #[Autowire(param: LleSaasExtension::PARAMETER_CUSTOMER_CLASS)]
        protected string $customerClass,
    ) {
        // set first: the parent constructor reads the class name
        parent::__construct($entityManager, $filterState);
    }

    public function getClassName(): string
    {
        return $this->customerClass;
    }

    #[Required]
    public function setFilterset(CustomerFilterSet $filterSet): void
    {
        $this->filterset = $filterSet;
    }
}
