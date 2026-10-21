<?php
/**
 * Signs and checks requests between the shop and Hellotext with the connection's shared secret:
 * hex HMAC-SHA256 of "timestamp\nMETHOD\npath?query\nbody". Hellotext computes it the same way.
 *
 * @license Hellotext Module License (see LICENSE)
 */
class HellotextSigner
{
    /** A request signed earlier or later than this is rejected, so a captured one cannot be replayed. */
    const WINDOW = 300;

    public static function sign($secret, $timestamp, $method, $path, $body = '')
    {
        return hash_hmac('sha256', implode("\n", [(string) $timestamp, strtoupper($method), $path, (string) $body]), $secret);
    }

    public static function valid($secret, $timestamp, $signature, $method, $path, $body = '', $now = null)
    {
        $now = $now === null ? time() : $now;
        if ($secret === '' || !is_string($signature) || !preg_match('/\A\d{1,12}\z/', (string) $timestamp)
            || abs($now - (int) $timestamp) > self::WINDOW) {
            return false;
        }

        return hash_equals(self::sign($secret, $timestamp, $method, $path, $body), $signature);
    }

    /**
     * Proves to Hellotext that this customer is signed in on this browser session. Bound to the session, so a copy
     * of the proof is useless in another visit; it is valid for five minutes, and never rendered into a page.
     */
    public static function identity($secret, $customerId, $timestamp, $session)
    {
        return hash_hmac('sha256', 'identify:' . (int) $customerId . ':' . (int) $timestamp . ':' . $session, $secret);
    }

    /** The checksum of a cart link: Hellotext signs the items and the time it built the link. */
    public static function cart($secret, $items, $timestamp)
    {
        return hash_hmac('sha256', 'cart:' . $items . ':' . (int) $timestamp, $secret);
    }
}
