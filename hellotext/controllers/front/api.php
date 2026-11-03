<?php
/**
 * Hellotext's signed reads: `index.php?fc=module&module=hellotext&controller=api&resource=...`.
 *
 * Only requests signed with this shop's connection secret, within five minutes, are answered. Every answer
 * names the installation, so Hellotext can tell this shop from a copy of it.
 *
 * @license Hellotext Module License (see LICENSE)
 */
class HellotextApiModuleFrontController extends ModuleFrontController
{
    const LIMITS = ['customers' => 100, 'products' => 50, 'orders' => 50];

    public $auth = false;
    public $guestAllowed = true;
    public $ajax = true;
    public $ssl = true;

    /** Hellotext reads the store even while it is in maintenance or geolocation-restricted. */
    protected function displayMaintenancePage()
    {
    }

    protected function displayRestrictedCountryPage()
    {
    }

    /** The signed URL must be read as it was signed, never redirected to a friendly one. */
    protected function canonicalRedirection($canonical_url = '')
    {
    }

    protected function sslRedirection()
    {
    }

    public function initContent()
    {
        $idShop = (int) $this->context->shop->id;
        $secret = HellotextConfig::get('API_KEY', $idShop);
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';
        $body = $method === 'POST' ? (string) file_get_contents('php://input') : '';
        $signed = HellotextSigner::valid(
            $secret,
            isset($_SERVER['HTTP_X_HELLOTEXT_TIMESTAMP']) ? $_SERVER['HTTP_X_HELLOTEXT_TIMESTAMP'] : '',
            isset($_SERVER['HTTP_X_HELLOTEXT_SIGNATURE']) ? $_SERVER['HTTP_X_HELLOTEXT_SIGNATURE'] : '',
            $method,
            isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '',
            $body
        );

        if (!$signed) {
            $this->respond(401, ['error' => 'invalid_signature'], $idShop);
        }

        HellotextConfig::set('LAST_READ_AT', time(), $idShop);
        $payload = new HellotextPayload($idShop, (int) Configuration::get('PS_LANG_DEFAULT', null, null, $idShop), $this->context->link);
        $resource = (string) Tools::getValue('resource');

        switch ($method . ' ' . $resource) {
            case 'GET status':
                $this->respond(200, $this->status($idShop), $idShop);
                // no break: respond exits
            case 'GET customers':
            case 'GET products':
            case 'GET orders':
                $this->respond(200, $this->page($payload, $resource), $idShop);
                // no break
            case 'GET customer':
            case 'GET product':
            case 'GET order':
            case 'GET cart':
                $record = $payload->$resource((int) Tools::getValue('id'));
                $this->respond($record ? 200 : 404, $record ? [$resource => $record] : ['error' => 'not_found'], $idShop);
                // no break
            case 'POST approve':
                HellotextConfig::set('APPROVED', '1', $idShop);
                $this->respond(200, ['approved' => true], $idShop);
                // no break
            case 'POST disconnect':
                $installationKey = HellotextConfig::get('INSTALLATION_KEY', $idShop);
                HellotextConfig::clear($idShop);
                $this->respond(200, ['disconnected' => true, 'installation_key' => $installationKey], $idShop);
                // no break
            default:
                $this->respond(404, ['error' => 'unknown_resource'], $idShop);
        }
    }

    private function page(HellotextPayload $payload, $resource)
    {
        $afterId = max(0, (int) Tools::getValue('after_id'));
        $limit = min(self::LIMITS[$resource], max(1, (int) Tools::getValue('limit', self::LIMITS[$resource])));

        if ($resource === 'orders') {
            return $payload->orders($afterId, $limit, Tools::getValue('updated_after') ?: null);
        }

        return $payload->$resource($afterId, $limit);
    }

    private function status($idShop)
    {
        $missing = [];
        foreach (Hellotext::HOOKS as $hook) {
            if (!$this->module->isRegisteredInHook($hook)) {
                $missing[] = $hook;
            }
        }

        return [
            'module_version' => $this->module->version,
            'prestashop_version' => _PS_VERSION_,
            'php_version' => PHP_VERSION,
            'currency' => Currency::getIsoCodeById((int) Configuration::get('PS_CURRENCY_DEFAULT', null, null, $idShop)),
            'missing_hooks' => $missing,
            'approved' => HellotextConfig::isApproved($idShop),
            'last_delivery' => json_decode((string) HellotextConfig::get('LAST_DELIVERY', $idShop), true),
        ];
    }

    private function respond($status, array $data, $idShop)
    {
        // Answered with the key read before a disconnect cleared it.
        if (!isset($data['installation_key'])) {
            $data['installation_key'] = HellotextConfig::get('INSTALLATION_KEY', $idShop);
        }

        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        exit;
    }
}
