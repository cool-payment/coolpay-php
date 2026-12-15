<?php

declare(strict_types=1);

namespace CoolPay\Tests\Live;

use CoolPay\Client;
use CoolPay\Exception\SignatureVerificationException;
use CoolPay\Exception\ValidationException;
use CoolPay\Util\CheckoutItems;
use CoolPay\Webhook;
use PHPUnit\Framework\TestCase;

/**
 * End to end against the LOCAL CoolPay dev API: checkout session, a bill opened the way the popup
 * does, a sandbox payment through the dashboard simulator, the signed callback, and the session
 * status afterwards.
 *
 *     COOLPAY_LIVE_ENV=~/.local/share/coolpay-plugin-lab/secrets/php.env vendor/bin/phpunit --group live
 *
 * The env file comes from the lab's make_merchant.py with callback URL http://localhost:8087/callback.php.
 * The test starts the callback receiver (tests/Live/receiver.php) on 127.0.0.1:8087 and stops it.
 *
 * @group live
 */
final class CheckoutFlowTest extends TestCase
{
    private const RECEIVER_PORT = 8087;

    /** @var array<string, string> */
    private static $env = [];

    /** @var resource|null */
    private static $receiver;

    /** @var string */
    private static $receiverDir = '';

    /** @var string */
    private static $cookieJar = '';

