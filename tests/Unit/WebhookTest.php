<?php

declare(strict_types=1);

namespace CoolPay\Tests\Unit;

use CoolPay\Exception\CoolPayException;
use CoolPay\Exception\SignatureVerificationException;
use CoolPay\Exception\UnexpectedValueException;
use CoolPay\Webhook;
use PHPUnit\Framework\TestCase;

final class WebhookTest extends TestCase
{
    private const SECRET = 'cp_test_whsec_dGVzdC1jYWxsYmFjay1zZWNyZXQtZm9yLXVuaXQtdGVzdHM';

    private const BODY = '{"event":"payment.succeeded","reference":"TEST-0007","merchant_code":"MRC-7606899",'
        . '"merchant_ref":"WC-123","amount":50000,"fee":4000,"total_paid":50000,"method":"VA_BCA","status":"PAID",'
        . '"paid_at":"2026-12-16T01:02:03.000Z","sandbox":true}';

    private static function sign(string $body, string $secret = self::SECRET): string
    {
        return 'sha256=' . hash_hmac('sha256', $body, $secret);
    }

    public function testValidSignature(): void
    {
        $this->assertTrue(Webhook::verifySignature(self::BODY, self::sign(self::BODY), self::SECRET));
    }

    public function testComputeSignatureMatchesTheHeaderFormat(): void
    {
        $signature = Webhook::computeSignature(self::BODY, self::SECRET);
        $this->assertMatchesRegularExpression('/^sha256=[0-9a-f]{64}$/', $signature);
        $this->assertSame(self::sign(self::BODY), $signature);
    }

    public function testNodeVectorFromSignCallback(): void
    {
        $vector = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/node-signature.json'), true);
        $this->assertIsArray($vector);

        $this->assertTrue(Webhook::verifySignature($vector['body'], $vector['signature'], $vector['secret']));
        $this->assertSame($vector['signature'], Webhook::computeSignature($vector['body'], $vector['secret']));

        $event = Webhook::constructEvent($vector['body'], $vector['signature'], $vector['secret']);
        $this->assertSame('Pesanan #123 – Bu Dewi ☕', $event['merchant_ref']);
        $this->assertSame(Webhook::EVENT_PAYMENT_SUCCEEDED, $event['event']);
    }

    public function testTamperedBodyFails(): void
    {
        $tampered = str_replace('"amount":50000', '"amount":5000000', self::BODY);
        $this->assertFalse(Webhook::verifySignature($tampered, self::sign(self::BODY), self::SECRET));
    }

    public function testReEncodedBodyFails(): void
    {
        // Verifying json_encode(json_decode($raw)) instead of the raw body breaks on whitespace changes.
        $pretty = (string) json_encode(json_decode(self::BODY, true), JSON_PRETTY_PRINT);
        $this->assertFalse(Webhook::verifySignature($pretty, self::sign(self::BODY), self::SECRET));
    }

    public function testWrongSecretFails(): void
    {
        $this->assertFalse(Webhook::verifySignature(self::BODY, self::sign(self::BODY, 'cp_test_whsec_other'), self::SECRET));
        $this->assertFalse(Webhook::verifySignature(self::BODY, self::sign(self::BODY), 'cp_test_whsec_other'));
    }

    public function testEmptySecretFailsEvenWithAMatchingSignature(): void
    {
        $this->assertFalse(Webhook::verifySignature(self::BODY, self::sign(self::BODY, ''), ''));
    }

    /**
     * @return array<string, array{string|null}>
     */
    public function badHeaders(): array
    {
        $hex = hash_hmac('sha256', self::BODY, self::SECRET);

        return [
            'missing' => [null],
            'empty' => [''],
            'blank' => ['   '],
            'no prefix' => [$hex],
            'other algorithm' => ['sha1=' . $hex],
            'upper case prefix' => ['SHA256=' . $hex],
            'short' => ['sha256=' . substr($hex, 0, 63)],
            'long' => ['sha256=' . $hex . '0'],
            'non hex' => ['sha256=' . str_repeat('z', 64)],
            'two signatures' => ['sha256=' . $hex . ',sha256=' . $hex],
            'forged zeros' => ['sha256=' . str_repeat('0', 64)],
        ];
    }

