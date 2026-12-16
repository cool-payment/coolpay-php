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

    private const LIVE_SECRET = 'cp_live_whsec_bGl2ZS1jYWxsYmFjay1zZWNyZXQtZm9yLXVuaXQtdGVzdHM';

    public function testConstructEventAcceptsAListOfSecrets(): void
    {
        $sandboxSigned = Webhook::constructEvent(self::BODY, self::sign(self::BODY), [self::SECRET, self::LIVE_SECRET]);
        $liveSigned = Webhook::constructEvent(self::BODY, self::sign(self::BODY, self::LIVE_SECRET), [self::SECRET, self::LIVE_SECRET]);

        $this->assertSame('TEST-0007', $sandboxSigned['reference']);
        $this->assertSame('TEST-0007', $liveSigned['reference']);
    }

    public function testEmptySecretsInTheListAreSkipped(): void
    {
        $event = Webhook::constructEvent(self::BODY, self::sign(self::BODY), ['', self::SECRET]);
        $this->assertSame('TEST-0007', $event['reference']);

        $this->expectException(SignatureVerificationException::class);
        $this->expectExceptionMessage('No callback secret');
        Webhook::constructEvent(self::BODY, self::sign(self::BODY, ''), ['', '']);
    }

    public function testAListWithoutTheSigningSecretIsRefused(): void
    {
        try {
            Webhook::constructEvent(self::BODY, self::sign(self::BODY, 'cp_test_whsec_someone_else'), [self::SECRET, self::LIVE_SECRET]);
            $this->fail('Expected SignatureVerificationException');
        } catch (SignatureVerificationException $e) {
            $this->assertStringContainsString('any of the 2 callback secrets', $e->getMessage());
            $this->assertStringNotContainsString(self::SECRET, $e->getMessage());
            $this->assertStringNotContainsString(self::LIVE_SECRET, $e->getMessage());
        }
    }

    /**
     * @return array<string, array{mixed}>
     */
    public function invalidSecretArguments(): array
    {
        return [
            'integer' => [123],
            'null' => [null],
            'list with a non-string' => [[self::SECRET, 42]],
        ];
    }

    /**
     * @dataProvider invalidSecretArguments
     *
     * @param mixed $secrets
     */
    public function testInvalidSecretArgumentIsRefused($secrets): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Webhook::constructEvent(self::BODY, self::sign(self::BODY), $secrets);
    }

    public function testVerifyTellsTheModeOfTheSecretThatSigned(): void
    {
        $secrets = [self::SECRET, self::LIVE_SECRET];

        $this->assertSame('sandbox', Webhook::verify(self::BODY, self::sign(self::BODY), $secrets));
        $this->assertSame('live', Webhook::verify(self::BODY, self::sign(self::BODY, self::LIVE_SECRET), $secrets));
        $this->assertSame('live', Webhook::verify(self::BODY, self::sign(self::BODY, self::LIVE_SECRET), ['', self::LIVE_SECRET]));
        $this->assertNull(Webhook::verify(self::BODY, self::sign(self::BODY, 'cp_live_whsec_other'), $secrets));
        $this->assertNull(Webhook::verify(self::BODY, null, $secrets));
        $this->assertNull(Webhook::verify(self::BODY, 'sha256=' . str_repeat('0', 64), $secrets));
        $this->assertNull(Webhook::verify(self::BODY, self::sign(self::BODY), []));
        $this->assertNull(Webhook::verify(str_replace('50000', '5000', self::BODY), self::sign(self::BODY), $secrets));
    }

    public function testVerifyRefusesASecretWhoseModeIsUnknown(): void
    {
        try {
            Webhook::verify(self::BODY, self::sign(self::BODY, 'whsec_plain'), [self::SECRET, 'whsec_plain']);
            $this->fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('cp_test_whsec_', $e->getMessage());
            $this->assertStringNotContainsString('whsec_plain', $e->getMessage());
        }
    }

    public function testSecretMode(): void
    {
        $this->assertSame('sandbox', Webhook::secretMode(self::SECRET));
        $this->assertSame('live', Webhook::secretMode(' ' . self::LIVE_SECRET . "\n"));
        $this->assertNull(Webhook::secretMode('cp_test_whsec_'));
        $this->assertNull(Webhook::secretMode('cp_test_sk_abc'));
        $this->assertNull(Webhook::secretMode(''));
    }

    public function testEventMode(): void
    {
        $this->assertSame('sandbox', Webhook::eventMode(['sandbox' => true]));
        $this->assertSame('live', Webhook::eventMode(['sandbox' => false]));
        $this->assertNull(Webhook::eventMode([]));
        $this->assertNull(Webhook::eventMode(['sandbox' => 'true']));
        $this->assertNull(Webhook::eventMode(['sandbox' => 1]));
    }

    public function testTheDocumentedModeCheckIgnoresTheInactiveModeAndADisagreeingFlag(): void
    {
        $secrets = [self::SECRET, self::LIVE_SECRET];
        $apply = static function (string $body, string $signature, string $activeMode) use ($secrets): bool {
            $event = Webhook::constructEvent($body, $signature, $secrets);
            $mode = Webhook::verify($body, $signature, $secrets);

            return $mode === $activeMode && Webhook::eventMode($event) === $mode;
        };
        $liveBody = str_replace('"sandbox":true', '"sandbox":false', self::BODY);

        $this->assertTrue($apply(self::BODY, self::sign(self::BODY), 'sandbox'));
        $this->assertTrue($apply($liveBody, self::sign($liveBody, self::LIVE_SECRET), 'live'));
        // A sandbox callback while the shop runs live (and the other way round): verified, but ignored.
        $this->assertFalse($apply(self::BODY, self::sign(self::BODY), 'live'));
        $this->assertFalse($apply($liveBody, self::sign($liveBody, self::LIVE_SECRET), 'sandbox'));
        // Signed with the live secret but flagged sandbox: ignored.
        $this->assertFalse($apply(self::BODY, self::sign(self::BODY, self::LIVE_SECRET), 'live'));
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

    /**
     * @return array<string, array{string}>
     */
    public static function surroundingWhitespace(): array
    {
        return ['trailing LF' => ["\n"], 'trailing CRLF' => ["\r\n"], 'spaces and tab' => [" \t"]];
    }

    /**
     * @dataProvider surroundingWhitespace
     */
    public function testWhitespaceAroundTheSecretIsIgnoredEverywhere(string $space): void
    {
        $pasted = $space === " \t" ? $space . self::SECRET . $space : self::SECRET . $space;
        $signature = self::sign(self::BODY);

        // A secret read from an env file with its line break used to pass the mode check and then fail
        // every callback with 401, holding the callback queue.
        $this->assertSame($signature, Webhook::computeSignature(self::BODY, $pasted));
        $this->assertTrue(Webhook::verifySignature(self::BODY, $signature, $pasted));
        $this->assertSame('TEST-0007', Webhook::constructEvent(self::BODY, $signature, $pasted)['reference']);
        $this->assertSame('TEST-0007', Webhook::constructEvent(self::BODY, $signature, ['', $pasted])['reference']);
        $this->assertSame('sandbox', Webhook::verify(self::BODY, $signature, [$pasted]));
        $this->assertSame('sandbox', Webhook::secretMode($pasted));
        $this->assertSame(self::SECRET, Webhook::normalizeSecret($pasted));
    }

    public function testABlankSecretCountsAsNone(): void
    {
        $this->assertSame('', Webhook::normalizeSecret(" \r\n"));
        $this->assertFalse(Webhook::verifySignature(self::BODY, self::sign(self::BODY), "\n"));

        $this->expectException(SignatureVerificationException::class);
        $this->expectExceptionMessage('No callback secret configured');
        Webhook::constructEvent(self::BODY, self::sign(self::BODY), [" \n", "\r\n"]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function brokenSecrets(): array
    {
        return [
            'space inside' => ['cp_test_whsec_dGVzdC1j YWxsYmFjaw'],
            'line break inside' => ["cp_test_whsec_dGVzdC1j\nYWxsYmFjaw"],
            'tab inside' => ["cp_test_whsec_dGVzdC1j\tYWxsYmFjaw"],
        ];
    }

    /**
     * @dataProvider brokenSecrets
     */
    public function testWhitespaceInsideTheSecretIsAConfigurationError(string $secret): void
    {
        $this->assertNull(Webhook::secretMode($secret));
        foreach ([
            static fn () => Webhook::verifySignature(self::BODY, self::sign(self::BODY), $secret),
            static fn () => Webhook::computeSignature(self::BODY, $secret),
            static fn () => Webhook::constructEvent(self::BODY, self::sign(self::BODY), [self::SECRET, $secret]),
            static fn () => Webhook::verify(self::BODY, self::sign(self::BODY), [self::SECRET, $secret]),
        ] as $call) {
            try {
                $call();
                $this->fail('A secret with whitespace inside must be refused.');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('whitespace or a line break inside', $e->getMessage());
                $this->assertStringNotContainsString('YWxsYmFjaw', $e->getMessage());
            }
        }
    }
}
