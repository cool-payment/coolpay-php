<?php

declare(strict_types=1);

namespace CoolPay\Tests\Integration;

use CoolPay\Client;
use CoolPay\Exception\NetworkException;
use CoolPay\Exception\ValidationException;
use CoolPay\Http\CurlTransport;
use CoolPay\Http\Request;
use CoolPay\Http\StreamTransport;
use CoolPay\Http\TransportInterface;
use CoolPay\Tests\Support\TestCase;

/**
 * Both real transports against a local `php -S` server.
 */
final class TransportTest extends TestCase
{
    /** @var resource|null */
    private static $server;

    /** @var string */
    private static $baseUrl = '';

    public static function setUpBeforeClass(): void
    {
        $port = self::freePort();
        $router = __DIR__ . '/server/router.php';
        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, $router],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        ) ?: null;
        self::$baseUrl = 'http://127.0.0.1:' . $port;

        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            usleep(50000);
        }
        self::fail('The php -S test server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        self::$server = null;
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            self::fail('No free port: ' . $errstr);
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    /**
     * @return array<string, array{callable(): TransportInterface}>
     */
    public function transports(): array
    {
        $transports = [
            'stream' => [static function (): TransportInterface {
                return new StreamTransport();
            }],
        ];
        if (function_exists('curl_init')) {
            $transports['curl'] = [static function (): TransportInterface {
                return new CurlTransport();
            }];
        }

        return $transports;
    }

    /**
     * @param array<string, string> $headers
     */
    private static function request(string $method, string $path, array $headers = [], ?string $body = null, float $timeout = 5.0): Request
    {
        return new Request($method, self::$baseUrl . $path, $headers + [
            'Authorization' => 'Bearer ' . self::TEST_KEY,
            'Accept' => 'application/json',
            'User-Agent' => 'coolpay-php-test',
        ], $body, $timeout, 2.0);
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(string $body): array
    {
        $decoded = json_decode($body, true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @dataProvider transports
     *
     * @param callable(): TransportInterface $make
     */
    public function testGetSendsHeadersAndQuery(callable $make): void
    {
        $response = $make()->send(self::request('GET', '/echo?a=1&b=x%20y'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('req-echo-1', $response->getHeader('X-Request-Id'));
        $this->assertSame('req-echo-1', $response->getHeaders()['x-request-id']);
        $echo = self::json($response->getBody());
        $this->assertSame('GET', $echo['method']);
        $this->assertSame('/echo?a=1&b=x%20y', $echo['uri']);
        $this->assertSame('Bearer ' . self::TEST_KEY, $echo['headers']['authorization']);
        $this->assertSame('coolpay-php-test', $echo['headers']['user-agent']);
        $this->assertSame('', $echo['body']);
    }

    /**
     * @dataProvider transports
     *
     * @param callable(): TransportInterface $make
     */
    public function testPostSendsTheJsonBodyUnchanged(callable $make): void
    {
        $body = '{"merchant_ref":"WC-1","items":[{"name":"Bolu pandan 🍰 / ü","qty":1,"price":15000}]}';
        $response = $make()->send(self::request('POST', '/echo', ['Content-Type' => 'application/json', 'Idempotency-Key' => 'k-1'], $body));

        $echo = self::json($response->getBody());
        $this->assertSame('POST', $echo['method']);
        $this->assertSame($body, $echo['body']);
        $this->assertSame('application/json', $echo['headers']['content-type']);
        $this->assertSame((string) strlen($body), $echo['headers']['content-length']);
        $this->assertSame('k-1', $echo['headers']['idempotency-key']);
        $this->assertArrayNotHasKey('expect', $echo['headers']);
    }

    /**
     * @dataProvider transports
     *
     * @param callable(): TransportInterface $make
     */
    public function testPostWithoutBodySendsZeroLength(callable $make): void
    {
        $response = $make()->send(self::request('POST', '/echo', ['Idempotency-Key' => 'close-1']));

        $echo = self::json($response->getBody());
        $this->assertSame('POST', $echo['method']);
        $this->assertSame('', $echo['body']);
        $this->assertSame('0', $echo['headers']['content-length'] ?? '0');
        $this->assertArrayNotHasKey('content-type', $echo['headers']);
    }

    /**
     * @dataProvider transports
     *
     * @param callable(): TransportInterface $make
     */
    public function testErrorStatusIsAResponseNotAnException(callable $make): void
    {
        $response = $make()->send(self::request('GET', '/echo?status=422'));
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('GET', self::json($response->getBody())['method']);

        $response = $make()->send(self::request('GET', '/missing'));
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('not_found', self::json($response->getBody())['errorCode']);
    }

    /**
     * @dataProvider transports
     *
     * @param callable(): TransportInterface $make
     */
    public function testRepeatedHeadersAreJoined(callable $make): void
    {
        $response = $make()->send(self::request('GET', '/headers'));

        $this->assertSame('a=1, b=2', $response->getHeader('set-cookie'));
        $this->assertSame('7', $response->getHeader('Retry-After'));
    }

    /**
     * @dataProvider transports
     *
     * @param callable(): TransportInterface $make
     */
    public function testRedirectsAreNotFollowed(callable $make): void
    {
        $response = $make()->send(self::request('GET', '/redirect'));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/echo', $response->getHeader('location'));
    }

    /**
     * @dataProvider transports
     *
     * @param callable(): TransportInterface $make
     */
    public function testLargeChunkedBodyIsReadCompletely(callable $make): void
    {
        $response = $make()->send(self::request('GET', '/big'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(50 * 4096, strlen((string) self::json($response->getBody())['data']));
    }

    /**
     * @dataProvider transports
     *
     * @param callable(): TransportInterface $make
     */
    public function testTimeoutThrowsNetworkException(callable $make): void
    {
        $started = microtime(true);
        try {
            $make()->send(self::request('GET', '/slow?ms=3000', [], null, 1.0));
            $this->fail('Expected NetworkException');
        } catch (NetworkException $e) {
            $this->assertLessThan(2.5, microtime(true) - $started);
            $this->assertStringContainsString('Could not reach CoolPay', $e->getMessage());
            $this->assertStringNotContainsString(self::TEST_KEY, $e->getMessage());
        }
        // Let the single-threaded server finish the slow answer before the next test.
        usleep(2200000);
    }

    /**
     * @dataProvider transports
     *
     * @param callable(): TransportInterface $make
     */
    public function testConnectionRefusedThrowsNetworkException(callable $make): void
    {
        $request = new Request('GET', 'http://127.0.0.1:' . self::freePort() . '/echo', [], null, 2.0, 1.0);

        $this->expectException(NetworkException::class);
        $make()->send($request);
    }

    /**
     * @dataProvider transports
     *
     * @param callable(): TransportInterface $make
     */
    public function testClientEndToEndOverTheTransport(callable $make): void
    {
        $client = new Client(self::TEST_KEY, ['base_url' => self::$baseUrl, 'transport' => $make(), 'max_retries' => 0]);

        $echo = $client->request('POST', '/echo', ['x' => 'y z'], ['merchant_ref' => 'WC-1'], ['idempotency_key' => 'k-2']);
        $this->assertSame('/echo?x=y%20z', $echo['uri']);
        $this->assertSame('{"merchant_ref":"WC-1"}', $echo['body']);
        $this->assertSame('k-2', $echo['headers']['idempotency-key']);
        $this->assertSame($client->getUserAgent(), $echo['headers']['user-agent']);

        try {
            $client->request('GET', '/echo', ['status' => '422']);
            $this->fail('Expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertSame(422, $e->getHttpStatus());
            $this->assertSame('req-echo-1', $e->getRequestId());
        }
    }
}
