<?php

declare(strict_types=1);

namespace CoolPay\Tests\Unit;

use CoolPay\Client;
use CoolPay\Tests\Support\TestCase;

final class RequestBuildingTest extends TestCase
{
    private const UUID_V4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    public function testGetRequestHeadersAndUrl(): void
    {
        $client = $this->client();
        $this->transport->push(200, ['sandbox' => true, 'items' => []]);

        $result = $client->paymentMethods->all();

        $this->assertSame(['sandbox' => true, 'items' => []], $result);
        $request = $this->transport->lastRequest();
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('https://api.coolpay.id/v1/payment-methods', $request->getUrl());
        $this->assertSame('Bearer ' . self::TEST_KEY, $request->getHeader('Authorization'));
        $this->assertSame('application/json', $request->getHeader('Accept'));
        $this->assertSame('coolpay-php/' . Client::VERSION . ' (PHP ' . PHP_VERSION . ')', $request->getHeader('User-Agent'));
        $this->assertNull($request->getHeader('Content-Type'));
        $this->assertNull($request->getHeader('Idempotency-Key'));
        $this->assertNull($request->getBody());
        $this->assertSame(30.0, $request->getTimeout());
        $this->assertSame(10.0, $request->getConnectTimeout());
    }

    public function testUserAgentWithAppInfo(): void
    {
        $client = $this->client(['app_info' => [
            'name' => 'CoolPay-WooCommerce',
            'version' => '1.0.0',
            'platform' => 'WordPress 6.9; WooCommerce 10.3',
        ]]);
        $this->transport->push(200, ['items' => []]);
        $client->paymentMethods->all();

        $expected = 'CoolPay-WooCommerce/1.0.0 (WordPress 6.9; WooCommerce 10.3; PHP ' . PHP_VERSION . ') coolpay-php/1.0.0';
        $this->assertSame($expected, $this->transport->lastRequest()->getHeader('User-Agent'));
        $this->assertSame($expected, $client->getUserAgent());
    }

    public function testUserAgentWithNameOnly(): void
    {
        $client = $this->client(['app_info' => ['name' => 'CoolPay-WHMCS']]);

        $this->assertSame('CoolPay-WHMCS (PHP ' . PHP_VERSION . ') coolpay-php/1.0.0', $client->getUserAgent());
    }

    public function testTimeoutOptionsReachTheTransport(): void
    {
        $client = $this->client(['timeout' => 12.5, 'connect_timeout' => 3]);
        $this->transport->push(200, ['items' => []]);
        $client->paymentMethods->all();

        $this->assertSame(12.5, $this->transport->lastRequest()->getTimeout());
        $this->assertSame(3.0, $this->transport->lastRequest()->getConnectTimeout());
    }

    public function testPostSendsJsonBodyContentTypeAndGivenIdempotencyKey(): void
    {
        $client = $this->client();
        $this->transport->push(201, ['id' => 'abc', 'token' => 't']);
        $params = [
            'merchant_ref' => 'WC-123',
            'amount' => 254500,
            'shipping_fee' => 4500,
            'items' => [['name' => 'Kue lapis legit "spesial" / 1 loyang', 'qty' => 1, 'price' => 250000]],
            'customer' => ['name' => 'Dewi Lestari', 'email' => 'dewi@example.com'],
        ];

        $result = $client->checkoutSessions->create($params, ['idempotency_key' => 'order-123-254500']);

        $this->assertSame(['id' => 'abc', 'token' => 't'], $result);
        $request = $this->transport->lastRequest();
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://api.coolpay.id/v1/checkout/sessions', $request->getUrl());
        $this->assertSame('application/json', $request->getHeader('Content-Type'));
        $this->assertSame('order-123-254500', $request->getHeader('Idempotency-Key'));
        $this->assertSame($params, json_decode((string) $request->getBody(), true));
        $this->assertStringContainsString('"Kue lapis legit \"spesial\" / 1 loyang"', (string) $request->getBody());
    }

    public function testUnicodeIsSentAsIs(): void
    {
        $client = $this->client();
        $this->transport->push(201, []);
        $client->checkoutSessions->create(['merchant_ref' => 'Pesanan-ü', 'items' => [['name' => 'Bolu pandan 🍰', 'qty' => 1, 'price' => 1]]]);

        $body = (string) $this->transport->lastRequest()->getBody();
        $this->assertStringContainsString('Bolu pandan 🍰', $body);
        $this->assertStringContainsString('Pesanan-ü', $body);
    }

    public function testInvalidUtf8BodyIsRefusedBeforeSending(): void
    {
        $client = $this->client();

        try {
            $client->checkoutSessions->create(['merchant_ref' => "Pesanan \xE9"]);
            $this->fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('UTF-8', $e->getMessage());
        }
        $this->assertSame([], $this->transport->requests);
    }

