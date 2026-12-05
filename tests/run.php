<?php
/**
 * Unit checks for the parts of the module that do not need PrestaShop: signatures and time zones.
 * They pin the contract Hellotext's Rails side implements. Run: php tests/run.php
 */
define('_PS_VERSION_', 'test');
require __DIR__ . '/../hellotext/classes/HellotextSigner.php';
require __DIR__ . '/../hellotext/classes/HellotextTime.php';

$failures = 0;
function check($description, $condition)
{
    global $failures;
    echo ($condition ? '.' : "\nFAIL: $description\n");
    $failures += $condition ? 0 : 1;
}

$secret = str_repeat('k', 64);
$path = '/index.php?fc=module&module=hellotext&controller=api&resource=status';

// Same vector as spec/models/prestashop_spec.rb in Rails.
check('signature matches the Rails vector',
    HellotextSigner::sign($secret, '1700000000', 'get', $path, '') === hash_hmac('sha256', "1700000000\nGET\n$path\n", $secret));

$signature = HellotextSigner::sign($secret, '1700000000', 'GET', $path);
check('accepts a fresh signature', HellotextSigner::valid($secret, '1700000000', $signature, 'GET', $path, '', 1700000100));
check('rejects an old signature', !HellotextSigner::valid($secret, '1700000000', $signature, 'GET', $path, '', 1700000301));
check('rejects another path', !HellotextSigner::valid($secret, '1700000000', $signature, 'GET', $path . '&id=1', '', 1700000000));
check('rejects another body', !HellotextSigner::valid($secret, '1700000000', $signature, 'POST', $path, '{}', 1700000000));
check('rejects an empty secret', !HellotextSigner::valid('', '1700000000', $signature, 'GET', $path, '', 1700000000));
check('rejects a malformed timestamp', !HellotextSigner::valid($secret, '17e8', $signature, 'GET', $path, '', 1700000000));
check('identity proof is bound to the visit',
    HellotextSigner::identity($secret, 42, 1700000000, 'abc-session') === hash_hmac('sha256', 'identify:42:1700000000:abc-session', $secret));
check('cart checksum', HellotextSigner::cart($secret, '7:31:2', 1700000000) === hash_hmac('sha256', 'cart:7:31:2:1700000000', $secret));

check('shop time to UTC', HellotextTime::toUtc('2025-02-02 07:00:00', 'America/Montevideo') === '2025-02-02 10:00:00');
check('UTC to shop time', HellotextTime::fromUtc('2025-02-02 10:00:00', 'Europe/Madrid') === '2025-02-02 11:00:00');
check('empty dates stay empty', HellotextTime::toUtc('0000-00-00 00:00:00', 'UTC') === null && HellotextTime::toUtc(null, 'UTC') === null);
check('malformed UTC input is ignored', HellotextTime::fromUtc("2025-02-02' OR 1=1 --", 'UTC') === null);
check('latest date', HellotextTime::latest([null, '2025-01-01 00:00:00', '2025-03-01 00:00:00', '2025-02-01 00:00:00']) === '2025-03-01 00:00:00');

echo $failures ? "\n$failures failure(s)\n" : "\nOK\n";
exit($failures ? 1 : 0);
