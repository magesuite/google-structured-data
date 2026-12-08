# MageSuite_GoogleStructuredData

## Overview

- Module: `MageSuite_GoogleStructuredData`
- Namespace: `MageSuite\GoogleStructuredData`
- Package: `creativestyle/magesuite-google-structured-data`
- GitLab repo: `magesuite/google-structured-data`
- Project: reusable MageSuite module (features requested by several client projects: IPET, HAAR, TOYS, SCAFA, MU, FZ, ZJ, KRA)
- Depends on (only `Magento_Catalog` is declared in `etc/module.xml`):
  - `Magento_Catalog`, `Magento_ConfigurableProduct`, `Magento_GroupedProduct`, `Magento_Bundle`: type resolvers, plugins, bundle price caches in `etc/di.xml`
  - `Magento_Review`: ratings and reviews (`Model/Review/BatchReviewData.php`)
  - `Magento_CatalogRule`: `catalogrule_product_price` for `priceValidUntil` and the mview subscription
  - `Magento_UrlRewrite` / `Magento_CatalogUrlRewrite`: canonical product URLs from `url_rewrite`
  - MSI (`Magento_InventorySalesApi`, `Magento_InventoryIndexer`): salable status from the stock index
  - `Magento_Indexer`, `Magento_Theme` (header logo), `Magento_Customer`
  - MageSuite content constructor (soft): `content_constructor_content` attribute parsed for FAQ accordions
- Admin config: MageSuite tab, section `structured_data` (groups general, breadcrumbs, organization, website, category_page, product_page, faq_page)
- ACL: `MageSuite_GoogleStructuredData::config_structured_data`
- Config readers: `Helper/Configuration.php` (general, breadcrumbs, website) and `Helper/Configuration/{Product,Category,Organization,Social,FaqPage}.php`

## Summary

Renders schema.org JSON-LD (one `@graph` script before `</body>`) for the storefront: Organization (address, contact points, return policy, social `sameAs`), WebSite, BreadcrumbList, FAQPage from content-constructor accordions, CollectionPage and ItemList or Product nodes on category pages, and Product / ProductGroup data with offers, reviews, audience, shipping details and flagged attributes on product pages. Product data is pregenerated per store by the `product_structured_data` indexer into `product_structured_data_index`, with live fallback, optional cache and an optional render-time stock refresh. Configurable and grouped products get per-variant offers and an optional ProductGroup node, and product attributes get admin fields to map them into `variesBy`, variant properties and `additionalProperty`.

## Features

### 1. JSON-LD container and rendering

- Entry: `Provider/StructuredDataContainer.php` (shared, keyed by node: `organization`, `website`, `breadcrumbs`, `faqPage`, `product`, `product_<id>`, `item_list`, `collection_page`); `Observer/AddStructuredDataToRenderedPage.php` on `controller_front_send_response_before` (`etc/frontend/events.xml`) → `Service/JsonLdCreator.php`
- Logic:
  - replaces every `</body>` in the response body with the script + `</body>`; a node that is a list (configurable/grouped data) is flattened into the graph
  - `json_encode` with `JSON_HEX_TAG`, so `<`/`>` in values cannot close the script tag
  - `Plugin/Framework/View/Element/Template/RemoveSchemaInBlocks.php` (global, around `getData('schema')` on every Template block) returns `false` so Magento's own microdata is not rendered; `view/frontend/layout/catalog_product_view.xml` clears `itemtype`/`itemscope` on `<body>`
- Gotchas:
  - the script is injected after the page is rendered: with Magento's built-in full page cache, `Kernel::process()` stores the response in `renderResult()` before this event, so cached hits carry no JSON-LD and the container is empty on a hit (Varnish caches the final body and is not affected); verified in code, not in a running shop
  - nodes are collected during layout generation/rendering; anything added after `controller_front_send_response_before` is lost
  - `AddCollectionPageData` must stay before `add_structured_data_to_rendered_page` in `events.xml` (same event, file order)

### 2. Site-wide nodes: Organization, WebSite, SearchAction (TOYS-1786, TOYS-1788, SCAFA-1610)

