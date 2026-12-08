# MageSuite_PerformanceProduct

## Overview

- Module: `MageSuite_PerformanceProduct`
- Namespace: `MageSuite\PerformanceProduct`
- Package: `creativestyle/magesuite-performance-product`
- GitLab repo: `magesuite/performance-product`
- Project: reusable MageSuite module
- Depends on:
  - `Magento_ConfigurableProduct`: swatch config block, used products, super link table, replaced identities plugin
  - `Magento_Catalog`, `Magento_Bundle`, `Magento_GroupedProduct`, `Magento_CatalogRule`, `Magento_Customer`, `Magento_Eav`, `Magento_Review`, `Magento_PageCache`, `Magento_Swatches`: plugin targets and tables (none declared in `module.xml` sequence)
  - `MagePal_GoogleAnalytics4` (optional, not declared): the category preloading on PDP only runs when called from its data layer block
- Admin config: MageSuite tab, section `product_performance` (default scope only, because the section and groups hide website/store scope)
- ACL: `MageSuite_PerformanceProduct::config_performance`
- Config reader: `Helper/Configuration.php`

## Summary

Collection of storefront performance optimisations for products: preloads configurable children/parents, bundle selections and product categories for whole collections in single queries, replaces the core per-product cache-identity plugins of configurable and bundle products with versions using that preloaded data, and loads all EAV option labels in one cached query. On product tiles it can drop swatch option prices from the rendered JSON and fetch them asynchronously from a cacheable `performance/swatches/prices` endpoint. It also memoises tax price and excluded-website lookups per request, skips full cache cleaning by the catalog rule indexer when no active rules exist, cleans parent configurable cache tags when a child is saved, and adds an index on `review_entity_summary`.

## Features

### 1. Async swatch prices and child images on tiles

- Why: building `optionPrices` for every configurable tile slows down category pages
- Entry: `Plugin/ConfigurableProduct/Block/Product/View/Type/Configurable/DisableSwatchesOptionPrices.php`, around `getJsonConfig`, `etc/frontend/di.xml`, no sortOrder; controller `Controller/Swatches/Prices.php` (GET `performance/swatches/prices/product_id/<id>`, `etc/frontend/routes.xml`); JS mixin `view/frontend/web/js/swatch-async-prices.js` on `Magento_Swatches/js/swatch-renderer` and `MageSuite_ServerSideSwatches/js/swatch-renderer`
- Config: `product_performance/swatches/async_option_prices` (default `1`), `product_performance/swatches/preload_child_products_images` (default `1`)
- Logic:
  - never touches `catalog_product_view` (PDP keeps the core config)
  - async on: the config is rebuilt without `optionPrices`; the mixin fills placeholder prices, then fetches real prices on the first click/change
  - images: with preload on, adds per-child images incl. `tile`/`tile2x` URLs (`category_page_grid`, `category_page_grid_x2`); with it off, `images` is emptied even when async prices are off
  - the controller returns prices of enabled children (`Model/Command/Swatches/GetOptionPrices.php`) with public cache headers (FPC TTL) and the product's `X-Magento-Tags` minus `cat_p`; 404 for unknown or non-configurable IDs
- Gotchas:
  - `getConfigWithPrices()` duplicates core `Configurable::getJsonConfig()`; keys added to core config in a Magento upgrade are missing on tiles until copied here (e.g. `salable` handling for 2.4.4+)
  - `creativestyle/magesuite-lowest-price-logger-frontend` adds lowest prices through an after plugin on `GetOptionPrices::execute()`

### 2. Preloaded parent/child IDs and optimised cache identities (LOWA-148, MGS-5886)

- Why: the core identity plugins query parents/selections per product and produce huge `X-Magento-Tags` headers (configurables with 64–128 children)
- Entry: after `getItems` on `Magento\Catalog\Model\ResourceModel\Product\Collection`: `Plugin/Catalog/Model/ResourceModel/Product/Collection/PreloadChildrenForConfigurableProducts.php`, `PreloadSelectionForBundleProducts.php`; after `getIdentities` on `Magento\Catalog\Model\Product`: `Plugin/ConfigurableProduct/Model/Plugin/Frontend/ProductIdentitiesExtender.php`, `Plugin/BundleProduct/Model/Plugin/Frontend/ProductIdentitiesExtender.php` (sortOrder 100); all `etc/frontend/di.xml`
- DB: `catalog_product_super_link`, `catalog_product_bundle_selection`, `catalog_product_bundle_option`
- Logic:
  - once per collection (flags `parent_and_children_ids_preloaded`, `selection_ids_preloaded`), sets `children_product_ids` / `parent_product_ids` on configurables/simples and `selection_product_ids` on bundles
  - core plugins `product_identities_extender` (configurable) and `add_bundle_child_identities` (bundle) are disabled in the frontend area
  - simples get `cat_p_<parent>` tags only from preloaded `parent_product_ids`; bundles get `cat_p_<selection>` only for required options whose product has no required options
- Gotchas:
  - a product loaded outside a collection (e.g. by repository) gets no parent/selection tags on the frontend; feature 3 compensates on child save
  - `catalog_product_super_link.parent_id` and the bundle `parent_product_id` hold the link field (`row_id` on Adobe Commerce); the code maps it back to the entity ID, keep that when changing the queries (MGS-5886)

### 3. Clean parent configurable cache on child save (ZJ-777)

