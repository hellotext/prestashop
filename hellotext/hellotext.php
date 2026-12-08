<?php
/**
 * Hellotext for PrestaShop.
 *
 * Connects the shop to a Hellotext business: loads Hellotext.js on the storefront, tells Hellotext when orders,
 * products and customers change, and answers Hellotext's signed reads. See README.md.
 *
 * @license Hellotext Module License (see LICENSE)
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/classes/HellotextConfig.php';
require_once __DIR__ . '/classes/HellotextSigner.php';
require_once __DIR__ . '/classes/HellotextTime.php';
require_once __DIR__ . '/classes/HellotextHttp.php';
require_once __DIR__ . '/classes/HellotextPayload.php';
require_once __DIR__ . '/classes/HellotextStorefront.php';

class Hellotext extends Module
{
    const SESSION_TABLE = 'hellotext_order_session';

    /** Hooks the module needs; the diagnostics screen checks they are still registered. */
    const HOOKS = [
        'displayHeader',
        'actionValidateOrder',
        'actionOrderStatusPostUpdate',
        'actionOrderSlipAdd',
        'actionOrderEdited',
        'actionProductAdd',
        'actionProductUpdate',
        'actionProductDelete',
        'actionUpdateQuantity',
        'actionCustomerAccountAdd',
        'actionObjectCustomerUpdateAfter',
    ];

    public function __construct()
    {
        $this->name = 'hellotext';
        $this->tab = 'advertising_marketing';
        $this->version = '1.1.0';
        $this->author = 'Hellotext';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = ['min' => '1.7.7.0', 'max' => _PS_VERSION_];

        parent::__construct();

        $this->displayName = $this->l('Hellotext');
        $this->description = $this->l('Recover carts, follow up orders and grow your audience with WhatsApp, SMS and email.');
        $this->confirmUninstall = $this->l('Hellotext will stop receiving activity from this shop. Continue?');
    }

    public function install()
    {
        return parent::install()
            && $this->registerHook(self::HOOKS)
            && Db::getInstance()->execute(
                'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . self::SESSION_TABLE . '` (
                    `id_order` INT UNSIGNED NOT NULL PRIMARY KEY,
                    `session` VARCHAR(64) NOT NULL,
                    `date_add` DATETIME NOT NULL
                ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4'
            );
    }

    /** Hellotext forgets every shop this installation connected before the module and its data go away. */
    public function uninstall()
    {
        foreach (Shop::getShops(false, null, true) as $idShop) {
            if (HellotextConfig::isConnected((int) $idShop)) {
                HellotextHttp::webhook((int) $idShop, 'module.disconnected');
            }
        }
        HellotextConfig::deleteAll();

        return Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . self::SESSION_TABLE . '`')
            && parent::uninstall();
    }

    /** The configuration page: connect, see the connection's health, test it or disconnect. */
    public function getContent()
    {
        $idShop = (int) $this->context->shop->id;
        $notice = $this->handleConfigurationRequest($idShop);

        $this->context->smarty->assign([
            'hellotext' => [
                'notice' => $notice,
                'connected' => HellotextConfig::isConnected($idShop),
                'approved' => HellotextConfig::isApproved($idShop),
                'multistore_all' => Shop::isFeatureActive() && Shop::getContext() !== Shop::CONTEXT_SHOP,
                'shop_name' => $this->context->shop->name,
                'shop_url' => HellotextConfig::shopUrl($idShop),
                'connect_url' => $this->connectUrl($idShop),
                'settings_url' => HellotextConfig::get('SETTINGS_URL', $idShop),
                'action_url' => $this->configureUrl(),
                'diagnostics' => $this->diagnostics($idShop),
                'https' => strpos(HellotextConfig::shopUrl($idShop), 'https://') === 0,
            ],
        ]);

        return $this->display(__FILE__, 'views/templates/admin/configure.tpl');
    }

    public function hookDisplayHeader()
    {
        $controller = $this->context->controller;
        if (!$controller instanceof FrontController) {
            return '';
        }
        if ($controller instanceof OrderController) {
            $this->notifyCheckout();
        }

        return HellotextStorefront::render($this, $this->context);
    }

    /**
     * The shopper is in the checkout with a known email or account. Each step notifies again, as a guest is only
     * known after giving their email; Hellotext records the start once per cart. The visit goes with the notice,
     * since only this request knows it.
     */
    private function notifyCheckout()
    {
        $cart = $this->context->cart;
        $idShop = (int) $this->context->shop->id;
        if (!Validate::isLoadedObject($cart) || !$cart->id_customer || !$cart->nbProducts() || !HellotextConfig::isApproved($idShop)) {
            return;
        }

        $session = self::session();
        HellotextHttp::queue($idShop, 'checkout.started', (int) $cart->id, $session !== '' ? ['session' => $session] : []);
    }

    /**
     * The shopper's Hellotext visit. A campaign link's session, in the URL, wins over the cookie, as in the
     * storefront SDK: this request runs before the SDK can store it.
     */
    public static function session()
    {
        $cookie = isset($_COOKIE['hello_session']) ? $_COOKIE['hello_session'] : '';
        foreach ([Tools::getValue('hello_session'), $cookie] as $session) {
            if (is_string($session) && preg_match('/\A[A-Za-z0-9_-]{8,64}\z/', $session)) {
                return $session;
            }
        }

        return '';
    }

    /**
     * The shopper is placing the order in the storefront: keep their Hellotext session with it, so the order is
     * attributed to the visit without trusting a browser event.
     */
    public function hookActionValidateOrder($params)
    {
        if (empty($params['order']) || !Validate::isLoadedObject($params['order'])) {
            return;
        }

        // Only a shopper placing their own order in the storefront: an order an employee creates in the back
        // office must not take the employee's own browsing session.
        $storefront = $this->context->controller instanceof FrontController;
        $session = self::session();
        if ($storefront && $session !== '') {
            Db::getInstance()->insert(self::SESSION_TABLE, [
                'id_order' => (int) $params['order']->id,
                'session' => pSQL($session),
                'date_add' => date('Y-m-d H:i:s'),
            ], false, true, Db::REPLACE);
        }

        $this->notifyOrder((int) $params['order']->id);
    }

    public function hookActionOrderStatusPostUpdate($params)
    {
        $this->notifyOrder(isset($params['id_order']) ? (int) $params['id_order'] : 0);
    }

    public function hookActionOrderSlipAdd($params)
    {
        $this->notifyOrder(isset($params['order']) ? (int) $params['order']->id : 0);
    }

    public function hookActionOrderEdited($params)
    {
        $this->notifyOrder(isset($params['order']) ? (int) $params['order']->id : 0);
    }

    public function hookActionProductAdd($params)
    {
        $this->notifyProduct(isset($params['id_product']) ? (int) $params['id_product'] : 0, 'product.updated');
    }

    public function hookActionProductUpdate($params)
    {
        $this->notifyProduct(isset($params['id_product']) ? (int) $params['id_product'] : 0, 'product.updated');
    }

    public function hookActionProductDelete($params)
    {
        $this->notifyProduct(isset($params['id_product']) ? (int) $params['id_product'] : 0, 'product.deleted');
    }

    /** Stock changes decide whether a product is in stock, which drives the back-in-stock flows. */
    public function hookActionUpdateQuantity($params)
    {
        $this->notifyProduct(isset($params['id_product']) ? (int) $params['id_product'] : 0, 'product.updated');
    }

    public function hookActionCustomerAccountAdd($params)
    {
        if (!empty($params['newCustomer']) && !$params['newCustomer']->is_guest) {
            $this->notify((int) $params['newCustomer']->id_shop, 'customer.updated', (int) $params['newCustomer']->id);
        }
    }

    public function hookActionObjectCustomerUpdateAfter($params)
    {
        if (!empty($params['object']) && !$params['object']->is_guest) {
            $this->notify((int) $params['object']->id_shop, 'customer.updated', (int) $params['object']->id);
        }
    }

    private function notifyOrder($idOrder)
    {
        if ($idOrder > 0) {
            $this->notify((int) Db::getInstance()->getValue('SELECT id_shop FROM `' . _DB_PREFIX_ . 'orders` WHERE id_order = ' . (int) $idOrder), 'order.updated', $idOrder);
        }
    }

    /** A product belongs to every shop that sells it. */
    private function notifyProduct($idProduct, $topic)
    {
        if ($idProduct <= 0) {
            return;
        }

        $shops = Db::getInstance()->executeS('SELECT id_shop FROM `' . _DB_PREFIX_ . 'product_shop` WHERE id_product = ' . (int) $idProduct);
        $shopIds = $shops ? array_column($shops, 'id_shop') : [(int) $this->context->shop->id];
        // The rows are gone once a product is deleted: tell the shop in context.
        foreach (array_unique(array_map('intval', $shopIds)) as $idShop) {
            $this->notify($idShop, $topic, $idProduct);
        }
    }

    /** Notices are sent once per request and record: saving an order fires several hooks. */
    private function notify($idShop, $topic, $id)
    {
        static $sent = [];
        $key = $idShop . ':' . $topic . ':' . $id;
        if ($idShop <= 0 || isset($sent[$key]) || !HellotextConfig::isConnected($idShop)) {
            return;
        }
        $sent[$key] = true;

        HellotextHttp::queue($idShop, $topic, $id);
    }

    private function handleConfigurationRequest($idShop)
    {
        if (Tools::getValue('code') && Tools::getValue('state')) {
            $notice = $this->completeConnection($idShop, (string) Tools::getValue('code'), (string) Tools::getValue('state'));
            // Leaves the single-use code out of the address bar, so a reload does not try it again.
            if ($notice['type'] === 'success') {
                Tools::redirectAdmin($this->configureUrl() . '&hellotext_connected=1');
            }

            return $notice;
        }

        if (Tools::getValue('hellotext_connected') && HellotextConfig::isConnected($idShop)) {
            return ['type' => 'success', 'message' => $this->l('Your shop is connected. Hellotext is importing your catalog.')];
        }

        if (Tools::isSubmit('hellotextTest') && HellotextConfig::isConnected($idShop)) {
            $ok = HellotextHttp::webhook($idShop, 'ping');

            return $ok
                ? ['type' => 'success', 'message' => $this->l('Hellotext received a signed test request from this shop.')]
                : ['type' => 'error', 'message' => $this->l('Hellotext could not be reached, or did not accept this shop\'s credentials. Connect the shop again if the problem persists.')];
        }

        if (Tools::isSubmit('hellotextDisconnect') && HellotextConfig::isConnected($idShop)) {
            HellotextHttp::webhook($idShop, 'module.disconnected');
            HellotextConfig::clear($idShop);

            return ['type' => 'success', 'message' => $this->l('The shop is disconnected from Hellotext.')];
        }

        return null;
    }

    /** Back from Hellotext with a single-use code: trade it, server to server, for the connection's settings. */
    private function completeConnection($idShop, $code, $state)
    {
        $expected = HellotextConfig::get('CONNECT_STATE', $idShop);
        HellotextConfig::set('CONNECT_STATE', '', $idShop);
        if (!$expected || !hash_equals($expected, $state)) {
            return ['type' => 'error', 'message' => $this->l('This connection link expired. Click Connect to Hellotext again.')];
        }

        $response = HellotextHttp::exchange($code, HellotextConfig::shopUrl($idShop), $idShop);
        if (!$response) {
            return ['type' => 'error', 'message' => $this->l('Hellotext could not complete the connection. Click Connect to Hellotext again.')];
        }

        HellotextConfig::connect($idShop, $response);

        return ['type' => 'success', 'message' => $this->l('Your shop is connected. Hellotext is importing your catalog.')];
    }

    private function connectUrl($idShop)
    {
        $state = Tools::passwdGen(48, 'ALPHANUMERIC');
        HellotextConfig::set('CONNECT_STATE', $state, $idShop);

        return HellotextConfig::appUrl() . '/prestashop/connect?' . http_build_query([
            'shop_url' => HellotextConfig::shopUrl($idShop),
            'shop_id' => $idShop,
            'shop_name' => $this->context->shop->name,
            'return_url' => $this->configureUrl(),
            'state' => $state,
        ]);
    }

    /** The absolute URL of this page, as each PrestaShop version builds admin links differently. */
    private function configureUrl()
    {
        $link = $this->context->link->getAdminLink('AdminModules', true, [], ['configure' => $this->name]);
        if (preg_match('#\Ahttps?://#', $link)) {
            return $link;
        }

        $origin = rtrim(Tools::getShopDomainSsl(true), '/');
        if (strpos($link, '/') === 0) {
            return $origin . $link;
        }

        return $origin . __PS_BASE_URI__ . basename(_PS_ADMIN_DIR_) . '/' . $link;
    }

    /** What Support asks for first, so the merchant can share it instead of giving access to the shop. */
    private function diagnostics($idShop)
    {
        $missing = [];
        foreach (self::HOOKS as $hook) {
            if (!$this->isRegisteredInHook($hook)) {
                $missing[] = $hook;
            }
        }

        $delivery = json_decode((string) HellotextConfig::get('LAST_DELIVERY', $idShop), true);
        $read = (int) HellotextConfig::get('LAST_READ_AT', $idShop);

        return [
            'module_version' => $this->version,
            'prestashop_version' => _PS_VERSION_,
            'php_version' => PHP_VERSION,
            'installation_key' => HellotextConfig::get('INSTALLATION_KEY', $idShop),
            'business_id' => HellotextConfig::get('BUSINESS_ID', $idShop),
            'missing_hooks' => $missing,
            'last_delivery' => is_array($delivery) ? $delivery : null,
            'last_read_at' => $read ? date('Y-m-d H:i:s', $read) : null,
        ];
    }
}
