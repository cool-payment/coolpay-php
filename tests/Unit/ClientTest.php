<?php

declare(strict_types=1);

namespace CoolPay\Tests\Unit;

use CoolPay\Client;
use CoolPay\Exception\AuthenticationException;
use CoolPay\Exception\NetworkException;
use CoolPay\Http\CurlTransport;
use CoolPay\Http\Request;
use CoolPay\Http\StreamTransport;
use CoolPay\Internal\SecretStore;
use CoolPay\Service\CheckoutSessionService;
use CoolPay\Service\PaymentLinkService;
use CoolPay\Service\PaymentMethodService;
use CoolPay\Service\TransactionService;
use CoolPay\Tests\Support\TestCase;

final class ClientTest extends TestCase
{
    public function testSandboxKeyGivesSandboxMode(): void
    {
        $this->assertSame('sandbox', $this->client()->mode());
        $this->assertSame(Client::MODE_SANDBOX, $this->client()->mode());
    }

    public function testLiveKeyGivesLiveMode(): void
    {
        $this->assertSame('live', $this->client([], self::LIVE_KEY)->mode());
    }

    public function testSurroundingWhitespaceOfTheKeyIsIgnored(): void
    {
        $client = $this->client([], "  " . self::TEST_KEY . "\n");
        $this->transport->push(200, ['items' => []]);
        $client->paymentMethods->all();

        $this->assertSame('Bearer ' . self::TEST_KEY, $this->transport->lastRequest()->getHeader('Authorization'));
    }

    /**
     * @return array<string, array{string}>
     */
    public function invalidKeys(): array
    {
        return [
            'empty' => [''],
            'no prefix' => ['Zm9vYmFyYmF6cXV4LXRlc3Qta2V5LW5vdC1yZWFsXzEyMzQ1Njc'],
            'publishable-like prefix' => ['cp_test_pk_Zm9vYmFyYmF6cXV4LXRlc3Qta2V5LW5vdC1yZWFsXzEyMzQ1Njc'],
            'unknown mode' => ['cp_prod_sk_Zm9vYmFyYmF6cXV4LXRlc3Qta2V5LW5vdC1yZWFsXzEyMzQ1Njc'],
            'prefix only' => ['cp_test_sk_'],
            'too short' => ['cp_test_sk_abc'],
            'not base64url' => ['cp_test_sk_Zm9vYmFy+mF6cXV4/XRlc3Qta2V5LW5vdC1yZWFsXzEyMzQ1Njc='],
            'inner space' => ['cp_test_sk_Zm9vYmFyYmF6 cXV4LXRlc3Qta2V5LW5vdC1yZWFsXzEyMzQ1Njc'],
            'upper case prefix' => ['CP_TEST_SK_Zm9vYmFyYmF6cXV4LXRlc3Qta2V5LW5vdC1yZWFsXzEyMzQ1Njc'],
            'callback secret' => ['cp_test_whsec_Zm9vYmFyYmF6cXV4LXRlc3Qta2V5LW5vdC1yZWFsXzEyMzQ1Njc'],
        ];
    }

    /**
     * @dataProvider invalidKeys
     */
    public function testInvalidKeyFormatIsRefusedWithoutEchoingTheKey(string $key): void
    {
        try {
            new Client($key);
            $this->fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('cp_', $e->getMessage());
            if (strlen($key) > 12) {
                $this->assertStringNotContainsString(substr($key, 11), $e->getMessage());
                $this->assertStringNotContainsString($key, $e->getMessage());
            }
        }
    }

    public function testCallbackSecretGetsAHelpfulMessage(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('callback secret');
        new Client('cp_live_whsec_Zm9vYmFyYmF6cXV4LXRlc3Qta2V5LW5vdC1yZWFsXzEyMzQ1Njc');
    }

