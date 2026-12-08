<?php
/**
 * What the module's endpoint answers: customers, products and order snapshots, in the shape Hellotext checks.
 * Only what a Hellotext feature needs is sent: no passwords, payment details or full address books.
 *
 * @license Hellotext Module License (see LICENSE)
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class HellotextPayload
{
    const CONTROL_CHARACTERS = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u';
    /** The account PrestaShop's GDPR module moves anonymized customers and their orders to: nobody to contact. */
    const ANONYMOUS_EMAIL = 'anonymous@psgdpr.com';

    /** @var int */
    private $idShop;
    /** @var int */
    private $idLang;
    /** @var Link */
    private $link;
    /** @var string */
    private $timezone;

    public function __construct($idShop, $idLang, Link $link)
    {
        $this->idShop = (int) $idShop;
        $this->idLang = (int) $idLang;
        $this->link = $link;
        $this->timezone = (string) Configuration::get('PS_TIMEZONE', null, null, $this->idShop);
    }

    // Customers -------------------------------------------------------------------------------------------------

    /** Registered (not guest) customers of this shop, after the given ID. */
    public function customers($afterId, $limit)
    {
        $rows = Db::getInstance()->executeS(
            'SELECT id_customer FROM `' . _DB_PREFIX_ . 'customer`
             WHERE id_shop = ' . $this->idShop . ' AND deleted = 0 AND is_guest = 0 AND id_customer > ' . (int) $afterId . "
               AND email <> '" . self::ANONYMOUS_EMAIL . "'" . '
             ORDER BY id_customer ASC LIMIT ' . ((int) $limit + 1)
        ) ?: [];

        return $this->page($rows, 'id_customer', $limit, $afterId, function ($id) {
            return $this->customer($id);
        });
    }

    public function customer($id)
    {
        $customer = new Customer((int) $id);
        if (!Validate::isLoadedObject($customer) || $customer->deleted || $customer->is_guest || (int) $customer->id_shop !== $this->idShop
            || $customer->email === self::ANONYMOUS_EMAIL) {
            return null;
        }

        return [
            'id' => (int) $customer->id,
            'email' => $this->text($customer->email),
            'first_name' => $this->text($customer->firstname),
            'last_name' => $this->text($customer->lastname),
            'phone' => $this->customerPhone((int) $customer->id),
            // Only an explicit newsletter subscription counts as consent.
            'newsletter' => (bool) $customer->newsletter,
        ];
    }

    // Products --------------------------------------------------------------------------------------------------

    public function products($afterId, $limit)
    {
        $rows = Db::getInstance()->executeS(
            'SELECT id_product FROM `' . _DB_PREFIX_ . 'product_shop`
             WHERE id_shop = ' . $this->idShop . ' AND id_product > ' . (int) $afterId . '
             ORDER BY id_product ASC LIMIT ' . ((int) $limit + 1)
        ) ?: [];

        return $this->page($rows, 'id_product', $limit, $afterId, function ($id) {
            return $this->product($id);
        });
    }

    public function product($id)
    {
        $product = new Product((int) $id, false, $this->idLang, $this->idShop);
        if (!Validate::isLoadedObject($product)) {
            return null;
        }

        $combinations = $this->combinations($product);
        $available = $combinations
            ? (bool) array_filter(array_column($combinations, 'available'))
            : $this->available($product, 0);

        return [
            'id' => (int) $product->id,
            'name' => $this->text($product->name) ?: 'Product #' . (int) $product->id,
            'sku' => $this->text($product->reference),
            'currency' => $this->currency(),
            'active' => (bool) $product->active && $product->visibility !== 'none',
            'available' => $available,
            // A product with combinations counts its units on each of them.
            'quantity' => $combinations ? null : $this->quantity($product, 0),
            'price' => $this->amount(Product::getPriceStatic($product->id, true, null, 6)),
            'regular_price' => $this->amount(Product::getPriceStatic($product->id, true, null, 6, null, false, false)),
            'url' => $this->link->getProductLink($product, null, null, null, $this->idLang, $this->idShop),
            'description' => $this->text(strip_tags((string) ($product->description_short ?: $product->description)), 5000),
            'brand' => $product->id_manufacturer ? $this->text(Manufacturer::getNameById((int) $product->id_manufacturer)) : null,
            'categories' => array_values(array_filter(array_map(function ($category) {
                return $this->text($category['name']);
            }, Product::getProductCategoriesFull((int) $product->id, $this->idLang) ?: []))),
            'images' => array_slice(array_values(array_filter(array_map(function ($image) use ($product) {
                return $this->imageUrl($product, (int) $image['id_image']);
            }, Image::getImages($this->idLang, (int) $product->id) ?: []))), 0, 10),
            'combinations' => $combinations,
        ];
    }

    /** The product's combinations, each with its own options, price, stock and image. */
    private function combinations(Product $product)
    {
        $byId = [];
        foreach ($product->getAttributeCombinations($this->idLang) ?: [] as $row) {
            $id = (int) $row['id_product_attribute'];
            if (!isset($byId[$id])) {
                $byId[$id] = ['reference' => $row['reference'], 'options' => []];
            }
            $byId[$id]['options'][] = $row['group_name'] . ' - ' . $row['attribute_name'];
        }

        $combinations = [];
        foreach ($byId as $id => $combination) {
            $image = Product::getCombinationImageById($id, $this->idLang);
            $combinations[] = [
                'id' => $id,
                'name' => $this->text(implode(', ', $combination['options'])),
                'sku' => $this->text($combination['reference']) ?: $this->text($product->reference),
                'price' => $this->amount(Product::getPriceStatic($product->id, true, $id, 6)),
                'regular_price' => $this->amount(Product::getPriceStatic($product->id, true, $id, 6, null, false, false)),
                'available' => $this->available($product, $id),
                'quantity' => $this->quantity($product, $id),
                'image' => $image ? $this->imageUrl($product, (int) $image['id_image']) : null,
                'url' => $this->link->getProductLink($product, null, null, null, $this->idLang, $this->idShop, $id),
            ];
        }

        return $combinations;
    }

    private function available(Product $product, $idProductAttribute)
    {
        if (!(int) Configuration::get('PS_STOCK_MANAGEMENT', null, null, $this->idShop)) {
            return true;
        }

        return StockAvailable::getQuantityAvailableByProduct((int) $product->id, (int) $idProductAttribute, $this->idShop) > 0
            || Product::isAvailableWhenOutOfStock(StockAvailable::outOfStock((int) $product->id, $this->idShop));
    }

    /**
     * The units left to sell, never below 0. Null when the shop does not manage stock or keeps selling the product at
     * zero: no count bounds what a shopper can buy.
     */
    private function quantity(Product $product, $idProductAttribute)
    {
        if (!(int) Configuration::get('PS_STOCK_MANAGEMENT', null, null, $this->idShop)
            || Product::isAvailableWhenOutOfStock(StockAvailable::outOfStock((int) $product->id, $this->idShop))) {
            return null;
        }

        return max(0, (int) StockAvailable::getQuantityAvailableByProduct((int) $product->id, (int) $idProductAttribute, $this->idShop));
    }

    private function imageUrl(Product $product, $idImage)
    {
        $type = method_exists('ImageType', 'getFormattedName') ? ImageType::getFormattedName('large') : 'large_default';
        $rewrite = is_array($product->link_rewrite) ? reset($product->link_rewrite) : $product->link_rewrite;
        $url = $this->link->getImageLink($rewrite, (int) $product->id . '-' . $idImage, $type);

        return strpos($url, '//') === 0 ? 'https:' . $url : $url;
    }

    // Orders ----------------------------------------------------------------------------------------------------

    /** Orders of this shop after the given ID, optionally only those changed since a UTC time. */
    public function orders($afterId, $limit, $updatedAfter = null)
    {
        $where = 'o.id_shop = ' . $this->idShop . ' AND o.id_order > ' . (int) $afterId;
        $since = $updatedAfter ? HellotextTime::fromUtc($updatedAfter, $this->timezone) : null;
        if ($since) {
            $since = pSQL($since);
            $where .= " AND (o.date_upd >= '$since'
                OR EXISTS (SELECT 1 FROM `" . _DB_PREFIX_ . "order_history` h WHERE h.id_order = o.id_order AND h.date_add >= '$since')
                OR EXISTS (SELECT 1 FROM `" . _DB_PREFIX_ . "order_slip` s WHERE s.id_order = o.id_order AND s.date_add >= '$since'))";
        }

        $rows = Db::getInstance()->executeS(
            'SELECT o.id_order FROM `' . _DB_PREFIX_ . 'orders` o WHERE ' . $where . ' ORDER BY o.id_order ASC LIMIT ' . ((int) $limit + 1)
        ) ?: [];

        return $this->page($rows, 'id_order', $limit, $afterId, function ($id) {
            return $this->order($id);
        });
    }

    public function order($id)
    {
        $order = new Order((int) $id);
        if (!Validate::isLoadedObject($order) || (int) $order->id_shop !== $this->idShop) {
            return null;
        }

        $items = [];
        foreach ($order->getProducts() ?: [] as $line) {
            if ((int) $line['product_quantity'] <= 0) {
                continue;
            }
            $items[] = [
                'product_id' => (int) $line['product_id'],
                'combination_id' => (int) $line['product_attribute_id'],
                'name' => $this->text($line['product_name']) ?: 'Product #' . (int) $line['product_id'],
                'sku' => $this->text($line['product_reference']),
                'quantity' => (int) $line['product_quantity'],
                'price' => $this->amount($line['unit_price_tax_incl']),
            ];
        }

        $customer = new Customer((int) $order->id_customer);
        $address = new Address((int) $order->id_address_delivery);
        // An anonymized order keeps its totals for reporting but has no buyer to contact, and no visit to tie it
        // to: the session stored at checkout would lead back to the shopper who asked to be forgotten.
        $anonymized = $customer->email === self::ANONYMOUS_EMAIL;
        if ($anonymized) {
            $customer = new Customer();
            $address = new Address();
        }
        $facts = $this->lifecycle($order);
        $slips = Db::getInstance()->getRow(
            'SELECT SUM(total_products_tax_incl + total_shipping_tax_incl) AS refunded, MAX(date_add) AS last_at
             FROM `' . _DB_PREFIX_ . 'order_slip` WHERE id_order = ' . (int) $order->id
        );
        $refunded = (float) $slips['refunded'];
        // A full refund through the "Refunded" state, without credit slips.
        if ($refunded <= 0 && (int) $order->current_state === (int) Configuration::get('PS_OS_REFUND')) {
            $refunded = (float) $order->total_paid_tax_incl;
        }
        $state = new OrderState((int) $order->current_state, $this->idLang);
        $session = Db::getInstance()->getValue('SELECT session FROM `' . _DB_PREFIX_ . Hellotext::SESSION_TABLE . '` WHERE id_order = ' . (int) $order->id);

        return [
            'order_id' => (int) $order->id,
            'reference' => HellotextConfig::reference($this->idShop, 'order', $order->id),
            'number' => $this->text($order->reference) ?: '#' . (int) $order->id,
            'currency' => Currency::getIsoCodeById((int) $order->id_currency),
            'total_paid' => $this->amount($order->total_paid_tax_incl),
            'total_refunded' => $this->amount(min($refunded, (float) $order->total_paid_tax_incl)),
            'payment' => $this->text($order->payment),
            'delivery' => 'deliver',
            'state' => Validate::isLoadedObject($state) ? $this->text($state->name) : null,
            'customer_id' => Validate::isLoadedObject($customer) && !$customer->is_guest ? (int) $customer->id : null,
            'customer_email' => Validate::isLoadedObject($customer) ? $this->text($customer->email) : null,
            'customer_phone' => Validate::isLoadedObject($address) ? $this->text($address->phone_mobile ?: $address->phone) : null,
            'customer_first_name' => Validate::isLoadedObject($customer) ? $this->text($customer->firstname) : null,
            'customer_last_name' => Validate::isLoadedObject($customer) ? $this->text($customer->lastname) : null,
            'session' => !$anonymized && $session ? $session : null,
            'created_at' => HellotextTime::toUtc($order->date_add, $this->timezone),
            'updated_at' => HellotextTime::latest([
                HellotextTime::toUtc($order->date_upd, $this->timezone),
                $facts['last_at'],
                HellotextTime::toUtc($slips['last_at'], $this->timezone),
            ]),
            'paid_at' => $facts['paid_at'],
            'shipped_at' => $facts['shipped_at'],
            'delivered_at' => $facts['delivered_at'],
            'cancelled_at' => $facts['cancelled_at'],
            'shipping_address' => $this->address($address),
            'items' => $items,
        ];
    }

    /**
     * A cart whose shopper reached the checkout, with the buyer it has by then (a customer or a guest who gave
     * their email). Null for a cart of another shop, without a buyer, anonymized or empty.
     */
    public function cart($id)
    {
        $cart = new Cart((int) $id);
        if (!Validate::isLoadedObject($cart) || (int) $cart->id_shop !== $this->idShop || !$cart->id_customer) {
            return null;
        }
        $customer = new Customer((int) $cart->id_customer);
        if (!Validate::isLoadedObject($customer) || $customer->email === self::ANONYMOUS_EMAIL) {
            return null;
        }

        // Cart prices follow the request's currency, not the cart's: price it in the cart's own.
        $context = Context::getContext();
        $currency = $context->currency;
        $context->currency = Currency::getCurrencyInstance((int) $cart->id_currency);
        try {
            $lines = $cart->getProducts() ?: [];
        } finally {
            $context->currency = $currency;
        }

        $items = [];
        foreach ($lines as $line) {
            if ((int) $line['cart_quantity'] <= 0) {
                continue;
            }
            $items[] = [
                'product_id' => (int) $line['id_product'],
                'combination_id' => (int) $line['id_product_attribute'],
                'name' => $this->text($line['name']) ?: 'Product #' . (int) $line['id_product'],
                'sku' => $this->text($line['reference']),
                'quantity' => (int) $line['cart_quantity'],
                'price' => $this->amount($line['price_wt']),
            ];
        }
        if (!$items) {
            return null;
        }

        $address = new Address((int) $cart->id_address_delivery);
        $updatedAt = HellotextTime::toUtc($cart->date_upd, $this->timezone);

        return [
            'cart_id' => (int) $cart->id,
            'reference' => HellotextConfig::reference($this->idShop, 'cart', $cart->id),
            'currency' => Currency::getIsoCodeById((int) $cart->id_currency),
            'ordered' => (bool) $cart->orderExists(),
            'customer_id' => !$customer->is_guest ? (int) $customer->id : null,
            'customer_email' => $this->text($customer->email),
            'customer_phone' => Validate::isLoadedObject($address) ? $this->text($address->phone_mobile ?: $address->phone) : null,
            'customer_first_name' => $this->text($customer->firstname),
            'customer_last_name' => $this->text($customer->lastname),
            'created_at' => $updatedAt,
            'updated_at' => $updatedAt,
            'shipping_address' => $this->address($address),
            'items' => $items,
        ];
    }

    private function address(Address $address)
    {
        return Validate::isLoadedObject($address) ? [
            'country' => Country::getIsoById((int) $address->id_country),
            'state' => $address->id_state ? State::getNameById((int) $address->id_state) : null,
            'city' => $address->city,
            'street' => trim($address->address1 . ' ' . $address->address2),
            'postal_code' => $address->postcode,
        ] : null;
    }

    /**
     * When the order first reached each fact, read from its state history. A cancellation counts only while
     * the order stays cancelled; one later reactivated was not cancelled in the end.
     */
    private function lifecycle(Order $order)
    {
        $history = Db::getInstance()->executeS(
            'SELECT h.id_order_state, h.date_add, s.paid, s.shipped FROM `' . _DB_PREFIX_ . 'order_history` h
             INNER JOIN `' . _DB_PREFIX_ . 'order_state` s ON s.id_order_state = h.id_order_state
             WHERE h.id_order = ' . (int) $order->id . ' ORDER BY h.date_add ASC, h.id_order_history ASC'
        ) ?: [];

        $delivered = (int) Configuration::get('PS_OS_DELIVERED');
        $cancelled = [(int) Configuration::get('PS_OS_CANCELED'), (int) Configuration::get('PS_OS_ERROR')];
        $facts = ['paid_at' => null, 'shipped_at' => null, 'delivered_at' => null, 'cancelled_at' => null, 'last_at' => null];

        foreach ($history as $row) {
            $at = HellotextTime::toUtc($row['date_add'], $this->timezone);
            $facts['last_at'] = $at;
            if ((int) $row['paid'] && !$facts['paid_at']) {
                $facts['paid_at'] = $at;
            }
            if ((int) $row['shipped'] && !$facts['shipped_at']) {
                $facts['shipped_at'] = $at;
            }
            if ((int) $row['id_order_state'] === $delivered && !$facts['delivered_at']) {
                $facts['delivered_at'] = $at;
            }
            if (in_array((int) $row['id_order_state'], $cancelled, true)) {
                $facts['cancelled_at'] = $facts['cancelled_at'] ?: $at;
            } else {
                $facts['cancelled_at'] = null;
            }
        }

        // A delivered order was shipped, even when its shipping state was skipped.
        if ($facts['delivered_at'] && !$facts['shipped_at']) {
            $facts['shipped_at'] = $facts['delivered_at'];
        }

        return $facts;
    }

    // Helpers ---------------------------------------------------------------------------------------------------

    /** One page of records: `limit + 1` rows tell whether there is more. Unreadable records are skipped. */
    private function page(array $rows, $key, $limit, $afterId, callable $build)
    {
        $ids = array_map('intval', array_column($rows, $key));
        $hasMore = count($ids) > $limit;
        $ids = array_slice($ids, 0, $limit);

        return [
            'items' => array_values(array_filter(array_map($build, $ids))),
            'has_more' => $hasMore,
            'next_cursor' => $ids ? end($ids) : (int) $afterId,
        ];
    }

    private function customerPhone($idCustomer)
    {
        $row = Db::getInstance()->getRow(
            'SELECT phone_mobile, phone FROM `' . _DB_PREFIX_ . 'address`
             WHERE id_customer = ' . (int) $idCustomer . ' AND deleted = 0 ORDER BY date_upd DESC'
        );

        return $row ? $this->text($row['phone_mobile'] ?: $row['phone']) : null;
    }

    private function currency()
    {
        return Currency::getIsoCodeById((int) Configuration::get('PS_CURRENCY_DEFAULT', null, null, $this->idShop));
    }

    /** Amounts as decimal strings: floats would lose precision on the way. */
    private function amount($value)
    {
        return number_format(max(0, (float) $value), 6, '.', '');
    }

    /** Text Hellotext can store: no control characters, at most `limit` bytes, null when empty. */
    private function text($value, $limit = 255)
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim(preg_replace(self::CONTROL_CHARACTERS, '', html_entity_decode($value, ENT_QUOTES, 'UTF-8')) ?: '');

        return $value === '' ? null : mb_strcut($value, 0, $limit, 'UTF-8');
    }
}
