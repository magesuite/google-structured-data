<?php

declare(strict_types=1);

namespace MageSuite\GoogleStructuredData\Test\Fixture;

class TaxRuleForNotLoggedInCustomers implements \Magento\TestFramework\Fixture\RevertibleDataFixtureInterface
{
    public function __construct(
        protected \Magento\Tax\Test\Fixture\TaxRule $taxRuleFixture,
        protected \Magento\Customer\Api\GroupManagementInterface $groupManagement
    ) {}

    public function apply(array $data = []): ?\Magento\Framework\DataObject
    {
        $data['customer_tax_class_ids'] = [$this->groupManagement->getNotLoggedInGroup()->getTaxClassId()];

        return $this->taxRuleFixture->apply($data);
    }

    public function revert(\Magento\Framework\DataObject $data): void
    {
        $this->taxRuleFixture->revert($data);
    }
}
