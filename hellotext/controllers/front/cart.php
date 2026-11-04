<?php
/**
 * Opens a cart Hellotext proposed (an abandoned cart, a cross-sell) in this shop and sends the shopper to the
 * checkout. The link is signed by Hellotext and valid for 30 days, so nobody can change its products or
 * quantities. Products no longer available are left out; the shop's own checkout checks the rest.
 *
 * @license Hellotext Module License (see LICENSE)
 */
class HellotextCartModuleFrontController extends ModuleFrontController
{
    const TTL = 2592000;
    const MAX_ITEMS = 50;

    public $auth = false;
    public $guestAllowed = true;

    public function postProcess()
    {
        $idShop = (int) $this->context->shop->id;
        $items = (string) Tools::getValue('items');
        $timestamp = (int) Tools::getValue('ts');
        $secret = HellotextConfig::get('API_KEY', $idShop);
        $signature = (string) Tools::getValue('sig');

        $valid = $secret !== '' && preg_match('/\A\d+:\d+:\d+(,\d+:\d+:\d+){0,' . (self::MAX_ITEMS - 1) . '}\z/', $items)
            && abs(time() - $timestamp) <= self::TTL
            && hash_equals(HellotextSigner::cart($secret, $items, $timestamp), $signature);

        if (!$valid) {
            Tools::redirect($this->context->link->getPageLink('index', true));
        }

        $cart = $this->cart();
        foreach (explode(',', $items) as $item) {
            list($idProduct, $idProductAttribute, $quantity) = array_map('intval', explode(':', $item));
            $product = new Product($idProduct, false, (int) $this->context->language->id, $idShop);
            if (!Validate::isLoadedObject($product) || !$product->active || $quantity < 1) {
                continue;
            }

            // Replaces the line's quantity instead of adding to what the shopper already had.
            $current = $cart->getProductQuantity($idProduct, $idProductAttribute);
            $difference = $quantity - (int) $current['quantity'];
            if ($difference !== 0) {
                $cart->updateQty(abs($difference), $idProduct, $idProductAttribute ?: null, false, $difference > 0 ? 'up' : 'down');
            }
        }

        // The campaign's session goes along, or the checkout would take the shopper's older visit.
        $session = Hellotext::session();
        Tools::redirect($this->context->link->getPageLink('order', true, null, $session !== '' ? ['hello_session' => $session] : []));
    }

    /** The shopper's current cart, or a new one tied to their visit. */
    private function cart()
    {
        $context = $this->context;
        if (Validate::isLoadedObject($context->cart) && !$context->cart->orderExists()) {
            return $context->cart;
        }

        $cart = new Cart();
        $cart->id_shop = (int) $context->shop->id;
        $cart->id_shop_group = (int) $context->shop->id_shop_group;
        $cart->id_lang = (int) $context->language->id;
        $cart->id_currency = (int) $context->currency->id;
        $cart->id_customer = (int) $context->customer->id;
        $cart->id_guest = (int) $context->cookie->id_guest;
        if ($context->customer->isLogged()) {
            $cart->id_address_delivery = (int) Address::getFirstCustomerAddressId((int) $context->customer->id);
            $cart->id_address_invoice = $cart->id_address_delivery;
            $cart->secure_key = $context->customer->secure_key;
        }
        $cart->add();

        $context->cart = $cart;
        $context->cookie->id_cart = (int) $cart->id;
        $context->cookie->write();

        return $cart;
    }
}