- Why: variant price changes were not visible on the PDP because cached parent data (core `UsedProductsCache`) was not invalidated
- Entry: `Observer/CleanParentConfigurableCacheTagsAfterProductSave.php`, `catalog_product_save_commit_after`, `etc/events.xml` (global); logic in `Model/Command/CleanParentConfigurableCacheTags.php`
- Config: `product_performance/configurable_cache/clean_parent_cache_tags_on_child_save`, default `1`
- Logic:
  - simple/virtual children only; cleans `cat_p_<parent>` and `configurable_<parent>` in the app cache and dispatches `clean_cache_by_tags` (FPC/Varnish) with `Model/Cache/Tags.php`
- Gotchas:
  - required because feature 2 disables the core identities plugin; turning it off leaves stale variant prices until the cache expires
  - mass actions and imports that bypass the product model save do not trigger it

### 4. Cached EAV option labels (KRG-2715, MGS-5795)

- Entry: `Plugin/Eav/Model/Entity/Attribute/Source/Table/CacheOptionLabels.php`, around `getSpecificOptions` on `Magento\Eav\Model\Entity\Attribute\Source\Table`, `etc/frontend/di.xml`; invalidation `Observer/InvalidateAttributeOptionLabelsCache.php`, `model_save_commit_after`, `etc/events.xml` (global)
- Config: `product_performance/attributes/cache_attribute_text_values`, default `1`
- Logic:
  - one query loads all options of all attributes with labels for all stores; stored in the EAV cache type under `performance_product_attribute_option_labels` (tag `EAV`) and in memory
  - label for the attribute's store ID (or the current store), falling back to store `0`
  - saving any `Magento\Eav\Model\Entity\Attribute` removes the cache entry
- Gotchas:
  - options are returned in the order of the requested IDs, not by option sort order as in core
  - option changes written directly to the option tables (imports, SQL) stay invisible until the EAV cache is cleaned
  - the commit for the store ID check cites LOWA-100, a size-table feature ticket

### 5. Category preloading (MGS-5249, HAAR-5429)

- Why: MagePal GA4/enhanced ecommerce loads each product's categories separately
- Entry: `Model/Category/AddCategoriesCollectionToProductCollection.php`, called from: after `getLoadedProductCollection` on `Magento\Catalog\Block\Product\ListProduct` (sortOrder 20); on PDP from around `getUsedProducts` on the configurable type (sortOrder -20), after `getSelectionsCollection` on the bundle type (20), after `getAssociatedProducts` on the grouped type (20); all `etc/frontend/di.xml`
- Logic:
  - one query on `catalog_category_product` for all product IDs, one category collection with `name`; each product gets a pre-loaded category collection set through reflection (`setCategoryCollection`, `_productIdCached`)
  - PDP plugins run only on `catalog_product_view` and when `Service/StacktraceAnalyser.php` finds `MagePal\GoogleAnalytics4\Block\Data\Product::_dataLayer` within 10 stack frames
  - `getPreloadedStoreId()` returns `null`; projects can override it to load category names for another store (MGS-5249 hotfix)
- Gotchas:
  - reflection on Magento internals: renaming `Product::setCategoryCollection()`, `Product::$_productIdCached` or `Collection::_setIsLoaded()` in core breaks it at runtime
### 6. Smaller optimisations

- Catalog rule indexer (RK-1350): `Plugin/CatalogRule/Model/Indexer/AbstractIndexer/DisableCacheClearingWhenNoCatalogRulesAreDefined.php`, after `getIdentities`, `etc/di.xml` (global), sortOrder 50; with no active catalog rule returns the dummy tag `CATALOG_RULE_CACHE_TAG` instead of `cat_p`/`cat_c`/`block_html` (an empty array would flush the whole cache)
- Tax price memoisation (KRG-2688): `Plugin/Catalog/Helper/Data/CacheTaxPriceWithinSingleRequest.php`, around `getTaxPrice`, frontend; key is product ID + including-tax flag + price only, so calls differing in addresses, store or rounding get the first result
- Excluded websites memoisation: `Plugin/Customer/Model/ResourceModel/GroupExcludedWebsite/CacheResults.php`, around `getCustomerGroupExcludedWebsites`, frontend
- Fulltext indexer batch size: `Magento\CatalogSearch\Model\Indexer\Fulltext` `batchSize` = 1000, `etc/di.xml`
- `review_entity_summary` index on (`entity_pk_value`, `store_id`, `entity_type`): `Setup/Patch/Schema/AddReviewEntitySummaryIndex.php`

## Dead code

- `Model/ResourceModel/Category/LoadedCollection.php`: no caller found (checked PHP, XML, PHTML in `vendor/creativestyle` and `app/code`)

## Known inaccuracies

- `Setup/Patch/Schema/AddReviewEntitySummaryIndex.php` implements `DataPatchInterface` but sits in the schema patch folder, so it runs as a schema patch; the index is not in a `db_schema.xml`
- `etc/adminhtml/system.xml`: fields declare `showInWebsite`/`showInStore="1"`, but the section and groups do not, so only the default scope is editable while the helper reads at store scope
- `README.md` only links to a Confluence page (not available while writing this file)

## Tests

- `Test/Integration/`: configurable children/parent preloading, bundle selection preloading, option label cache per store and its invalidation, parent cache cleaning on child save (on/off), swatch prices controller
- `Test/Integration/Controller/ProductViewCache.php` (PDP cacheability with Varnish and built-in FPC) does not end in `Test.php`, so PHPUnit does not run it
- `vendor/bin/phing tests:integration -Dfolder=vendor/creativestyle/magesuite-performance-product/Test/` (run as in `mgs-cli`)
- Not covered: tile swatch config rewrite, JS mixin, category preloading, catalog rule identities, tax price and excluded website memoisation
