<?php

declare(strict_types=1);

namespace CoolPay\Tests\Unit;

use CoolPay\Client;
use CoolPay\Exception\NetworkException;
use CoolPay\Exception\RateLimitException;
use CoolPay\Exception\ServerException;
use CoolPay\Exception\ValidationException;
use CoolPay\Tests\Support\TestCase;

final class RetryTest extends TestCase
{
    public function testGetIsRetriedAfter5xxThenSucceeds(): void
    {
        $client = $this->client();
        $this->transport
            ->push(503, ['errorCode' => 'unavailable', 'message' => 'x'])
            ->push(502, ['errorCode' => 'pjp_unavailable', 'message' => 'x'])
            ->push(200, ['items' => ['ok']]);

        $this->assertSame(['items' => ['ok']], $client->paymentMethods->all());
        $this->assertCount(3, $this->transport->requests);
        $this->assertCount(2, $this->sleeps);
    }

    public function testRetriesStopAtMaxRetries(): void
    {
        $client = $this->client(['max_retries' => 2]);
        $this->transport
            ->push(500, ['errorCode' => 'internal', 'message' => 'x'])
            ->push(500, ['errorCode' => 'internal', 'message' => 'x'])
            ->push(500, ['errorCode' => 'internal', 'message' => 'x'])
            ->push(200, []);

        try {
            $client->paymentMethods->all();
            $this->fail('Expected ServerException');
        } catch (ServerException $e) {
            $this->assertSame(500, $e->getHttpStatus());
        }
        $this->assertCount(3, $this->transport->requests);
        $this->assertCount(2, $this->sleeps);
    }

    public function testNoRetryWhenMaxRetriesIsZero(): void
    {
        $client = $this->client(['max_retries' => 0]);
        $this->transport->push(503, ['errorCode' => 'unavailable', 'message' => 'x']);

        $this->expectException(ServerException::class);
        try {
            $client->paymentMethods->all();
        } finally {
            $this->assertCount(1, $this->transport->requests);
            $this->assertSame([], $this->sleeps);
        }
    }

    public function testBackoffGrowsWithJitterWithinBounds(): void
    {
        $client = $this->client(['max_retries' => 4]);
        for ($i = 0; $i < 4; $i++) {
            $this->transport->push(500, ['errorCode' => 'internal', 'message' => 'x']);
        }
        $this->transport->push(200, []);

        $client->paymentMethods->all();

        $this->assertCount(4, $this->sleeps);
        $bounds = [[0.4, 0.6], [0.8, 1.2], [1.6, 2.4], [3.2, 4.8]];
        foreach ($this->sleeps as $i => $seconds) {
            $this->assertGreaterThanOrEqual($bounds[$i][0], $seconds, "sleep $i");
            $this->assertLessThanOrEqual($bounds[$i][1], $seconds, "sleep $i");
        }
    }

    public function testRetryAfterIsHonoured(): void
    {
        $client = $this->client();
        $this->transport
            ->push(429, ['errorCode' => 'rate_limited', 'message' => 'x'], ['Retry-After' => '3'])
            ->push(200, ['ok' => true]);

        $this->assertSame(['ok' => true], $client->paymentMethods->all());
        $this->assertSame([3.0], $this->sleeps);
    }

    public function testRetryAfterZeroStillWaitsTheSmallBackoff(): void
    {
        $client = $this->client();
        $this->transport
            ->push(429, ['errorCode' => 'rate_limited', 'message' => 'x'], ['Retry-After' => '0'])
            ->push(200, []);

        $client->paymentMethods->all();
        $this->assertCount(1, $this->sleeps);
        $this->assertGreaterThan(0.0, $this->sleeps[0]);
        $this->assertLessThanOrEqual(0.6, $this->sleeps[0]);
    }

    public function testRetryAfterLongerThanTheLimitIsNotWaitedFor(): void
    {
        $client = $this->client();
        $this->transport
            ->push(429, ['errorCode' => 'rate_limited', 'message' => 'x'], ['Retry-After' => (string) (Client::MAX_RETRY_AFTER + 1)])
            ->push(200, []);

        try {
            $client->paymentMethods->all();
            $this->fail('Expected RateLimitException');
        } catch (RateLimitException $e) {
            $this->assertSame(Client::MAX_RETRY_AFTER + 1, $e->getRetryAfter());
        }
        $this->assertCount(1, $this->transport->requests);
        $this->assertSame([], $this->sleeps);
    }

