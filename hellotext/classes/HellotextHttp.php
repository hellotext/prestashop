<?php
/**
 * Requests from the shop to Hellotext: the one-time code exchange and the signed webhooks.
 *
 * Webhooks only name what changed; Hellotext reads the current state back through the module's endpoint.
 * They never block the shop: storefront notices are sent after the response, with a short timeout, and a
 * failure is only recorded. Hellotext's periodic reconciliation catches up with anything that was lost.
 *
 * @license Hellotext Module License (see LICENSE)
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class HellotextHttp
{
    const TIMEOUT = 3;
    const EXCHANGE_TIMEOUT = 15;

    private static $queue = [];

    /** Queues a notice, sent once the shop has answered its own request. */
    public static function queue($idShop, $topic, $id = null, array $extra = [])
    {
        if (!self::$queue) {
            register_shutdown_function([__CLASS__, 'flush']);
        }
        self::$queue[] = [$idShop, $topic, $id, $extra];
    }

    public static function flush()
    {
        // The shopper's response goes out first; the notices are sent afterwards.
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        $queue = self::$queue;
        self::$queue = [];
        foreach ($queue as $notice) {
            self::webhook($notice[0], $notice[1], $notice[2], $notice[3]);
        }
    }

    /** Sends a signed notice now. Returns whether Hellotext accepted it. */
    public static function webhook($idShop, $topic, $id = null, array $extra = [])
    {
        $url = HellotextConfig::get('WEBHOOK_URL', $idShop);
        $secret = HellotextConfig::get('API_KEY', $idShop);
        if ($url === '' || $secret === '') {
            return false;
        }

        $payload = ['topic' => $topic];
        if ($id !== null) {
            $payload['id'] = (int) $id;
        }
        $body = json_encode($payload + $extra);
        $timestamp = (string) time();
        $parts = parse_url($url);
        $path = (isset($parts['path']) ? $parts['path'] : '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');

        $status = self::post($url, $body, [
            'X-Hellotext-Timestamp: ' . $timestamp,
            'X-Hellotext-Signature: ' . HellotextSigner::sign($secret, $timestamp, 'POST', $path, $body),
        ], self::TIMEOUT);

        $ok = $status >= 200 && $status < 300;
        HellotextConfig::set('LAST_DELIVERY', json_encode(['at' => date('Y-m-d H:i:s'), 'topic' => $topic, 'status' => $status, 'ok' => $ok]), $idShop);

        return $ok;
    }

    /**
     * Trades the single-use code for the connection's settings. Returns them, or null when Hellotext refused
     * the code or answered something that is not a valid connection.
     */
    public static function exchange($code, $shopUrl, $idShop)
    {
        $body = json_encode(['code' => $code, 'shop_url' => $shopUrl, 'shop_id' => (int) $idShop]);
        $response = null;
        $status = self::post(HellotextConfig::appUrl() . '/prestashop/connections/exchange', $body, [], self::EXCHANGE_TIMEOUT, $response);
        if ($status !== 200) {
            return null;
        }

        $data = json_decode((string) $response, true);
        $valid = is_array($data)
            && isset($data['api_key'], $data['installation_key'], $data['business_id'], $data['webhook_url'], $data['account_id'])
            && preg_match('/\A[0-9a-f]{64}\z/', $data['api_key'])
            && preg_match('/\A[a-z0-9]{12}\z/', $data['installation_key'])
            && is_string($data['business_id']) && $data['business_id'] !== ''
            && preg_match('#\Ahttps?://#', $data['webhook_url']);

        return $valid ? $data : null;
    }

    /** Returns the HTTP status, 0 when Hellotext could not be reached. */
    private static function post($url, $body, array $headers, $timeout, &$response = null)
    {
        if (!function_exists('curl_init')) {
            return 0;
        }

        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json', 'Accept: application/json', 'User-Agent: Hellotext-PrestaShop'], $headers),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $response = curl_exec($curl);
        $status = $response === false ? 0 : (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        return $status;
    }
}
