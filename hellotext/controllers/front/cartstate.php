<?php
/**
 * The visitor's own cart, for the storefront script to compare with what it last reported to Hellotext.
 * Read with the visitor's cookie and never cached.
 *
 * @license Hellotext Module License (see LICENSE)
 */
class HellotextCartstateModuleFrontController extends ModuleFrontController
{
    public $auth = false;
    public $guestAllowed = true;
    public $ajax = true;

    public function initContent()
    {
        $idShop = (int) $this->context->shop->id;
        $items = [];
        $cart = $this->context->cart;

        if (HellotextConfig::isConnected($idShop) && Validate::isLoadedObject($cart) && !$cart->orderExists()) {
            $currency = $this->context->currency->iso_code;
            foreach ($cart->getProducts() ?: [] as $line) {
                $idAttribute = (int) $line['id_product_attribute'];
                $parent = [
                    'reference' => HellotextConfig::reference($idShop, 'product', $line['id_product']),
                    'source' => 'prestashop',
                    'name' => $line['name'],
                ];
                $product = $idAttribute
                    ? ['reference' => HellotextConfig::reference($idShop, 'combination', $idAttribute), 'source' => 'prestashop',
                       'name' => trim($line['name'] . (empty($line['attributes']) ? '' : ' - ' . $line['attributes'])), 'product' => $parent]
                    : $parent;
                if (!empty($line['reference'])) {
                    $product['sku'] = $line['reference'];
                }

                $items[] = [
                    'product' => $product,
                    'quantity' => (int) $line['cart_quantity'],
                    'price' => ['amount' => number_format((float) $line['price_wt'], 6, '.', ''), 'currency' => $currency],
                ];
            }
        }

        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        echo json_encode(['items' => $items], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
}