    public function testNetworkErrorOnGetIsRetried(): void
    {
        $client = $this->client();
        $this->transport
            ->pushException(new NetworkException('Could not reach CoolPay: cURL error 28: timed out'))
            ->push(200, ['ok' => true]);

        $this->assertSame(['ok' => true], $client->transactions->retrieve('TEST-0001'));
        $this->assertCount(2, $this->transport->requests);
        $this->assertCount(1, $this->sleeps);
    }

    public function testNetworkErrorIsThrownAfterTheLastRetry(): void
    {
        $client = $this->client(['max_retries' => 1]);
        $this->transport
            ->pushException(new NetworkException('first'))
            ->pushException(new NetworkException('second'));

        $this->expectException(NetworkException::class);
        $this->expectExceptionMessage('second');
        $client->paymentMethods->all();
    }

    public function testPostIsRetriedWithTheSameIdempotencyKey(): void
    {
        $client = $this->client();
        $this->transport
            ->pushException(new NetworkException('reset'))
            ->push(503, ['errorCode' => 'unavailable', 'message' => 'x'])
            ->push(201, ['id' => 'abc']);

        $result = $client->checkoutSessions->create(['merchant_ref' => 'WC-1'], ['idempotency_key' => 'wc-order-1']);

        $this->assertSame(['id' => 'abc'], $result);
        $this->assertCount(3, $this->transport->requests);
        foreach ($this->transport->requests as $request) {
            $this->assertSame('wc-order-1', $request->getHeader('Idempotency-Key'));
            $this->assertSame('{"merchant_ref":"WC-1"}', $request->getBody());
        }
    }

    public function testPostWithAGeneratedKeyReusesItOnRetry(): void
    {
        $client = $this->client();
        $this->transport
            ->push(500, ['errorCode' => 'internal', 'message' => 'x'])
            ->push(201, ['id' => 'abc']);

        $client->transactions->create(['method' => 'va_bca', 'merchant_ref' => 'INV-1', 'amount' => 15000]);

        $keys = array_map(static function ($request) {
            return $request->getHeader('Idempotency-Key');
        }, $this->transport->requests);
        $this->assertCount(2, $keys);
        $this->assertNotNull($keys[0]);
        $this->assertSame($keys[0], $keys[1]);
    }

    /**
     * @return array<string, array{int, string}>
     */
    public function nonRetryableStatuses(): array
    {
        return [
            'HTTP 400' => [400, 'bad_request'],
            'HTTP 401' => [401, 'unauthorized'],
            'HTTP 403' => [403, 'live_mode_unavailable'],
            'HTTP 404' => [404, 'not_found'],
            'HTTP 409' => [409, 'conflict'],
            'HTTP 410' => [410, 'checkout_session_closed'],
            'HTTP 422' => [422, 'validation'],
        ];
    }

    /**
     * @dataProvider nonRetryableStatuses
     */
    public function testClientErrorsAreNotRetried(int $status, string $code): void
    {
        $client = $this->client();
        $this->transport->push($status, ['errorCode' => $code, 'message' => 'x'], ['Retry-After' => '1'])->push(200, []);

        try {
            $client->checkoutSessions->create(['merchant_ref' => 'X'], ['idempotency_key' => 'k']);
            $this->fail('Expected an exception');
        } catch (\CoolPay\Exception\ApiErrorException $e) {
            $this->assertSame($status, $e->getHttpStatus());
        }
        $this->assertCount(1, $this->transport->requests);
        $this->assertSame([], $this->sleeps);
    }

    public function testValidationErrorIsNotRetried(): void
    {
        $client = $this->client();
        $this->transport->push(422, ['errorCode' => 'amount_mismatch', 'message' => 'x']);

        $this->expectException(ValidationException::class);
        $client->checkoutSessions->create(['merchant_ref' => 'X']);
    }
}
