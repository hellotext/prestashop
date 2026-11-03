<?php
/**
 * The connection settings, kept per shop: a multistore installation can connect each shop separately.
 *
 * @license Hellotext Module License (see LICENSE)
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class HellotextConfig
{
    const PREFIX = 'HELLOTEXT_';
    const DEFAULT_APP_URL = 'https://www.hellotext.com';
    const DEFAULT_API_ROOT = 'https://api.hellotext.com/v1';

    /** Written by the code exchange; together they are a connection. */
    const CONNECTION_KEYS = ['ACCOUNT_ID', 'INSTALLATION_KEY', 'BUSINESS_ID', 'API_KEY', 'API_ROOT', 'WEBHOOK_URL', 'SETTINGS_URL', 'APPROVED'];
    const STATE_KEYS = ['CONNECT_STATE', 'LAST_DELIVERY', 'LAST_READ_AT'];

    public static function get($key, $idShop)
    {
        return Configuration::get(self::PREFIX . $key, null, null, (int) $idShop) ?: '';
    }

    public static function set($key, $value, $idShop)
    {
        $shop = new Shop((int) $idShop);

        return Configuration::updateValue(self::PREFIX . $key, (string) $value, false, (int) $shop->id_shop_group, (int) $idShop);
    }

    public static function isConnected($idShop)
    {
        return self::get('API_KEY', $idShop) !== '' && self::get('WEBHOOK_URL', $idShop) !== '' && self::get('BUSINESS_ID', $idShop) !== '';
    }

    /**
     * The business approved this shop in Hellotext. Until then the shop syncs, but nothing loads on the
     * storefront: a connection confirmed by mistake cannot reach the shop's customers.
     */
    public static function isApproved($idShop)
    {
        return self::isConnected($idShop) && self::get('APPROVED', $idShop) === '1';
    }

    /** Saves what Hellotext answered to the code exchange, after checking its shape. */
    public static function connect($idShop, array $response)
    {
        foreach (['account_id', 'installation_key', 'business_id', 'api_key', 'api_root', 'webhook_url', 'settings_url'] as $field) {
            self::set(strtoupper($field), isset($response[$field]) ? $response[$field] : '', $idShop);
        }
        self::set('APPROVED', isset($response['approved']) && $response['approved'] === true ? '1' : '', $idShop);
    }

    public static function clear($idShop)
    {
        foreach (self::CONNECTION_KEYS as $key) {
            self::set($key, '', $idShop);
        }
    }

    public static function deleteAll()
    {
        foreach (array_merge(self::CONNECTION_KEYS, self::STATE_KEYS) as $key) {
            Configuration::deleteByName(self::PREFIX . $key);
        }
    }

    /**
     * Where Hellotext lives. Only an environment variable can point the module elsewhere (a local Hellotext
     * while developing): nothing in the back office can send the shop's data to another host.
     */
    public static function appUrl()
    {
        $url = getenv('HELLOTEXT_APP_URL');

        return rtrim($url ?: self::DEFAULT_APP_URL, '/');
    }

    /** The shop's public base URL, ending in `/`, as Hellotext stores and calls it. */
    public static function shopUrl($idShop)
    {
        $shop = new Shop((int) $idShop);
        $url = $shop->getBaseURL(true);

        return rtrim($url ?: Tools::getShopDomainSsl(true) . __PS_BASE_URI__, '/') . '/';
    }

    /** Hellotext's API root for the storefront SDK; only Hellotext's own hosts (or the local one) are used. */
    public static function apiRoot($idShop)
    {
        $root = self::get('API_ROOT', $idShop);
        $host = parse_url($root, PHP_URL_HOST);
        if ($root === '' || ($host !== 'api.hellotext.com' && !getenv('HELLOTEXT_APP_URL'))) {
            return self::DEFAULT_API_ROOT;
        }

        return $root;
    }

    /** Canonical references, computed exactly as Hellotext computes them. */
    public static function reference($idShop, $kind, $id)
    {
        return 'prestashop:' . self::get('INSTALLATION_KEY', $idShop) . ':' . $kind . ':' . (int) $id;
    }
}
