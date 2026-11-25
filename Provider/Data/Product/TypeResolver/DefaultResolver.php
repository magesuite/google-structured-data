<?php

declare(strict_types=1);

namespace MageSuite\GoogleStructuredData\Provider\Data\Product\TypeResolver;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class DefaultResolver implements \MageSuite\GoogleStructuredData\Provider\Data\Product\TypeResolverInterface, \MageSuite\GoogleStructuredData\Provider\Data\Product\CacheResettableInterface
{
    public const IN_STOCK = 'InStock';
    public const OUT_OF_STOCK = 'OutOfStock';

    protected array $cachedOfferData = [];
    protected array $cachedProductData = [];

    public function __construct(
        protected \Magento\Framework\Stdlib\DateTime\TimezoneInterface $timezone,
        protected \Magento\Framework\Escaper $escaper,
        protected \Magento\Framework\Filter\StripTags $stripTagsFilter,
        protected \MageSuite\GoogleStructuredData\Provider\Data\Product\CompositeAttribute $compositeAttributeDataProvider,
        protected \MageSuite\GoogleStructuredData\Model\Review\BatchReviewData $batchReviewData,
        protected \MageSuite\GoogleStructuredData\Helper\Configuration\Product $productConfiguration,
        protected \MageSuite\GoogleStructuredData\Model\ResourceModel\Product\InventoryData $inventoryData,
        protected \MageSuite\GoogleStructuredData\Model\Audience\AudienceData $audienceData,
        protected \MageSuite\GoogleStructuredData\Model\Catalog\BatchProductUrlData $batchProductUrlData,
        protected \MageSuite\GoogleStructuredData\Model\Eav\BatchAttributeOptionData $batchAttributeOptionData,
        protected \MageSuite\GoogleStructuredData\Model\Product\DescriptionFilter $descriptionFilter,
        protected \MageSuite\GoogleStructuredData\Model\Product\GalleryImageFiles $galleryImageFiles,
        protected \MageSuite\GoogleStructuredData\Model\CatalogRule\BatchRuleEndDateData $batchRuleEndDateData
    ) {}

    public function isApplicable(string $productTypeId): bool
    {
        return true;
    }

    public function execute(\Magento\Catalog\Api\Data\ProductInterface $product, \Magento\Store\Api\Data\StoreInterface $store): array
    {
        return $this->getProductStructuredData($product, $store);
    }

    public function getProductStructuredData(\Magento\Catalog\Api\Data\ProductInterface $product, \Magento\Store\Api\Data\StoreInterface $store): array
    {
        $productData = $this->getBaseProductData($product, $store);
        $offerData = $this->getOffers($product, $store);
        $reviewsData = $this->getReviewsData($product, $store);
        $audienceData = $this->getAudienceData($product, $store);

        return array_merge($productData, $offerData, $reviewsData, $audienceData);
    }

    public function getBaseProductData(\Magento\Catalog\Api\Data\ProductInterface $product, \Magento\Store\Api\Data\StoreInterface $store): array
    {
        $cacheKey = sprintf('%d_%d', $product->getId(), $store->getId());

        if (isset($this->cachedProductData[$cacheKey])) {
            return $this->cachedProductData[$cacheKey];
        }

        $structuredData = ['@type' => 'Product'];
        $productNodeId = $this->getProductNodeId($product, $store);

        if ($productNodeId !== null) {
            $structuredData['@id'] = $productNodeId;
        }

        $structuredData = array_merge($structuredData, [
            'name' => $this->escaper->escapeHtml($product->getName()),
            'image' => $this->getProductImages($product, $store),
            'sku' => $this->escaper->escapeHtml($product->getSku()),
            'url' => $this->batchProductUrlData->getProductUrl($product, $store),
            'itemCondition' => sprintf('%s%s', self::CONTEXT, 'NewCondition')
        ]);

        $attributeData = $this->compositeAttributeDataProvider->getAttributeData($product, (int)$store->getId());
        $this->cachedProductData[$cacheKey] = array_merge($structuredData, $attributeData);

        return $this->cachedProductData[$cacheKey];
    }

    protected function getProductIds(array $products): array
    {
        return array_map(static fn($product) => (int)$product->getId(), $products);
    }

    protected function getProductNodeId(\Magento\Catalog\Api\Data\ProductInterface $product, \Magento\Store\Api\Data\StoreInterface $store): ?string
    {
        $requestPath = $this->batchProductUrlData->getCanonicalRequestPath((int)$product->getId(), (int)$store->getId());

        if (empty($requestPath)) {
            return null;
        }

        return sprintf('%s%s#product', $this->batchProductUrlData->getStoreBaseUrl($store), $requestPath);
    }

    public function getOffers(\Magento\Catalog\Api\Data\ProductInterface $product, \Magento\Store\Api\Data\StoreInterface $store): array
    {
        $currency = $store->getCurrentCurrencyCode();

        return [
            'offers' => $this->getOfferData($product, $store, $currency)
        ];
    }

