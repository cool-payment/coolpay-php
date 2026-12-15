<?php

/**
 * Callback receiver for the live end-to-end test, run as a `php -S` router:
 *
 *     COOLPAY_RECEIVER_DIR=/tmp/coolpay-receiver php -S 127.0.0.1:8087 tests/Live/receiver.php
 *
 * Every POST is stored as <n>.body (the raw body, byte for byte) and <n>.json (method, URI,
 * headers, time) and answered 200. The test verifies the signature itself, like a merchant would.
 */

declare(strict_types=1);

$dir = getenv('COOLPAY_RECEIVER_DIR') ?: sys_get_temp_dir() . '/coolpay-php-receiver';
if (!is_dir($dir)) {
    mkdir($dir, 0700, true);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Content-Type: application/json');
    echo '{"receiver":"coolpay-php live test"}';
    return;
}

$raw = (string) file_get_contents('php://input');
$name = sprintf('%s/%.6F-%s', $dir, microtime(true), bin2hex(random_bytes(4)));
file_put_contents($name . '.body', $raw);
file_put_contents($name . '.json', json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'uri' => $_SERVER['REQUEST_URI'],
    'headers' => getallheaders(),
    'received_at' => gmdate('c'),
], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

header('Content-Type: application/json');
echo '{"received":true}';