    public function testServicesAreExposedAsReadOnlyProperties(): void
    {
        $client = $this->client();
        $this->assertInstanceOf(CheckoutSessionService::class, $client->checkoutSessions);
        $this->assertInstanceOf(TransactionService::class, $client->transactions);
        $this->assertInstanceOf(PaymentLinkService::class, $client->paymentLinks);
        $this->assertInstanceOf(PaymentMethodService::class, $client->paymentMethods);
        $this->assertSame($client->transactions, $client->transactions);
        $this->assertTrue(isset($client->paymentLinks));
        $this->assertFalse(isset($client->refunds));

        $this->expectException(\LogicException::class);
        self::writeProperty($client, 'transactions', null);
    }

    /**
     * @param mixed $value
     */
    private static function writeProperty(object $object, string $name, $value): void
    {
        $object->$name = $value;
    }

    /**
     * @return mixed
     */
    private static function readProperty(object $object, string $name)
    {
        return $object->$name;
    }

    public function testUnknownServiceProperty(): void
    {
        $this->expectException(\LogicException::class);
        $this->assertNull(self::readProperty($this->client(), 'refunds'));
    }

    public function testDefaultTransportFollowsTheLoadedExtensions(): void
    {
        $client = new Client(self::TEST_KEY);
        $expected = function_exists('curl_init') ? CurlTransport::class : StreamTransport::class;
        $this->assertSame($expected, $client->__debugInfo()['transport']);
        $this->assertSame('https://api.coolpay.id', $client->getBaseUrl());
    }

    public function testUnknownOptionIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('baseUrl');
        new Client(self::TEST_KEY, ['baseUrl' => 'http://127.0.0.1:3043']);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public function invalidOptions(): array
    {
        return [
            'base_url not a URL' => [['base_url' => 'api.coolpay.id']],
            'base_url ftp' => [['base_url' => 'ftp://api.coolpay.id']],
            'base_url with query' => [['base_url' => 'https://api.coolpay.id/?x=1']],
            'base_url with credentials' => [['base_url' => 'https://user:pw@api.coolpay.id']],
            'base_url plain http' => [['base_url' => 'http://api.coolpay.id']],
            'base_url plain http to a LAN address' => [['base_url' => 'http://192.168.1.10:3043']],
            'base_url plain http to a look-alike host' => [['base_url' => 'http://localhost.example.com']],
            'timeout zero' => [['timeout' => 0]],
            'timeout string' => [['timeout' => '30']],
            'connect_timeout negative' => [['connect_timeout' => -1]],
            'max_retries negative' => [['max_retries' => -1]],
            'max_retries float' => [['max_retries' => 1.5]],
            'max_retries too many' => [['max_retries' => 11]],
            'transport wrong type' => [['transport' => new \stdClass()]],
            'sleeper not callable' => [['sleeper' => 'no_such_function_here']],
            'app_info string' => [['app_info' => 'CoolPay-WooCommerce']],
            'app_info without name' => [['app_info' => ['version' => '1.0.0']]],
            'app_info name with space' => [['app_info' => ['name' => 'CoolPay WooCommerce']]],
            'app_info version with space' => [['app_info' => ['name' => 'X', 'version' => '1 0']]],
            'app_info platform with newline' => [['app_info' => ['name' => 'X', 'platform' => "WordPress\r\nX-Evil: 1"]]],
            'app_info unknown key' => [['app_info' => ['name' => 'X', 'url' => 'https://x']]],
        ];
    }

