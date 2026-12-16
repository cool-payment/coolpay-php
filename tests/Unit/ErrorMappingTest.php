<?php

declare(strict_types=1);

namespace CoolPay\Tests\Unit;

use CoolPay\Exception\ApiErrorException;
use CoolPay\Exception\AuthenticationException;
use CoolPay\Exception\ConflictException;
use CoolPay\Exception\CoolPayException;
use CoolPay\Exception\GoneException;
use CoolPay\Exception\NetworkException;
use CoolPay\Exception\NotFoundException;
use CoolPay\Exception\PermissionException;
use CoolPay\Exception\RateLimitException;
use CoolPay\Exception\ServerException;
use CoolPay\Exception\UnexpectedValueException;
use CoolPay\Exception\ValidationException;
use CoolPay\Tests\Support\TestCase;

final class ErrorMappingTest extends TestCase
{
    /**
     * @return array<string, array{int, string, string, mixed}>
     */
    public function errorResponses(): array
    {
        return [
            '400 bad_request' => [400, ApiErrorException::class, 'bad_request', null],
            '401 unauthorized' => [401, AuthenticationException::class, 'unauthorized', null],
            '403 live_mode_unavailable' => [403, PermissionException::class, 'live_mode_unavailable', null],
            '403 ip_not_allowed' => [403, PermissionException::class, 'forbidden', ['reason' => 'ip_not_allowed']],
            '404 not_found' => [404, NotFoundException::class, 'not_found', null],
            '409 invalid_state' => [409, ConflictException::class, 'invalid_state', ['reason' => 'merchant_not_active', 'status' => 'draft']],
            '410 checkout_session_closed' => [410, GoneException::class, 'checkout_session_closed', ['status' => 'completed']],
            '413 payload_too_large' => [413, ApiErrorException::class, 'payload_too_large', null],
            '422 amount_mismatch' => [422, ValidationException::class, 'amount_mismatch', ['amount' => 50000, 'items_total' => 1000, 'shipping_fee' => 0]],
            '429 rate_limited' => [429, RateLimitException::class, 'rate_limited', ['retryAfter' => 30]],
            '500 internal' => [500, ServerException::class, 'internal', null],
            '502 pjp_unavailable' => [502, ServerException::class, 'pjp_unavailable', ['reason' => 'timeout']],
            '503 unavailable' => [503, ServerException::class, 'unavailable', ['reason' => 'database_busy']],
        ];
    }

    /**
     * @dataProvider errorResponses
     *
     * @param class-string<ApiErrorException> $class
     * @param mixed                           $details
     */
    public function testErrorStatusMapsToItsException(int $status, string $class, string $code, $details): void
    {
        $client = $this->client(['max_retries' => 0]);
        $body = ['errorCode' => $code, 'message' => 'Something about ' . $code];
        if ($details !== null) {
            $body['details'] = $details;
        }
        $this->transport->push($status, $body, ['X-Request-Id' => '01a27aae-8ee9-7bcf-b11d-c7178762ddd3']);

        try {
            $client->paymentMethods->all();
            $this->fail('Expected ' . $class);
        } catch (ApiErrorException $e) {
            $this->assertSame($class, get_class($e));
            $this->assertInstanceOf(CoolPayException::class, $e);
            $this->assertInstanceOf(\RuntimeException::class, $e);
            $this->assertSame($status, $e->getHttpStatus());
            $this->assertSame($status, $e->getCode());
            $this->assertSame($code, $e->getErrorCode());
            $this->assertSame($details, $e->getDetails());
            $this->assertSame('01a27aae-8ee9-7bcf-b11d-c7178762ddd3', $e->getRequestId());
            $this->assertSame(
                "CoolPay API error $status $code: Something about $code (request ID 01a27aae-8ee9-7bcf-b11d-c7178762ddd3)",
                $e->getMessage()
            );
        }
    }

