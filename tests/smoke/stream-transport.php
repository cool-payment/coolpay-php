<?php

/**
 * Smoke test of the stream transport on a PHP without ext-curl, loading the library through
 * init.php (no Composer), against a CoolPay API (the local dev stack, never production).
 *
 *     /usr/bin/php tests/smoke/stream-transport.php /path/to/merchant.env
 *
 * The env file needs COOLPAY_SECRET_KEY and COOLPAY_API_BASE. Secrets are never printed.
 */

declare(strict_types=1);

require __DIR__ . '/../../init.php';

$envFile = $argv[1] ?? (getenv('COOLPAY_LIVE_ENV') ?: '');
if ($envFile === '' || !is_readable($envFile)) {
    fwrite(STDERR, "usage: php tests/smoke/stream-transport.php <env file>\n");
    exit(2);
}
$env = parse_ini_file($envFile, false, INI_SCANNER_RAW);
if (!is_array($env) || !isset($env['COOLPAY_SECRET_KEY'], $env['COOLPAY_API_BASE'])) {
    fwrite(STDERR, "env file needs COOLPAY_SECRET_KEY and COOLPAY_API_BASE\n");
    exit(2);
}
$base = $env['COOLPAY_API_BASE'];
if (preg_match('#^https?://(127\.0\.0\.1|localhost|api-local\.coolpay\.id)(:\d+)?$#', $base) !== 1) {
    fwrite(STDERR, "refusing: COOLPAY_API_BASE must be the local dev API\n");
    exit(2);
}

$checks = 0;
function check(bool $ok, string $what): void
{
    global $checks;
    $checks++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    if (!$ok) {
        exit(1);
    }
}

echo 'PHP ' . PHP_VERSION . ' (' . PHP_BINARY . ")\n";
check(!extension_loaded('curl'), 'ext-curl is not loaded');

$client = new CoolPay\Client($env['COOLPAY_SECRET_KEY'], [
    'base_url' => $base,
    'app_info' => ['name' => 'CoolPay-PHP-Smoke', 'version' => CoolPay\Client::VERSION, 'platform' => 'no ext-curl'],
]);
$debug = $client->__debugInfo();
check($debug['transport'] === CoolPay\Http\StreamTransport::class, 'default transport is ' . $debug['transport']);
check($client->mode() === 'sandbox', 'mode is ' . $client->mode());

$methods = $client->paymentMethods->all();
$codes = array_map(static function (array $item): string {
    return $item['code'];
}, $methods['items']);
check(($methods['sandbox'] ?? null) === true && $codes !== [], 'paymentMethods->all(): sandbox=true, methods: ' . implode(', ', $codes));

$fees = $client->paymentMethods->fees(['amount' => 50000, 'method' => 'qris']);
check(($fees['amount'] ?? null) === 50000, 'paymentMethods->fees(amount=50000, method=qris): fee ' . ($fees['items'][0]['fee'] ?? '?'));

try {
    $client->transactions->retrieve('TEST-DOES-NOT-EXIST');
    check(false, 'transactions->retrieve(unknown) should throw');
} catch (CoolPay\Exception\NotFoundException $e) {
    check($e->getHttpStatus() === 404 && $e->getErrorCode() === 'not_found' && $e->getRequestId() !== null, 'unknown transaction: ' . $e->getMessage());
}

echo "$checks checks passed\n";