    public static function setUpBeforeClass(): void
    {
        $file = getenv('COOLPAY_LIVE_ENV');
        if ($file === false || $file === '') {
            self::markTestSkipped('Set COOLPAY_LIVE_ENV to a lab merchant env file to run the live tests.');
        }
        if (!is_readable($file)) {
            self::fail('COOLPAY_LIVE_ENV is not readable: ' . $file);
        }
        $env = parse_ini_file($file, false, INI_SCANNER_RAW);
        if (!is_array($env)) {
            self::fail('COOLPAY_LIVE_ENV is not an env file: ' . $file);
        }
        foreach (['COOLPAY_SECRET_KEY', 'COOLPAY_CALLBACK_SECRET', 'COOLPAY_API_BASE', 'COOLPAY_DEV_API', 'COOLPAY_DEV_ORIGIN', 'COOLPAY_DASHBOARD_EMAIL', 'COOLPAY_DASHBOARD_PASSWORD'] as $name) {
            if (!isset($env[$name]) || $env[$name] === '') {
                self::fail("COOLPAY_LIVE_ENV has no $name");
            }
        }
        // Local dev stack only: never production.
        if (preg_match('#^http://(127\.0\.0\.1|localhost):\d+$#', $env['COOLPAY_API_BASE']) !== 1
            || preg_match('#^https://api-local\.coolpay\.id$#', $env['COOLPAY_DEV_API']) !== 1) {
            self::fail('Refusing to run: COOLPAY_API_BASE and COOLPAY_DEV_API must point at the local dev stack.');
        }
        self::$env = array_map('strval', $env);

        self::$receiverDir = sys_get_temp_dir() . '/coolpay-php-receiver-' . bin2hex(random_bytes(4));
        mkdir(self::$receiverDir, 0700, true);
        self::$cookieJar = (string) tempnam(sys_get_temp_dir(), 'coolpay-php-cookies-');
        chmod(self::$cookieJar, 0600);
        self::startReceiver();
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$receiver)) {
            proc_terminate(self::$receiver);
            proc_close(self::$receiver);
        }
        self::$receiver = null;
        if (self::$cookieJar !== '' && is_file(self::$cookieJar)) {
            unlink(self::$cookieJar);
        }
        if (self::$receiverDir !== '' && is_dir(self::$receiverDir)) {
            foreach ((array) glob(self::$receiverDir . '/*') as $file) {
                unlink((string) $file);
            }
            rmdir(self::$receiverDir);
        }
    }

    private static function startReceiver(): void
    {
        $socket = @fsockopen('127.0.0.1', self::RECEIVER_PORT, $errno, $errstr, 0.5);
        if ($socket !== false) {
            fclose($socket);
            self::fail('Port ' . self::RECEIVER_PORT . ' is already in use; stop the other receiver first.');
        }
        $env = getenv();
        $env['COOLPAY_RECEIVER_DIR'] = self::$receiverDir;
        $log = self::$receiverDir . '/server.log';
        self::$receiver = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::RECEIVER_PORT, __DIR__ . '/receiver.php'],
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            null,
            $env
        ) ?: null;
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $socket = @fsockopen('127.0.0.1', self::RECEIVER_PORT, $errno, $errstr, 0.2);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            usleep(100000);
        }
        self::fail('The callback receiver did not start on port ' . self::RECEIVER_PORT);
    }

    private function client(): Client
    {
        return new Client(self::$env['COOLPAY_SECRET_KEY'], [
            'base_url' => self::$env['COOLPAY_API_BASE'],
            'app_info' => ['name' => 'CoolPay-PHP-LiveTest', 'version' => Client::VERSION, 'platform' => 'PHPUnit'],
        ]);
    }

    private static function merchantRef(string $prefix): string
    {
        return $prefix . '-' . gmdate('His') . '-' . bin2hex(random_bytes(3));
    }

    public function testSameIdempotencyKeyReturnsTheSameSession(): void
    {
        $client = $this->client();
        $ref = self::merchantRef('PHP-IDEM');
        $params = [
            'merchant_ref' => $ref,
            'amount' => 25000,
            'items' => CheckoutItems::build([['name' => 'Kue lapis legit', 'qty' => 1, 'price' => 25000]], 25000, 0, 'Pesanan ' . $ref),
            'expires_in' => 600,
        ];
        $key = 'php-sdk-test-' . $ref;

        $first = $client->checkoutSessions->create($params, ['idempotency_key' => $key]);
        $second = $client->checkoutSessions->create($params, ['idempotency_key' => $key]);

        $this->assertSame('open', $first['status']);
        $this->assertSame($first['id'], $second['id']);
        $this->assertSame($first['token'], $second['token']);
        $this->assertSame($ref, $second['merchant_ref']);
    }

    public function testItemsThatDoNotAddUpAreRefused(): void
    {
        $client = $this->client();

        try {
            $client->checkoutSessions->create([
                'merchant_ref' => self::merchantRef('PHP-422'),
                'amount' => 50000,
                'items' => [['name' => 'Kue lapis legit', 'qty' => 1, 'price' => 40000]],
            ]);
            $this->fail('Expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertSame(422, $e->getHttpStatus());
            $this->assertSame('amount_mismatch', $e->getErrorCode());
            $this->assertSame(['amount' => 50000, 'items_total' => 40000, 'shipping_fee' => 0], $e->getDetails());
            $this->assertNotNull($e->getRequestId());
        }
    }

    public function testCheckoutPaidThroughTheSimulatorSendsAVerifiedCallback(): void
    {
        $client = $this->client();
        $ref = self::merchantRef('PHP-E2E');
        $lines = [
            ['name' => 'Kue lapis legit', 'qty' => 1, 'price' => 30000],
            ['name' => 'Bolu pandan', 'qty' => 2, 'price' => 7500],
        ];
        $session = $client->checkoutSessions->create([
            'merchant_ref' => $ref,
            'amount' => 50000,
            'shipping_fee' => 5000,
            'items' => CheckoutItems::build($lines, 50000, 5000, 'Pesanan ' . $ref),
            'customer' => ['name' => 'Dewi Lestari', 'phone' => \CoolPay\Util\Phone::normalize('+62 812-3456-7890')],
            'methods' => ['va_bca', 'qris'],
            'expires_in' => 3600,
        ], ['idempotency_key' => 'php-sdk-e2e-' . $ref]);
        $this->assertSame('open', $session['status']);
        $this->assertSame('sandbox', $session['mode']);
        $this->assertCount(2, $session['items']);

        $status = $client->checkoutSessions->retrieve($session['id']);
        $this->assertSame('open', $status['status']);
        $this->assertNull($status['payment']);

        // What the popup does when the customer picks a method.
        $bill = self::http('POST', self::$env['COOLPAY_API_BASE'] . '/v1/popup/' . rawurlencode($session['token']) . '/payment', ['method' => 'va_bca']);
        $this->assertSame(200, $bill['status'], 'popup payment: ' . self::describe($bill));
        $vaNumber = $bill['json']['payment']['vaNumber'] ?? null;
        $reference = $bill['json']['payment']['reference'] ?? null;
        $this->assertIsString($vaNumber);
        $this->assertIsString($reference);

        $pending = $client->checkoutSessions->retrieve($session['id']);
        $this->assertSame('PENDING', $pending['payment']['status']);
        $this->assertSame($reference, $pending['payment']['reference']);
        $this->assertSame($vaNumber, $pending['payment']['instructions']['pay_code'] ?? null);

        // Pay it as the merchant does in Dashboard > Sandbox > Simulator pembayaran.
        $signIn = self::http('POST', self::$env['COOLPAY_DEV_API'] . '/api/auth/sign-in/email', [
            'email' => self::$env['COOLPAY_DASHBOARD_EMAIL'],
            'password' => self::$env['COOLPAY_DASHBOARD_PASSWORD'],
        ], true);
        $this->assertSame(200, $signIn['status'], 'sign-in: HTTP ' . $signIn['status']);
        $charge = self::http('GET', self::$env['COOLPAY_DEV_API'] . '/dashboard/sandbox/simulator/charge?code=' . rawurlencode($vaNumber), null, true);
        $this->assertSame(200, $charge['status'], 'simulator charge: ' . self::describe($charge));
        $paid = self::http('POST', self::$env['COOLPAY_DEV_API'] . '/dashboard/sandbox/simulator/payments', ['code' => $vaNumber], true, [
            'Idempotency-Key: php-sdk-sim-' . $reference,
        ]);
        $this->assertContains($paid['status'], [200, 201], 'simulator payment: ' . self::describe($paid));

        // The signed callback reaches the receiver.
        [$rawBody, $headers] = $this->waitForCallback($reference, 120);
        $signature = self::header($headers, Webhook::SIGNATURE_HEADER);
        $event = Webhook::constructEvent($rawBody, $signature, self::$env['COOLPAY_CALLBACK_SECRET']);
        $this->assertSame(Webhook::EVENT_PAYMENT_SUCCEEDED, $event['event']);
        $this->assertSame(Webhook::EVENT_PAYMENT_SUCCEEDED, self::header($headers, Webhook::EVENT_HEADER));
        $this->assertSame(Webhook::STATUS_PAID, $event['status']);
        $this->assertSame($reference, $event['reference']);
        $this->assertSame($ref, $event['merchant_ref']);
        $this->assertSame(50000, $event['amount']);
        $this->assertSame('VA_BCA', $event['method']);
        $this->assertTrue($event['sandbox']);
        $this->assertTrue(Webhook::verifySignature($rawBody, $signature, self::$env['COOLPAY_CALLBACK_SECRET']));
        $this->assertFalse(Webhook::verifySignature($rawBody, $signature, 'cp_test_whsec_not-the-secret'));
        try {
            Webhook::constructEvent($rawBody . ' ', $signature, self::$env['COOLPAY_CALLBACK_SECRET']);
            $this->fail('A changed body must not verify');
        } catch (SignatureVerificationException $e) {
            $this->assertStringContainsString('does not match', $e->getMessage());
        }

        // The status read now agrees with the callback.
        $completed = $client->checkoutSessions->retrieve($session['id']);
        $this->assertSame('completed', $completed['status']);
        $this->assertSame('PAID', $completed['payment']['status']);
        $this->assertSame($reference, $completed['payment']['reference']);

        $transaction = $client->transactions->retrieve($reference);
        $this->assertSame('PAID', $transaction['status']);
        $this->assertSame($ref, $transaction['merchant_ref']);

        $list = $client->transactions->all(['merchant_ref' => $ref, 'limit' => 5]);
        $this->assertContains($reference, array_column($list['data'], 'reference'));
        $this->assertFalse($list['has_more']);
    }

    /**
     * @return array{0: string, 1: array<string, string>}
     */
    private function waitForCallback(string $reference, int $seconds): array
    {
        $deadline = time() + $seconds;
        do {
            foreach ((array) glob(self::$receiverDir . '/*.body') as $bodyFile) {
                $raw = (string) file_get_contents((string) $bodyFile);
                $decoded = json_decode($raw, true);
                if (is_array($decoded) && ($decoded['reference'] ?? null) === $reference) {
                    $meta = json_decode((string) file_get_contents(substr((string) $bodyFile, 0, -5) . '.json'), true);

                    return [$raw, is_array($meta) ? (array) $meta['headers'] : []];
                }
            }
            usleep(500000);
        } while (time() < $deadline);

        $this->fail("No callback for $reference within {$seconds}s (receiver dir " . self::$receiverDir . ')');
    }

    /**
     * @param array<string, string> $headers
     */
    private static function header(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Helper calls outside the merchant API (popup and dashboard), with ext-curl.
     *
     * @param array<string, mixed>|null $body
     * @param list<string>              $headers
     *
     * @return array{status: int, json: mixed}
     */
    private static function http(string $method, string $url, ?array $body, bool $dashboard = false, array $headers = []): array
    {
        $handle = curl_init($url);
        $headers[] = 'Accept: application/json';
        $headers[] = 'User-Agent: coolpay-php-live-test';
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        if ($dashboard) {
            $headers[] = 'Origin: ' . self::$env['COOLPAY_DEV_ORIGIN'];
        }
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 30,
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($body));
        }
        if ($dashboard) {
            curl_setopt($handle, CURLOPT_COOKIEJAR, self::$cookieJar);
            curl_setopt($handle, CURLOPT_COOKIEFILE, self::$cookieJar);
        }
        $raw = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if ($raw === false) {
            self::fail("$method helper call failed: " . curl_error($handle));
        }

        return ['status' => $status, 'json' => json_decode((string) $raw, true)];
    }

    /**
     * Status and error code of a helper response, never its body (it may hold session data).
     *
     * @param array{status: int, json: mixed} $response
     */
    private static function describe(array $response): string
    {
        $json = $response['json'];

        return 'HTTP ' . $response['status']
            . (is_array($json) && isset($json['errorCode']) ? ' ' . $json['errorCode'] . ': ' . ($json['message'] ?? '') : '');
    }
}
