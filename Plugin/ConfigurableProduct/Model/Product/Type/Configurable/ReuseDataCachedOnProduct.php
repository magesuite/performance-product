<?php

declare(strict_types=1);

namespace MageSuite\PerformanceProduct\Plugin\ConfigurableProduct\Model\Product\Type\Configurable;

class ReuseDataCachedOnProduct
{
    protected const string USED_PRODUCTS_DATA_KEY = '_cache_instance_products';
    protected const string CONFIGURABLE_OPTIONS_DATA_KEY = '_cache_instance_configurable_options';

    public function aroundGetUsedProducts(\Magento\ConfigurableProduct\Model\Product\Type\Configurable $subject, callable $proceed, $product, $requiredAttributeIds = null): array
    {
        if ($requiredAttributeIds !== null) {
            return $proceed($product, $requiredAttributeIds);
        }

        if (!$product->hasData(self::USED_PRODUCTS_DATA_KEY)) {
            $product->setData(self::USED_PRODUCTS_DATA_KEY, $proceed($product));
        }

        return $product->getData(self::USED_PRODUCTS_DATA_KEY);
    }

    public function aroundGetConfigurableOptions(\Magento\ConfigurableProduct\Model\Product\Type\Configurable $subject, callable $proceed, $product): array
    {
        if (!$product->hasData(self::CONFIGURABLE_OPTIONS_DATA_KEY)) {
            $product->setData(self::CONFIGURABLE_OPTIONS_DATA_KEY, $proceed($product));
        }

        return $product->getData(self::CONFIGURABLE_OPTIONS_DATA_KEY);
    }
}