    /**
     * @dataProvider badHeaders
     */
    public function testMissingOrMalformedHeaderFails(?string $header): void
    {
        $this->assertFalse(Webhook::verifySignature(self::BODY, $header, self::SECRET));

        $this->expectException(SignatureVerificationException::class);
        Webhook::constructEvent(self::BODY, $header, self::SECRET);
    }

    public function testSurroundingWhitespaceAndUpperCaseHexAreAccepted(): void
    {
        $this->assertTrue(Webhook::verifySignature(self::BODY, '  ' . self::sign(self::BODY) . "\r\n", self::SECRET));
        $upper = 'sha256=' . strtoupper(hash_hmac('sha256', self::BODY, self::SECRET));
        $this->assertTrue(Webhook::verifySignature(self::BODY, $upper, self::SECRET));
    }

    public function testConstructEventReturnsTheDecodedBody(): void
    {
        $event = Webhook::constructEvent(self::BODY, self::sign(self::BODY), self::SECRET);

        $this->assertSame(Webhook::EVENT_PAYMENT_SUCCEEDED, $event['event']);
        $this->assertSame('TEST-0007', $event['reference']);
        $this->assertSame(Webhook::STATUS_PAID, $event['status']);
        $this->assertSame('WC-123', $event['merchant_ref']);
        $this->assertSame(50000, $event['amount']);
        $this->assertTrue($event['sandbox']);
    }

    public function testConstructEventWithTamperedBodyThrows(): void
    {
        $this->expectException(SignatureVerificationException::class);
        $this->expectExceptionMessage('does not match');
        Webhook::constructEvent(str_replace('PAID', 'FAILED', self::BODY), self::sign(self::BODY), self::SECRET);
    }

    public function testConstructEventWithoutSecretThrows(): void
    {
        $this->expectException(SignatureVerificationException::class);
        $this->expectExceptionMessage('No callback secret');
        Webhook::constructEvent(self::BODY, self::sign(self::BODY, ''), '');
    }

    public function testSignatureExceptionIsACoolPayException(): void
    {
        try {
            Webhook::constructEvent(self::BODY, null, self::SECRET);
            $this->fail('Expected SignatureVerificationException');
        } catch (SignatureVerificationException $e) {
            $this->assertInstanceOf(CoolPayException::class, $e);
            $this->assertStringNotContainsString(self::SECRET, $e->getMessage());
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public function signedButInvalidBodies(): array
    {
        return [
            'not json' => ['payment ok'],
            'json list' => ['["payment.succeeded"]'],
            'json string' => ['"payment.succeeded"'],
            'empty object' => ['{}'],
            'no event' => ['{"reference":"TEST-1","status":"PAID"}'],
            'no reference' => ['{"event":"payment.succeeded","status":"PAID"}'],
            'no status' => ['{"event":"payment.succeeded","reference":"TEST-1"}'],
            'numeric status' => ['{"event":"payment.succeeded","reference":"TEST-1","status":1}'],
            'empty reference' => ['{"event":"payment.succeeded","reference":"","status":"PAID"}'],
        ];
    }

    /**
     * @dataProvider signedButInvalidBodies
     */
    public function testSignedBodyThatIsNotACallbackThrowsUnexpectedValue(string $body): void
    {
        $this->expectException(UnexpectedValueException::class);
        Webhook::constructEvent($body, self::sign($body), self::SECRET);
    }

    public function testEventAndStatusConstants(): void
    {
        $this->assertSame('payment.succeeded', Webhook::EVENT_PAYMENT_SUCCEEDED);
        $this->assertSame('payment.failed', Webhook::EVENT_PAYMENT_FAILED);
        $this->assertSame('payment.expired', Webhook::EVENT_PAYMENT_EXPIRED);
        $this->assertSame('PAID', Webhook::STATUS_PAID);
        $this->assertSame('FAILED', Webhook::STATUS_FAILED);
        $this->assertSame('EXPIRED', Webhook::STATUS_EXPIRED);
        $this->assertSame('X-CoolPay-Signature', Webhook::SIGNATURE_HEADER);
        $this->assertSame('X-CoolPay-Event', Webhook::EVENT_HEADER);
    }
}