    /**
     * @dataProvider invalidOptions
     *
     * @param array<string, mixed> $options
     */
    public function testInvalidOptionIsRefused(array $options): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Client(self::TEST_KEY, $options);
    }

    public function testBaseUrlTrailingSlashIsRemoved(): void
    {
        $client = $this->client(['base_url' => 'http://127.0.0.1:3043/']);
        $this->transport->push(200, ['items' => []]);
        $client->paymentMethods->all();

        $this->assertSame('http://127.0.0.1:3043/v1/payment-methods', $this->transport->lastRequest()->getUrl());
    }

    /**
     * @return array<string, array{string}>
     */
    public function loopbackBaseUrls(): array
    {
        return [
            'localhost' => ['http://localhost:3043'],
            'ipv4 loopback' => ['http://127.0.0.1:3043'],
            'ipv6 loopback' => ['http://[::1]:3043'],
            'upper case' => ['HTTP://LOCALHOST:3043'],
            'https anywhere' => ['https://api-local.coolpay.id'],
        ];
    }

    /**
     * @dataProvider loopbackBaseUrls
     */
    public function testPlainHttpIsAcceptedOnlyForLoopbackHosts(string $url): void
    {
        $this->assertSame($url, $this->client(['base_url' => $url])->getBaseUrl());
    }

    public function testPlainHttpRefusalExplainsWhy(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must use https');
        $this->client(['base_url' => 'http://api.coolpay.id']);
    }

    public function testIsLoopbackHost(): void
    {
        $this->assertTrue(Client::isLoopbackHost('localhost'));
        $this->assertTrue(Client::isLoopbackHost('127.0.0.1'));
        $this->assertTrue(Client::isLoopbackHost('[::1]'));
        $this->assertTrue(Client::isLoopbackHost('::1'));
        $this->assertFalse(Client::isLoopbackHost('127.0.0.1.example.com'));
        $this->assertFalse(Client::isLoopbackHost('api.coolpay.id'));
        $this->assertFalse(Client::isLoopbackHost(''));
    }

    public function testSymfonyVarDumperNeverShowsTheKey(): void
    {
        $client = $this->client();
        $this->transport->push(200, ['items' => []]);
        $client->paymentMethods->all();
        $request = $this->transport->lastRequest();

        // What dd(), dump(), Laravel Telescope, Debugbar, and Ray render: VarDumper's cloner reads (array) $object.
        $cloner = new \Symfony\Component\VarDumper\Cloner\VarCloner();
        $dumper = new \Symfony\Component\VarDumper\Dumper\CliDumper();
        foreach ([$client, $request, $client->checkoutSessions, [$client, $request]] as $value) {
            $output = (string) $dumper->dump($cloner->cloneVar($value), true);
            $this->assertStringNotContainsString(self::TEST_KEY, $output);
            $this->assertStringNotContainsString(substr(self::TEST_KEY, 11, 20), $output);
        }
        $this->assertStringContainsString('[redacted]', (string) $dumper->dump($cloner->cloneVar($request), true));
        // The request still sends the real header.
        $this->assertSame('Bearer ' . self::TEST_KEY, $request->getHeader('Authorization'));
    }

    public function testVarExportArrayCastAndSerializeNeverShowTheKey(): void
    {
        $client = $this->client();
        $this->transport->push(200, ['items' => []]);
        $client->paymentMethods->all();
        $request = $this->transport->lastRequest();

        $outputs = [
            // The client and its services reference each other: var_export() warns but still prints the properties.
            @var_export($client, true),
            var_export($request, true),
            print_r((array) $client, true),
            print_r((array) $request, true),
            json_encode((array) $request),
            serialize($request),
        ];
        foreach ($outputs as $output) {
            $this->assertStringNotContainsString(substr(self::TEST_KEY, 11, 20), (string) $output);
        }
        $copy = unserialize(serialize($request));
        $this->assertInstanceOf(Request::class, $copy);
        $this->assertSame('[redacted]', $copy->getHeader('Authorization'));
        $this->assertSame('Bearer ' . self::TEST_KEY, $request->getHeader('Authorization'));
    }

    public function testTheKeyIsReleasedWithTheLastHolder(): void
    {
        gc_collect_cycles(); // clients of earlier tests
        $before = SecretStore::count();
        $client = $this->client();
        $this->transport->push(200, ['items' => []]);
        $client->paymentMethods->all();
        $this->assertSame($before + 2, SecretStore::count()); // the client key and the request's Authorization

        $clone = clone $this->transport->lastRequest();
        $this->transport->requests = [];
        $this->assertSame('Bearer ' . self::TEST_KEY, $clone->getHeader('Authorization'));
        unset($clone);
        $this->assertSame($before + 1, SecretStore::count());

        unset($client);
        gc_collect_cycles(); // the client and its services reference each other
        $this->assertSame($before, SecretStore::count());
    }

    public function testAClientThatFailsToBuildStoresNothing(): void
    {
        gc_collect_cycles();
        $before = SecretStore::count();
        try {
            new Client(self::TEST_KEY, ['base_url' => 'http://api.coolpay.id']);
        } catch (\InvalidArgumentException $e) {
        }
        $this->assertSame($before, SecretStore::count());
    }

    public function testAClientCannotBeCloned(): void
    {
        $client = $this->client();
        $this->expectException(\LogicException::class);
        $copy = clone $client;
        $this->assertNotSame($client, $copy);
    }

    public function testARefusedCloneLeavesTheOriginalAuthenticated(): void
    {
        $client = $this->client();
        gc_collect_cycles();
        $before = SecretStore::count();

        $copies = [];
        $this->assertTrue(self::refusedWithLogicException(static function () use ($client, &$copies): void {
            $copies[] = clone $client;
        }));
        $this->assertSame([], $copies);
        gc_collect_cycles(); // PHP destructs the half-made copy

        $this->assertSame($before, SecretStore::count());
        $this->transport->push(200, ['items' => []]);
        $client->paymentMethods->all();
        $this->assertSame('Bearer ' . self::TEST_KEY, $this->transport->lastRequest()->getHeader('Authorization'));
    }

    public function testAForgedSerializedClientCannotTakeTheKeyOfALiveOne(): void
    {
        $client = $this->client();
        $handle = (new \ReflectionProperty(Client::class, 'keyHandle'));
        $handle->setAccessible(true);
        $value = (string) $handle->getValue($client);
        $payload = 'O:14:"CoolPay\\Client":1:{s:25:"' . "\0CoolPay\\Client\0" . 'keyHandle";s:' . strlen($value) . ':"' . $value . '";}';

        $this->assertTrue(self::refusedWithLogicException(static function () use ($payload): void {
            unserialize($payload);
        }));
        gc_collect_cycles();

        $this->transport->push(200, ['items' => []]);
        $client->paymentMethods->all();
        $this->assertSame('Bearer ' . self::TEST_KEY, $this->transport->lastRequest()->getHeader('Authorization'));
    }

    private static function refusedWithLogicException(callable $call): bool
    {
        try {
            $call();
        } catch (\LogicException $e) {
            return true;
        }

        return false;
    }

    public function testACopiedRequestHasItsOwnAuthorizationAndNeverTakesTheOriginals(): void
    {
        gc_collect_cycles();
        $before = SecretStore::count();
        $request = new Request('GET', 'https://api.example.test/v1/payment-methods', ['Authorization' => 'Bearer ' . self::TEST_KEY], null, 30.0, 10.0);
        $copy = clone $request;
        $this->assertSame($before + 2, SecretStore::count());

        unset($copy);
        $this->assertSame($before + 1, SecretStore::count());
        $this->assertSame('Bearer ' . self::TEST_KEY, $request->getHeader('Authorization'));
        $this->assertSame('Bearer ' . self::TEST_KEY, $request->getHeaders()['Authorization']);

        $copy = clone $request;
        unset($request);
        $this->assertSame('Bearer ' . self::TEST_KEY, $copy->getHeader('Authorization'));
        unset($copy);
        $this->assertSame($before, SecretStore::count());
    }

    public function testVarDumpPrintRAndDebugInfoNeverShowTheKey(): void
    {
        $client = $this->client(['app_info' => ['name' => 'CoolPay-WooCommerce', 'version' => '1.0.0']]);

        ob_start();
        var_dump($client);
        $dump = (string) ob_get_clean();
        $printed = print_r($client, true);
        $debug = print_r($client->__debugInfo(), true);

        foreach ([$dump, $printed, $debug] as $output) {
            $this->assertStringNotContainsString(self::TEST_KEY, $output);
            $this->assertStringNotContainsString(substr(self::TEST_KEY, 11, 20), $output);
            $this->assertStringContainsString('cp_test_sk_********', $output);
        }
        $this->assertStringContainsString('sandbox', $printed);
    }

    public function testRequestDumpRedactsTheAuthorizationHeader(): void
    {
        $client = $this->client();
        $this->transport->push(200, ['items' => []]);
        $client->paymentMethods->all();
        $request = $this->transport->lastRequest();

        ob_start();
        var_dump($request);
        $dump = (string) ob_get_clean();

        $this->assertStringNotContainsString(self::TEST_KEY, $dump);
        $this->assertStringNotContainsString(self::TEST_KEY, print_r($request, true));
        $this->assertStringContainsString('[redacted]', $dump);
    }

    public function testClientCannotBeSerialized(): void
    {
        $this->expectException(\LogicException::class);
        serialize($this->client());
    }

    public function testApiAndNetworkExceptionsNeverContainTheKey(): void
    {
        $client = $this->client(['max_retries' => 0]);
        $this->transport->push(401, ['errorCode' => 'unauthorized', 'message' => 'Invalid API key'], ['X-Request-Id' => 'req-1']);
        $this->transport->pushException(new NetworkException('Could not reach CoolPay (GET http://x/v1/payment-methods): cURL error 7'));

        foreach ([AuthenticationException::class, NetworkException::class] as $expected) {
            try {
                $client->paymentMethods->all();
                $this->fail('Expected ' . $expected);
            } catch (\Exception $e) {
                $this->assertInstanceOf($expected, $e);
                $this->assertStringNotContainsString(self::TEST_KEY, $e->getMessage());
                $this->assertStringNotContainsString(self::TEST_KEY, (string) $e);
                $this->assertStringNotContainsString(self::TEST_KEY, self::libraryFrames($e));
            }
        }
    }

    /**
     * @requires PHP >= 8.2
     */
    public function testInvalidKeyExceptionTraceDoesNotCarryTheKey(): void
    {
        $key = 'cp_test_sk_has spaces so it is invalid but secret-ish 1234567890';
        try {
            new Client($key);
            $this->fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringNotContainsString('has spaces', (string) $e);
            $this->assertStringNotContainsString('has spaces', self::libraryFrames($e));
            $this->assertNotSame('', self::libraryFrames($e));
        }
    }

    /**
     * The trace frames of library code, with their arguments, as print_r() shows them.
     */
    private static function libraryFrames(\Throwable $e): string
    {
        $frames = array_filter($e->getTrace(), static function (array $frame): bool {
            $class = $frame['class'] ?? '';

            return strpos($class, 'CoolPay\\') === 0 && strpos($class, 'CoolPay\\Tests\\') !== 0;
        });

        return $frames === [] ? '' : print_r($frames, true);
    }

    public function testAmountConstantsAreTheDocumentedDefaults(): void
    {
        $this->assertSame(10000, Client::MIN_AMOUNT);
        $this->assertSame(100000000, Client::MAX_AMOUNT);
    }

    public function testAmountsOutsideTheDefaultsAreNotBlockedClientSide(): void
    {
        $client = $this->client();
        $this->transport->push(422, ['errorCode' => 'validation', 'message' => 'Request validation failed']);

        try {
            $client->checkoutSessions->create(['merchant_ref' => 'A-1', 'amount' => 500, 'items' => [['name' => 'x', 'qty' => 1, 'price' => 500]]]);
        } catch (\CoolPay\Exception\ValidationException $e) {
            // The API decided; the request was sent.
        }
        $this->assertCount(1, $this->transport->requests);
    }
}
