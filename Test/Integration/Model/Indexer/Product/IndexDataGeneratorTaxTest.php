<?php

declare(strict_types=1);

namespace MageSuite\GoogleStructuredData\Test\Integration\Model\Indexer\Product;

#[\Magento\TestFramework\Fixture\DbIsolation(true)]
#[\Magento\TestFramework\Fixture\AppIsolation(true)]
class IndexDataGeneratorTaxTest extends \PHPUnit\Framework\TestCase
{
    protected const TAXABLE_GOODS_TAX_CLASS_ID = 2;

    protected ?\Magento\TestFramework\ObjectManager $objectManager;
    protected ?\Magento\Store\Model\StoreManagerInterface $storeManager;

    protected function setUp(): void
    {
        $this->objectManager = \Magento\TestFramework\ObjectManager::getInstance();
        $this->storeManager = $this->objectManager->get(\Magento\Store\Model\StoreManagerInterface::class);
    }

    #[\Magento\TestFramework\Fixture\Config('tax/calculation/price_includes_tax', '0', 'store', 'default')]
    #[\Magento\TestFramework\Fixture\Config('tax/display/type', '2', 'store', 'default')]
    #[\Magento\TestFramework\Fixture\Config('tax/calculation/based_on', 'shipping', 'store', 'default')]
    #[\Magento\TestFramework\Fixture\Config('tax/defaults/country', 'US', 'store', 'default')]
    #[\Magento\TestFramework\Fixture\DataFixture(\Magento\Tax\Test\Fixture\TaxRate::class, ['rate' => 20], 'taxRate')]
    #[\Magento\TestFramework\Fixture\DataFixture(
        \MageSuite\GoogleStructuredData\Test\Fixture\TaxRuleForNotLoggedInCustomers::class,
        [
            'product_tax_class_ids' => [self::TAXABLE_GOODS_TAX_CLASS_ID],
            'tax_rate_ids' => ['$taxRate.id$']
        ]
    )]
    #[\Magento\TestFramework\Fixture\DataFixture(\Magento\Catalog\Test\Fixture\Product::class, ['sku' => 'taxable-simple', 'price' => 10])]
    public function testOfferPriceIncludesTax(): void
    {
        $storeId = (int)$this->storeManager->getDefaultStoreView()->getId();
        $productId = (int)$this->objectManager->get(\Magento\Catalog\Api\ProductRepositoryInterface::class)->get('taxable-simple')->getId();
        $dimension = $this->objectManager->create(\Magento\Framework\Indexer\Dimension::class, [
            'name' => \Magento\Store\Model\StoreDimensionProvider::DIMENSION_NAME,
            'value' => (string)$storeId
        ]);
        $products = $this->objectManager->create(\MageSuite\GoogleStructuredData\Model\Indexer\Product\DataProvider::class)->getProducts(
            [\Magento\Store\Model\StoreDimensionProvider::DIMENSION_NAME => $dimension],
            [$productId]
        );

        $generatedData = $this->objectManager->create(\MageSuite\GoogleStructuredData\Model\Indexer\Product\IndexDataGenerator::class)->generate($storeId, $products);
        $productData = $this->objectManager->get(\Magento\Framework\Serialize\SerializerInterface::class)->unserialize($generatedData[0]['data']);

        $this->assertSame('12.00', $productData['offers']['price']);
    }
}