    public function testValidationIssues(): void
    {
        $client = $this->client();
        $this->transport->push(422, [
            'errorCode' => 'validation',
            'message' => 'Request validation failed',
            'details' => ['issues' => [
                ['path' => 'items.0.qty', 'message' => 'Too small: expected number to be >=1'],
                ['path' => '', 'message' => 'Unrecognized key: "bogus"'],
            ]],
        ]);

        try {
            $client->checkoutSessions->create(['merchant_ref' => 'X']);
            $this->fail('Expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertSame('validation', $e->getErrorCode());
            $this->assertSame([
                ['path' => 'items.0.qty', 'message' => 'Too small: expected number to be >=1'],
                ['path' => '', 'message' => 'Unrecognized key: "bogus"'],
            ], $e->getIssues());
        }
    }

    public function testValidationIssuesAreEmptyForOther422Codes(): void
    {
        $client = $this->client();
        $this->transport->push(422, ['errorCode' => 'amount_mismatch', 'message' => 'x', 'details' => ['amount' => 1]]);

        try {
            $client->checkoutSessions->create(['merchant_ref' => 'X']);
            $this->fail('Expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertSame([], $e->getIssues());
        }
    }

    public function testAReusedIdempotencyKeyIsRecognised(): void
    {
        $client = $this->client();
        // The answer of the dev stack, observed 16 Dec 2026: no details, only the message.
        $this->transport->push(422, ['errorCode' => 'validation', 'message' => 'This idempotency key was already used for a different request.']);
        $this->transport->push(422, ['errorCode' => 'validation', 'message' => 'Request validation failed', 'details' => ['issues' => [['path' => 'amount', 'message' => 'Too small']]]]);
        $this->transport->push(422, ['errorCode' => 'amount_mismatch', 'message' => 'x', 'details' => ['amount' => 1]]);

        $answers = [];
        for ($i = 0; $i < 3; $i++) {
            try {
                $client->checkoutSessions->create(['merchant_ref' => 'X'], ['idempotency_key' => 'order-1-15000-1']);
            } catch (ValidationException $e) {
                $answers[] = $e->isIdempotencyKeyReused();
            }
        }

        $this->assertSame([true, false, false], $answers);
    }

    public function testRateLimitRetryAfterFromHeader(): void
    {
        $client = $this->client(['max_retries' => 0]);
        $this->transport->push(429, ['errorCode' => 'rate_limited', 'message' => 'Too many requests'], ['Retry-After' => '42']);

        try {
            $client->paymentMethods->all();
            $this->fail('Expected RateLimitException');
        } catch (RateLimitException $e) {
            $this->assertSame(42, $e->getRetryAfter());
        }
    }

    public function testRateLimitRetryAfterFromDetails(): void
    {
        $client = $this->client(['max_retries' => 0]);
        $this->transport->push(429, ['errorCode' => 'rate_limited', 'message' => 'x', 'details' => ['retryAfter' => 7]]);

        try {
            $client->paymentMethods->all();
            $this->fail('Expected RateLimitException');
        } catch (RateLimitException $e) {
            $this->assertSame(7, $e->getRetryAfter());
        }
    }

    public function testRateLimitWithoutRetryAfter(): void
    {
        $client = $this->client(['max_retries' => 0]);
        $this->transport->push(429, ['errorCode' => 'rate_limited', 'message' => 'x']);

        try {
            $client->paymentMethods->all();
            $this->fail('Expected RateLimitException');
        } catch (RateLimitException $e) {
            $this->assertNull($e->getRetryAfter());
        }
    }

    public function testRetryAfterParsing(): void
    {
        $now = 1797000000;
        $this->assertSame(5, RateLimitException::parseRetryAfter('5'));
        $this->assertSame(5, RateLimitException::parseRetryAfter(' 5 '));
        $this->assertSame(0, RateLimitException::parseRetryAfter('0'));
        $this->assertSame(120, RateLimitException::parseRetryAfter(gmdate('D, d M Y H:i:s', $now + 120) . ' GMT', $now));
        $this->assertSame(0, RateLimitException::parseRetryAfter(gmdate('D, d M Y H:i:s', $now - 120) . ' GMT', $now));
        $this->assertNull(RateLimitException::parseRetryAfter(null));
        $this->assertNull(RateLimitException::parseRetryAfter(''));
        $this->assertNull(RateLimitException::parseRetryAfter('soon'));
        $this->assertNull(RateLimitException::parseRetryAfter('-5'));
    }

    public function testNonJsonErrorBodyStillMapsByStatus(): void
    {
        $client = $this->client(['max_retries' => 0]);
        $this->transport->push(502, '<html><body>502 Bad Gateway</body></html>', ['Content-Type' => 'text/html']);

        try {
            $client->paymentMethods->all();
            $this->fail('Expected ServerException');
        } catch (ServerException $e) {
            $this->assertSame(502, $e->getHttpStatus());
            $this->assertNull($e->getErrorCode());
            $this->assertNull($e->getDetails());
            $this->assertNull($e->getRequestId());
            $this->assertSame('CoolPay API error 502: the response body is not JSON', $e->getMessage());
        }
    }

    public function testErrorMessageIsSanitized(): void
    {
        $client = $this->client(['max_retries' => 0]);
        $this->transport->push(400, ['errorCode' => 'bad_request', 'message' => "line one\nline two\x00" . str_repeat('x', 600)]);

        try {
            $client->paymentMethods->all();
            $this->fail('Expected ApiErrorException');
        } catch (ApiErrorException $e) {
            $this->assertStringNotContainsString("\n", $e->getMessage());
            $this->assertStringNotContainsString("\x00", $e->getMessage());
            $this->assertLessThan(600, strlen($e->getMessage()));
        }
    }

    public function testRedirectIsAnApiError(): void
    {
        $client = $this->client();
        $this->transport->push(301, '', ['Location' => 'https://elsewhere.example/']);

        $this->expectException(ApiErrorException::class);
        $this->expectExceptionMessage('CoolPay API error 301');
        $client->paymentMethods->all();
    }

    /**
     * @return array<string, array{string}>
     */
    public function nonObjectSuccessBodies(): array
    {
        return [
            'html' => ['<html>maintenance</html>'],
            'empty' => [''],
            'json string' => ['"ok"'],
            'json null' => ['null'],
            'truncated json' => ['{"id":"abc"'],
        ];
    }

    /**
     * @dataProvider nonObjectSuccessBodies
     */
    public function testSuccessWithANonJsonBodyIsUnexpectedValue(string $body): void
    {
        $client = $this->client();
        $this->transport->push(200, $body, ['X-Request-Id' => 'req-9']);

        try {
            $client->paymentMethods->all();
            $this->fail('Expected UnexpectedValueException');
        } catch (UnexpectedValueException $e) {
            $this->assertInstanceOf(CoolPayException::class, $e);
            $this->assertStringContainsString('HTTP 200', $e->getMessage());
            $this->assertStringContainsString('req-9', $e->getMessage());
        }
    }

    public function testNetworkExceptionIsPassedThrough(): void
    {
        $client = $this->client(['max_retries' => 0]);
        $this->transport->pushException(new NetworkException('Could not reach CoolPay: timeout'));

        $this->expectException(NetworkException::class);
        $this->expectExceptionMessage('timeout');
        $client->paymentMethods->all();
    }

    public function testLargeIntegersAreKeptAsStrings(): void
    {
        $client = $this->client();
        $this->transport->push(200, '{"amount":150000,"big":123456789012345678901234567890}');

        $result = $client->paymentMethods->all();
        $this->assertSame(150000, $result['amount']);
        $this->assertSame('123456789012345678901234567890', $result['big']);
    }
}