    public function testPostWithoutKeyGetsARandomUuidV4(): void
    {
        $client = $this->client();
        $this->transport->push(201, [])->push(201, []);

        $client->transactions->create(['method' => 'va_bca', 'merchant_ref' => 'INV-1', 'amount' => 15000]);
        $client->transactions->create(['method' => 'va_bca', 'merchant_ref' => 'INV-1', 'amount' => 15000]);

        $first = (string) $this->transport->requests[0]->getHeader('Idempotency-Key');
        $second = (string) $this->transport->requests[1]->getHeader('Idempotency-Key');
        $this->assertMatchesRegularExpression(self::UUID_V4, $first);
        $this->assertMatchesRegularExpression(self::UUID_V4, $second);
        $this->assertNotSame($first, $second);
    }

    public function testNullIdempotencyKeyMeansGenerate(): void
    {
        $client = $this->client();
        $this->transport->push(201, []);
        $client->paymentLinks->create(['title' => 'Kue', 'amount' => 350000], ['idempotency_key' => null]);

        $this->assertMatchesRegularExpression(self::UUID_V4, (string) $this->transport->lastRequest()->getHeader('Idempotency-Key'));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public function invalidIdempotencyKeys(): array
    {
        return [
            'empty' => [''],
            'too long' => [str_repeat('k', 256)],
            'newline' => ["order-1\r\nX-Evil: 1"],
            'non ascii' => ['pesanan-ü'],
            'integer' => [123],
        ];
    }

    /**
     * @dataProvider invalidIdempotencyKeys
     *
     * @param mixed $key
     */
    public function testInvalidIdempotencyKeyIsRefused($key): void
    {
        $client = $this->client();
        $this->expectException(\InvalidArgumentException::class);
        $client->checkoutSessions->create(['merchant_ref' => 'X'], ['idempotency_key' => $key]);
    }

    public function testLongestIdempotencyKeyIsAccepted(): void
    {
        $client = $this->client();
        $this->transport->push(201, []);
        $client->checkoutSessions->create(['merchant_ref' => 'X'], ['idempotency_key' => str_repeat('k', 255)]);

        $this->assertSame(str_repeat('k', 255), $this->transport->lastRequest()->getHeader('Idempotency-Key'));
    }

    public function testUnknownRequestOptionIsRefused(): void
    {
        $client = $this->client();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('idempotencyKey');
        $client->checkoutSessions->create(['merchant_ref' => 'X'], ['idempotencyKey' => 'abc']);
    }

    public function testIdempotencyKeyOnGetIsRefused(): void
    {
        $client = $this->client();
        $this->expectException(\InvalidArgumentException::class);
        $client->request('GET', '/v1/payment-methods', null, null, ['idempotency_key' => 'abc']);
    }

    public function testPathParametersAreRawUrlEncoded(): void
    {
        $client = $this->client();
        $this->transport->push(200, [])->push(200, [])->push(200, [])->push(200, [])->push(200, []);

        $client->checkoutSessions->retrieve('0193a1b2-7c3d-7e4f-8a5b-6c7d8e9f0a1b');
        $client->transactions->retrieve('admin?x=1#y');
        $client->transactions->close('TEST OP 0001');
        $client->paymentLinks->retrieve('a+b c');
        $client->checkoutSessions->retrieve('ü');

        $urls = array_map(static function ($request): string {
            return $request->getUrl();
        }, $this->transport->requests);
        $this->assertSame([
            'https://api.coolpay.id/v1/checkout/sessions/0193a1b2-7c3d-7e4f-8a5b-6c7d8e9f0a1b',
            'https://api.coolpay.id/v1/transactions/admin%3Fx%3D1%23y',
            'https://api.coolpay.id/v1/transactions/TEST%20OP%200001/close',
            'https://api.coolpay.id/v1/payment-links/a%2Bb%20c',
            'https://api.coolpay.id/v1/checkout/sessions/%C3%BC',
        ], $urls);
    }

    public function testCloseIsAPostWithoutBodyButWithIdempotencyKey(): void
    {
        $client = $this->client();
        $this->transport->push(200, ['status' => 'CANCELED']);
        $client->transactions->close('TEST-OP-0001', ['idempotency_key' => 'close-TEST-OP-0001']);

        $request = $this->transport->lastRequest();
        $this->assertSame('POST', $request->getMethod());
        $this->assertNull($request->getBody());
        $this->assertNull($request->getHeader('Content-Type'));
        $this->assertSame('close-TEST-OP-0001', $request->getHeader('Idempotency-Key'));
    }

    /**
     * @return array<string, array{callable(Client): mixed}>
     */
    public function emptyIdentifiers(): array
    {
        return [
            'session' => [static function (Client $c) {
                return $c->checkoutSessions->retrieve('');
            }],
            'transaction' => [static function (Client $c) {
                return $c->transactions->retrieve('');
            }],
            'close' => [static function (Client $c) {
                return $c->transactions->close('');
            }],
            'link' => [static function (Client $c) {
                return $c->paymentLinks->retrieve('');
            }],
        ];
    }

    /**
     * @dataProvider emptyIdentifiers
     *
     * @param callable(Client): mixed $call
     */
    public function testEmptyIdentifierIsRefused(callable $call): void
    {
        $client = $this->client();
        $this->expectException(\InvalidArgumentException::class);
        $call($client);
    }

    /**
     * @return array<string, array{string}>
     */
    public function unsafeIdentifiers(): array
    {
        return [
            'dot' => ['.'],
            'dot dot' => ['..'],
            'slash' => ['TEST/0001'],
            'traversal' => ['../admin'],
            'leading slash' => ['/TEST-0001'],
            'backslash' => ['TEST\\0001'],
            'newline' => ["TEST-0001\n"],
            'nul' => ["TEST\0"],
            'too long' => [str_repeat('A', 201)],
        ];
    }

    /**
     * @dataProvider unsafeIdentifiers
     */
    public function testIdentifiersThatCouldChangeTheRouteAreRefused(string $id): void
    {
        $client = $this->client();
        foreach ([
            static function () use ($client, $id) {
                return $client->checkoutSessions->retrieve($id);
            },
            static function () use ($client, $id) {
                return $client->transactions->retrieve($id);
            },
            static function () use ($client, $id) {
                return $client->transactions->close($id);
            },
            static function () use ($client, $id) {
                return $client->paymentLinks->retrieve($id);
            },
        ] as $call) {
            try {
                $call();
                $this->fail('Expected InvalidArgumentException for ' . json_encode($id));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('not a valid CoolPay identifier', $e->getMessage());
            }
        }
        $this->assertSame([], $this->transport->requests);
    }

    public function testDotsInsideAnIdentifierAreFine(): void
    {
        $client = $this->client();
        $this->transport->push(200, [])->push(200, []);

        $client->transactions->retrieve('...');
        $client->transactions->retrieve('TEST.0001');

        $this->assertSame('https://api.coolpay.id/v1/transactions/...', $this->transport->requests[0]->getUrl());
        $this->assertSame('https://api.coolpay.id/v1/transactions/TEST.0001', $this->transport->requests[1]->getUrl());
    }

    public function testQueryEncoding(): void
    {
        $client = $this->client();
        $this->transport->push(200, ['data' => [], 'has_more' => false, 'next_cursor' => null])->push(200, [])->push(200, []);

        $client->transactions->all([
            'limit' => 50,
            'status' => 'PAID',
            'merchant_ref' => 'WC 12/3&x=y',
            'created_from' => '2026-11-01T00:00:00+07:00',
            'cursor' => null,
        ]);
        $client->paymentMethods->all(['include_unavailable' => true, 'group' => 'va']);
        $client->paymentMethods->fees(['amount' => 150000, 'method' => 'va_bca']);

        $this->assertSame(
            'https://api.coolpay.id/v1/transactions?limit=50&status=PAID&merchant_ref=WC%2012%2F3%26x%3Dy&created_from=2026-11-01T00%3A00%3A00%2B07%3A00',
            $this->transport->requests[0]->getUrl()
        );
        $this->assertSame('https://api.coolpay.id/v1/payment-methods?include_unavailable=true&group=va', $this->transport->requests[1]->getUrl());
        $this->assertSame('https://api.coolpay.id/v1/payment-methods/fees?amount=150000&method=va_bca', $this->transport->requests[2]->getUrl());
    }

    public function testFalseBooleanQueryValue(): void
    {
        $client = $this->client();
        $this->transport->push(200, []);
        $client->paymentMethods->all(['include_unavailable' => false]);

        $this->assertSame('https://api.coolpay.id/v1/payment-methods?include_unavailable=false', $this->transport->lastRequest()->getUrl());
    }

    public function testNestedQueryValueIsRefused(): void
    {
        $client = $this->client();
        $this->expectException(\InvalidArgumentException::class);
        $client->request('GET', '/v1/transactions', ['status' => ['PAID', 'FAILED']]);
    }

    public function testEmptyParamsAreSentAsAnObject(): void
    {
        $client = $this->client();
        $this->transport->push(422, ['errorCode' => 'validation', 'message' => 'Request validation failed']);

        try {
            $client->checkoutSessions->create([]);
        } catch (\CoolPay\Exception\ValidationException $e) {
            // expected
        }
        $this->assertSame('{}', $this->transport->lastRequest()->getBody());
    }

    public function testLowLevelRequestNeedsALeadingSlash(): void
    {
        $client = $this->client();
        $this->expectException(\InvalidArgumentException::class);
        $client->request('GET', 'v1/openapi.json');
    }

    public function testLowLevelRequestForAnUnwrappedRoute(): void
    {
        $client = $this->client();
        $this->transport->push(200, ['openapi' => '3.1.0']);

        $this->assertSame(['openapi' => '3.1.0'], $client->request('get', '/v1/openapi.json'));
        $this->assertSame('GET', $this->transport->lastRequest()->getMethod());
    }
}
