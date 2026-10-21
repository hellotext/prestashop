<?php
/**
 * The signed-in customer's proof for Hellotext, bound to the visitor's Hellotext session. Answered per request and
 * never cached: a proof copied out of one page cannot identify another visitor.
 *
 * @license Hellotext Module License (see LICENSE)
 */
class HellotextIdentityModuleFrontController extends ModuleFrontController
{
    public $auth = false;
    public $guestAllowed = true;
    public $ajax = true;

    public function initContent()
    {
        $idShop = (int) $this->context->shop->id;
        $customer = $this->context->customer;
        $session = (string) Tools::getValue('session');

        $identity = null;
        if (HellotextConfig::isConnected($idShop) && $customer && $customer->isLogged() && !$customer->is_guest
            && preg_match('/\A[A-Za-z0-9-]{8,64}\z/', $session)) {
            $timestamp = time();
            $identity = [
                'id' => (string) (int) $customer->id,
                'timestamp' => (string) $timestamp,
                'signature' => HellotextSigner::identity(HellotextConfig::get('API_KEY', $idShop), $customer->id, $timestamp, $session),
            ];
        }

        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        echo json_encode(['identity' => $identity]);
        exit;
    }
}