- Entry: `Observer/AddOrganizationData.php`, `AddWebsiteData.php`, `AddSearchBoxData.php` on `layout_generate_blocks_after` (frontend)
- Config: `structured_data/organization/*` (is_enabled `1`, name, legal_name, logo, description, alternate_name, founding_date, telephone, email, address/*, contact/*, return_policy/* (is_enabled `0`), social/*), `structured_data/website/is_enabled` `1`, `website/search_box_enabled` `1`, `structured_data/general/id_use_root_domain` `0`
- Logic:
  - `@id` is `<base>#organization` / `#website`; with `id_use_root_domain` the base is the root domain of the store base URL (for store codes in URL)
  - name falls back to store name, logo to the theme header logo; WebSite name falls back to website name, then organization name
  - return policy link, when set, is added as `merchantReturnLink` beside the other fields (system.xml comment says it replaces them; code does not)
- Gotchas:
  - data patches `Setup/Patch/Data/MigrateSearchBoxConfig.php` (old `structured_data/search_box/is_enabled` → `website/search_box_enabled`, value mirrored into `website/is_enabled`) and `MigrateSocialProfilesConfig.php` (`structured_data/social/*` → `structured_data/organization/social/*`)
  - Google retired the sitelinks search box; the SearchAction is kept but marked deprecated in system.xml

### 3. Breadcrumbs (IPET-1570)

- Entry: `Plugin/Framework/View/Element/Template/AddBreadcrumbsToDataProvider.php`, around `assign()` on every Template block, global `etc/di.xml`, sortOrder 20
- Config: `structured_data/breadcrumbs/is_enabled` `1`, `include_homepage` `0`
- Logic:
  - fires when a block assigns `crumbs` (the breadcrumbs block); item without link gets the current URL
  - exceptions are logged and swallowed

### 4. FAQ page from accordion components (IPET-2859)

- Entry: `Observer/{Category,Product,Cms}/AddAccordionComponentToFaqPage.php` on `catalog_controller_category_init_after`, `catalog_controller_product_init_after`, `cms_page_render`; `Observer/AddFaqPageData.php` on `layout_generate_blocks_after`
- Config: `structured_data/faq_page/is_enabled`, `is_enabled_on_cms_page`, `is_enabled_on_category`, `is_enabled_on_product`, all default `1`
- Logic:
  - `Provider/Data/FaqPage.php` takes question lists from the `questionLists` DI argument (`QuestionListInterface`); other modules add sources there
  - `AccordionComponentQuestionList` parses the entity's `content_constructor_content` JSON: `accordion` components → `headline` / stripped `content`
- Gotchas:
  - the init observers must run before `layout_generate_blocks_after`; questions are stored in the shared list instance

### 5. Category page: products, ItemList, CollectionPage (SCAFA-1610, TOYS-1788, TOYS-1824)

- Entry: `Plugin/Catalog/Block/Product/ListProduct/AddProductsDataToCategoryPage.php` (sortOrder 10) and `AddListItemsDataToCategoryPage.php` (sortOrder 20), after `getLoadedProductCollection`, global; `Observer/AddCollectionPageData.php` (frontend, `catalog_category_view` only)
- Config: `structured_data/category_page/include_products` `1`, `include_list_item` `0` (0 disabled, 2 URLs only, 1 full product data; `Model/Config/Source/CategoryListItemMode.php`), `is_collection_page_enabled` (no default → off), `show_rating` `0`
- Logic:
  - `include_products` adds a full Product node per listed product (`product_<id>`); `setStructuredDataCalculated(true)` on the block prevents a second run
  - `Model/Product/StructuredDataPreloader.php` loads index rows, salable statuses, attributes, media gallery, canonical URLs and rule end dates for the whole collection to avoid per-product queries
  - CollectionPage takes name from meta title (fallback name), description from meta description, and references `website`, `organization`, `breadcrumbs`, `item_list` by `@id` if those nodes exist
- Gotchas:
  - only runs with a `current_category`; search result lists are not covered
  - `removeReviewAndAggregateRating()` handles simple and grouped data only; configurable data is a list of nodes, so its ratings stay when `category_page/show_rating` is `0`

### 6. Product data and type resolvers (IPET-2446, HAAR-4291, IPET-3698, IPET-3790, MU-382)

- Entry: `Observer/AddStructuredDataToProductView.php` on `controller_action_postdispatch_catalog_product_view` → `Provider/Data/Product.php::getProductData()`
- Config: `structured_data/product_page/is_enabled` `1`, `show_rating` `1`, `default_price_valid_until_enabled` `0`, `description_max_length` `5000`, `attributes/{description,brand,manufacturer,gtin13}` (description → `description`), `audience/*` (is_enabled not set → off), `grouped/*`, `configurable/*` (see `etc/config.xml`)
- Logic:
  - `Provider/Data/Product/TypeResolverPool.php`: `configurable` and `grouped` resolvers from `etc/di.xml`, `DefaultResolver` for every other type
  - `DefaultResolver`: Product with `@id` `<canonical url>#product`, offer from `final_price`, availability, `priceValidUntil` = active special price end → catalog rule `earliest_end_date` (NOT LOGGED IN group) → optional +1 year; up to 10 latest approved reviews and the review summary
  - `Configurable`: one offer per used product with the parent URL; optional `ProductGroup` (`variesBy` from attribute `varies_by`, `hasVariant` with variant attributes named by `vary_attribute_code` or the attribute code, HAAR-4291); returns `[group, product]`
  - `Grouped`: one Product per associated product; optional ProductGroup with `isVariantOf`, rating from parent or the weighted variant ratings and up to 10 latest reviews (IPET-3790)
  - `CompositeAttribute`: `description`, `brand` (as `Brand`), `manufacturer`, `gtin13` from configured attributes; `preload_only` entries only add the audience attributes to the collection select; values are HTML-escaped
- Gotchas:
  - config helpers read store scope without store ID; the indexer works only because `Model/Indexer/Product/IndexDataGenerator.php` switches the current store per batch, so keep that switch when refactoring
  - `DefaultResolver`/`Configurable` cache per product/store in memory; `TypeResolverPool::resetCache()` after each indexer batch prevents OOM in cron (KRA-2549)
  - with `configurable/display_product_group_element` = 0 and ratings present, `Configurable::execute()` returns a first node with only `aggregateRating`/`review` and no `@type`
  - attribute add-ons on child collections: `Plugin/ConfigurableProduct/.../AddAttributesToUsedProducts.php` (after `getUsedProductCollection`) and `Plugin/GroupedProduct/.../AddAttributesToAssociatedProducts.php` (after `getAssociatedProductCollection`, adds `url_key` + configured attributes), both global sortOrder 10

### 7. Product structured data indexer (IPET-2446, MGS-5748, HAAR-5519, FZ-1117, IPET-3866)

- Why: generating offers, reviews and variants on every page view was too slow
- Entry: `etc/indexer.xml` / `etc/mview.xml` id `product_structured_data`, `Model/Indexer/Product.php`; `Action/Full.php`, `Action/Rows.php`; `Cron/DailyCatalogUpdate.php` (`etc/crontab.xml`, schedule from config) marks the indexer invalid
- Config: `product_page/is_indexing_enabled` `1` (default scope only), `indexer_cron_schedule` `0 1 * * *`, `cache_lifetime` `0`; batch size from `env.php` `indexer/batch_size/product_structured_data`, default 1000
- DB: `product_structured_data_index` and `_replica` (`product_id`, `store_id`, serialized `data`, `updated_at`)
- Logic:
  - full: fills the replica per store dimension (parallel via `ProcessManager`), swaps tables with `ActiveTableSwitcher`, then purges full page cache only for products whose row changed or disappeared (`TableMaintainer::getChangedProductIds()`, HAAR-5519)
  - rows: adds parent IDs from `catalog_product_relation`, rebuilds through a temporary table, deletes and reinserts rows per store, registers product cache tags
  - only enabled and visible products are indexed; mview subscribes to product entity/EAV/tier price tables and `catalogrule_product_price` (FZ-1117)
  - bundle price caches are reset per batch and product `price_type`/`tax_class_id` are selected so dynamic bundle prices are not 0.00 (IPET-3866, ticket still in review)
  - at render, `Provider/Data/Product.php` reads the index row, falls back to live generation, applies modifiers, then resolves image URLs; with `cache_lifetime` > 0 the result is cached per product/store/currency (default off, MGS-5795)
- Gotchas:
  - the daily invalidation exists because prices, rule dates and `priceValidUntil` change with time without any entity save
  - index rows hold image file names, not URLs (`ImageUrlResolver` + `GalleryImageUrls`, image id `product_page_image_large`); event `google_structured_data_product_image_url_before` is observed by `magesuite-lazy-resize` (`RegisterImageFileSize`) to register file sizes (MGS-5842)
  - `Model/ResourceModel/Index.php` builds the table name with `AdapterInterface::getTableName()`, which ignores a table prefix
  - offers/price in the index are in the store's currency at index time; the render cache key includes currency, the index does not
  - event `product_structured_index_collection_before_load` lets projects change the indexed collection

### 8. Render-time modifiers: shipping details and offer availability (LP-2077, LP-2424, MGS-5890)

- Entry: `Provider/Data/Product/ModifiersPool.php` (`etc/di.xml`): `Modifier/DeliveryData.php` (10), `Modifier/RefreshOfferAvailability.php` (1000)
- Config: `product_page/delivery_data/*` (is_enabled `0`, business_days, cutoff_time, handling/transit time + unit), `product_page/refresh_offer_availability` `0`
- Logic:
  - DeliveryData: one `OfferShippingDetails` per active carrier with a fixed `price` config whose allowed countries include the website default country; rate converted to the display currency (MGS-5890)
  - RefreshOfferAvailability: overrides every Offer's `availability` from the MSI stock index by SKU, so stock changes show before the next reindex
- Gotchas:
  - modifiers run after the index read and are not stored in the index
  - `DeliveryData::processGrouped()` reads `['offers']` from every node; with `grouped/display_product_group_element` = 1 the first node is the ProductGroup without offers, which should end in a TypeError on grouped product pages (tests call `generateProductData()` and skip modifiers)
  - `BusinessDays` uses `jddayofweek()` (ext-calendar, not declared in composer.json)

### 9. Attribute admin fields (HAAR-4291, IPET-3790)

- Entry: `Plugin/Adminhtml/Product/Attribuite/Edit/Tab/Front/AddGoogleStructuredData.php`, after `setForm`, `etc/adminhtml/di.xml`, sortOrder 200
- DB: `catalog_eav_attribute.varies_by`, `vary_attribute_code`, `use_in_structured_data`, `structured_data_description`
- Logic:
  - `varies_by` options from the `variesByTypes` DI argument (color, size, suggestedAge, suggestedGender, material, pattern)
  - `use_in_structured_data` attributes become `additionalProperty` `PropertyValue` entries (`AdditionalProperty/FlaggedAttributes.php`); `structured_data_description` is plain text or JSON by store code with fallback to the website's default store
- Gotchas:
  - the fieldset is placed after ElasticSuite's `elasticsuite_catalog_attribute_advanced_fieldset`

## Not covered

- Read: all `etc/`, observers, plugins, providers, indexer, batch loaders, helpers and patches. Skimmed only: `DeliveryData/HandlingTime.php`, `TransitTime.php`, `Model/Config/Source/*`, test bodies

## Known inaccuracies

- `etc/changelog.xml` stops at 3.3.0 and cites IPET-487 for "Add provider for FAQ"; IPET-487 is an unrelated order export ticket
- `etc/module.xml` declares only `Magento_Catalog` although the code uses ConfigurableProduct, GroupedProduct, Bundle, Review, CatalogRule, UrlRewrite, MSI and Theme classes
- system.xml says the return policy link replaces the other return policy fields; the code adds it beside them

## Tests

- `Test/Integration/`: index data generator (stores, tax, bundle price), table maintainer, product provider (simple/configurable/grouped, ProductGroup, reviews, delivery data, images), category plugins, CollectionPage, Organization, Website, SearchBox, Breadcrumbs, FAQ, audience, attribute value resolution
- `Test/Unit/`: container, JsonLdCreator, DeliveryData, RefreshOfferAvailability, CompositeAttribute, Breadcrumbs, description resolver
- `vendor/bin/phing tests:integration -Dfolder=vendor/creativestyle/magesuite-google-structured-data/Test/` (run as in `mgs-cli`)
- `ProductTest` goes through the rows indexer (`executeRow()`) for several cases
- Not covered: modifiers on grouped/configurable output through `getProductData()`, the JSON-LD injection with full page cache (`TableMaintainerTest` covers only the changed-product detection)
