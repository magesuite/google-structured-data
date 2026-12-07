<?php

declare(strict_types=1);

namespace MageSuite\GoogleStructuredData\Test\Integration\Model\Indexer\Product;

#[\Magento\TestFramework\Fixture\DbIsolation(false)]
#[\Magento\TestFramework\Fixture\AppIsolation(true)]
class IndexDataGeneratorStoreViewsTest extends \PHPUnit\Framework\TestCase
{
    protected const TAXABLE_GOODS_TAX_CLASS_ID = 2;
    protected const STORE_DIMENSION_NAME = 'scope';
    protected const DEFAULT_STORE_ID = 1;
    protected const STORE_SCOPE = 'store';

    protected ?\Magento\TestFramework\ObjectManager $objectManager;

    protected function setUp(): void
    {
        $this->objectManager = \Magento\TestFramework\ObjectManager::getInstance();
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
    #[\Magento\TestFramework\Fixture\DataFixture(\Magento\Store\Test\Fixture\Store::class, [], 'secondStore')]
    #[\Magento\TestFramework\Fixture\DataFixture(\Magento\Catalog\Test\Fixture\Product::class, [], 'simple')]
    #[\Magento\TestFramework\Fixture\DataFixture(\Magento\Bundle\Test\Fixture\Link::class, ['sku' => '$simple.sku$', 'price' => 10, 'price_type' => 0], 'link')]
    #[\Magento\TestFramework\Fixture\DataFixture(\Magento\Bundle\Test\Fixture\Option::class, ['product_links' => ['$link$']], 'option')]
    #[\Magento\TestFramework\Fixture\DataFixture(
        \Magento\Bundle\Test\Fixture\Product::class,
        [
            'price' => 0,
            'custom_attributes' => [
                'price_view' => '0',
                'sku_type' => '0',
                'price_type' => '1',
                'weight_type' => '0',
                'shipment_type' => '0',
                'tax_class_id' => '2'
            ],
            '_options' => ['$option$']
        ],
        'bundle'
    )]
    public function testBundlePricesDoNotLeakBetweenStores(): void
    {
        $fixtures = \Magento\TestFramework\Fixture\DataFixtureStorageManager::getStorage();
        $bundleId = (int)$fixtures->get('bundle')->getId();
        $secondStore = $fixtures->get('secondStore');
        $this->displayPricesExcludingTax($secondStore->getCode());

        $this->assertSame('12.00', $this->getIndexedPrice(self::DEFAULT_STORE_ID, $bundleId));
        $this->assertSame('10.00', $this->getIndexedPrice((int)$secondStore->getId(), $bundleId));
    }

    protected function displayPricesExcludingTax(string $storeCode): void
    {
        $mutableScopeConfig = $this->objectManager->get(\Magento\Framework\App\Config\MutableScopeConfigInterface::class);
        $mutableScopeConfig->setValue('tax/calculation/price_includes_tax', '0', self::STORE_SCOPE, $storeCode);
        $mutableScopeConfig->setValue('tax/display/type', '1', self::STORE_SCOPE, $storeCode);
    }

    protected function getIndexedPrice(int $storeId, int $productId): ?string
    {
        $dimension = $this->objectManager->create(\Magento\Framework\Indexer\Dimension::class, ['name' => self::STORE_DIMENSION_NAME, 'value' => (string)$storeId]);
        $products = $this->objectManager->create(\MageSuite\GoogleStructuredData\Model\Indexer\Product\DataProvider::class)->getProducts([self::STORE_DIMENSION_NAME => $dimension], [$productId]);
        $generatedData = $this->objectManager->get(\MageSuite\GoogleStructuredData\Model\Indexer\Product\IndexDataGenerator::class)->generate($storeId, $products);
        $productData = $this->objectManager->get(\Magento\Framework\Serialize\SerializerInterface::class)->unserialize($generatedData[0]['data']);

        return $productData['offers']['price'] ?? null;
    }
}