    public function getOfferData(\Magento\Catalog\Api\Data\ProductInterface $product, \Magento\Store\Api\Data\StoreInterface $store, string $currency): array
    {
        $cacheKey = sprintf('%d_%d_%s', $product->getId(), $store->getId(), $currency);

        if (isset($this->cachedOfferData[$cacheKey])) {
            return $this->cachedOfferData[$cacheKey];
        }

        $productPrice = $product->getPriceInfo()->getPrice('final_price')->getAmount()->getValue();
        $data = [
            '@type' => 'Offer',
            'sku' => $this->escaper->escapeHtml($product->getSku()),
            'price' => number_format($productPrice, 2, '.', ''),
            'priceCurrency' => $currency,
            'availability' => self::CONTEXT . ($product->isAvailable() ? self::IN_STOCK : self::OUT_OF_STOCK),
            'url' => $this->batchProductUrlData->getProductUrl($product, $store)
        ];
        $priceValidUntil = $this->getPriceValidUntil($product, $store);

        if ($priceValidUntil !== null) {
            $data['priceValidUntil'] = $priceValidUntil;
        }

        $this->cachedOfferData[$cacheKey] = $data;

        return $this->cachedOfferData[$cacheKey];
    }

    protected function getPriceValidUntil(\Magento\Catalog\Api\Data\ProductInterface $product, \Magento\Store\Api\Data\StoreInterface $store): ?string
    {
        $specialToDate = $product->getSpecialToDate();

        if ($product->getSpecialPrice() && $specialToDate && $this->timezone->isScopeDateInInterval($store, $product->getSpecialFromDate(), $specialToDate)) {
            return date('Y-m-d', strtotime($specialToDate));
        }

        $catalogRuleEndDate = $this->batchRuleEndDateData->getEndDate((int)$product->getId(), (int)$store->getId());

        if ($catalogRuleEndDate !== null) {
            return $catalogRuleEndDate;
        }

        if (!$this->productConfiguration->isDefaultPriceValidUntilEnabled((int)$store->getId())) {
            return null;
        }

        return $this->timezone->scopeDate($store)->modify('+1 year')->format('Y-m-d');
    }

    public function getReviewsData(\Magento\Catalog\Api\Data\ProductInterface $product, \Magento\Store\Api\Data\StoreInterface $store): array
    {
        if (!$this->productConfiguration->shouldShowRating()) {
            return [];
        }

        $data = $this->getAggregateRatingData($product, $store);
        $reviews = $this->batchReviewData->getReviews((int)$product->getId(), (int)$store->getId());

        $reviewData = [];

        foreach ($reviews as $review) {
            $reviewData[] = $this->buildReviewData($review, $store);
        }

        if (!empty($reviewData)) {
            $data['review'] = $reviewData;
        }

        return $data;
    }

    protected function getAggregateRatingData(\Magento\Catalog\Api\Data\ProductInterface $product, \Magento\Store\Api\Data\StoreInterface $store): array
    {
        return $this->buildAggregateRatingData($this->batchReviewData->getRatingSummary((int)$product->getId(), (int)$store->getId()));
    }

    protected function buildAggregateRatingData(array $ratingSummary): array
    {
        if (!$ratingSummary['rating_value'] || !$ratingSummary['review_count']) {
            return [];
        }

        return [
            'aggregateRating' => [
                '@type' => 'AggregateRating',
                'ratingValue' => $ratingSummary['rating_value'],
                'reviewCount' => $ratingSummary['review_count']
            ]
        ];
    }

    public function getProductImages(\Magento\Catalog\Api\Data\ProductInterface $product, \Magento\Store\Api\Data\StoreInterface $store): array
    {
        return $this->galleryImageFiles->getImages($product);
    }

    public function buildReviewData(\Magento\Review\Model\Review $review, \Magento\Store\Api\Data\StoreInterface $store): array
    {
        $row = [
            '@type' => 'Review',
            'author' => ['@type' => 'Person', 'name' => $this->escaper->escapeHtml($review->getNickname())],
            'datePublished' => $this->timezone->scopeDate($store, $review->getCreatedAt(), true)->format(\DateTime::ATOM),
            'description' => $this->stripTagsFilter->filter($review->getDetail()),
            'name' => $this->escaper->escapeHtml($review->getTitle())
        ];

        $percent = $review->getData('percent');

        if ($percent) {
            $row['reviewRating'] = [
                '@type' => 'Rating',
                'bestRating' => 5,
                'ratingValue' => ($percent / 20),
                'worstRating' => 1
            ];
        }

        return $row;
    }

    protected function getDescription(\Magento\Catalog\Api\Data\ProductInterface $product, int $storeId): string
    {
        $attributeCode = $this->productConfiguration->getConfiguredAttribute('description', $storeId);
        $description = $product->getData($attributeCode) ?: $product->getData('description');

        return $this->descriptionFilter->filter((string)$description, $storeId);
    }

    public function getAudienceData(\Magento\Catalog\Api\Data\ProductInterface $product, \Magento\Store\Api\Data\StoreInterface $store): array
    {
        return $this->audienceData->getData($product, (int)$store->getId());
    }

    public function resetCache(): void
    {
        $this->cachedOfferData = [];
        $this->cachedProductData = [];
    }
}
