<?php
/**
 * What the storefront page tells Hellotext.js: the business, the product being viewed, and the signed-in
 * customer with Hellotext's proof that the shop vouches for them. The cart is read separately, by the page,
 * so a page cache cannot show one visitor's cart to another.
 *
 * @license Hellotext Module License (see LICENSE)
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class HellotextStorefront
{
    const SDK_URL = 'https://cdn.jsdelivr.net/npm/@hellotext/hellotext@3/dist/hellotext.js';
    const MAX_COMBINATIONS = 200;

    public static function render(Module $module, Context $context)
    {
        $idShop = (int) $context->shop->id;
        if (!HellotextConfig::isApproved($idShop)) {
            return '';
        }

        $config = [
            'businessId' => HellotextConfig::get('BUSINESS_ID', $idShop),
            'apiRoot' => HellotextConfig::apiRoot($idShop),
            'sdkUrl' => getenv('HELLOTEXT_SDK_URL') ?: self::SDK_URL,
            'installationKey' => HellotextConfig::get('INSTALLATION_KEY', $idShop),
            'currency' => $context->currency->iso_code,
            'cartUrl' => $context->link->getModuleLink('hellotext', 'cartstate', [], true),
            // The signed-in proof is fetched per visit, never rendered here: this page can be cached.
            'identityUrl' => $context->link->getModuleLink('hellotext', 'identity', [], true),
            'product' => self::product($context, $idShop),
            'pageSection' => self::pageSection($context->controller),
            // Same origin as the page, as browsers require for Push.
            'pushWorkerUrl' => $module->getPathUri() . 'views/js/hellotext-sw.js',
            // The purchased cart is gone: its lines were bought, not removed.
            'orderConfirmation' => $context->controller instanceof OrderConfirmationController,
        ];

        $context->controller->registerJavascript('hellotext-storefront', 'modules/hellotext/views/js/hellotext.js', ['position' => 'bottom', 'priority' => 200]);

        return '<script type="application/json" id="hellotext-config">'
            . json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
            . '</script>';
    }

    /** The kind of page, as Hellotext.js names it: other pages have none. */
    private static function pageSection($controller)
    {
        if ($controller instanceof IndexController) {
            return 'homepage';
        }
        if ($controller instanceof CategoryController) {
            return 'product_collection';
        }

        return $controller instanceof ProductController ? 'product_details' : null;
    }

    /** The product page's product, and each combination the shopper can pick. */
    private static function product(Context $context, $idShop)
    {
        $controller = $context->controller;
        if (!$controller instanceof ProductController || !method_exists($controller, 'getProduct')) {
            return null;
        }

        $product = $controller->getProduct();
        if (!Validate::isLoadedObject($product)) {
            return null;
        }

        $idLang = (int) $context->language->id;
        $name = is_array($product->name) ? reset($product->name) : $product->name;
        $parent = [
            'reference' => HellotextConfig::reference($idShop, 'product', $product->id),
            'source' => 'prestashop',
            'name' => $name,
            'sku' => $product->reference ?: null,
            'price' => self::price($context, $product->id, null),
        ];

        $combinations = [];
        $options = [];
        foreach ($product->getAttributeCombinations($idLang) ?: [] as $row) {
            $options[(int) $row['id_product_attribute']][] = $row['group_name'] . ' - ' . $row['attribute_name'];
        }
        foreach (array_slice($options, 0, self::MAX_COMBINATIONS, true) as $id => $labels) {
            $combinations[(string) $id] = [
                'reference' => HellotextConfig::reference($idShop, 'combination', $id),
                'source' => 'prestashop',
                'name' => $name . ' - ' . implode(', ', $labels),
                'price' => self::price($context, $product->id, $id),
                'product' => $parent,
            ];
        }

        return [
            'parent' => $parent,
            'combinations' => (object) $combinations,
            'selected' => (string) (int) (Tools::getValue('id_product_attribute') ?: Product::getDefaultAttribute($product->id)),
        ];
    }

    private static function price(Context $context, $idProduct, $idProductAttribute)
    {
        return [
            'amount' => number_format(Product::getPriceStatic((int) $idProduct, true, $idProductAttribute, 6), 6, '.', ''),
            'currency' => $context->currency->iso_code,
        ];
    }
}
