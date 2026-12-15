<?php

declare(strict_types=1);

namespace CoolPay;

use CoolPay\Exception\SignatureVerificationException;
use CoolPay\Exception\UnexpectedValueException;

/**
 * Verifies the payment callbacks CoolPay sends to your callback URL.
 *
 * CoolPay POSTs a JSON body with the header `X-CoolPay-Signature: sha256=<hex>`, the HMAC-SHA256
 * of the raw body with your callback secret (`cp_test_whsec_...` or `cp_live_whsec_...`). Verify
 * the RAW body exactly as received (file_get_contents('php://input')), never a re-encoded array.
 *
 *     try {
 *         $event = \CoolPay\Webhook::constructEvent(
 *             file_get_contents('php://input'),
 *             $_SERVER['HTTP_X_COOLPAY_SIGNATURE'] ?? null,
 *             $callbackSecret
 *         );
 *     } catch (\CoolPay\Exception\SignatureVerificationException $e) {
 *         http_response_code(401);
 *         exit;
 *     }
 */
final class Webhook
{
    /** Header that carries the signature. */
    public const SIGNATURE_HEADER = 'X-CoolPay-Signature';

    /** Header that carries the event name (the same value as `event` in the body). */
    public const EVENT_HEADER = 'X-CoolPay-Event';

    /** The bill was paid (`status` PAID). */
    public const EVENT_PAYMENT_SUCCEEDED = 'payment.succeeded';

    /** The payment failed (`status` FAILED). */
    public const EVENT_PAYMENT_FAILED = 'payment.failed';

    /** The bill expired unpaid (`status` EXPIRED). */
    public const EVENT_PAYMENT_EXPIRED = 'payment.expired';

    public const STATUS_PAID = 'PAID';
    public const STATUS_FAILED = 'FAILED';
    public const STATUS_EXPIRED = 'EXPIRED';

    private const SIGNATURE_PATTERN = '/^sha256=([0-9a-fA-F]{64})$/';

    private function __construct()
    {
    }

    /**
     * The signature header value CoolPay sends for a body: `sha256=<lowercase hex>`. Useful to
     * build signed callbacks in your own tests.
     */
    public static function computeSignature(
        string $rawBody,
        // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPNativeAttributeFound -- a comment before PHP 8.0, hides the value from traces since 8.2.
        #[\SensitiveParameter]
        string $callbackSecret
    ): string {
        return 'sha256=' . hash_hmac('sha256', $rawBody, $callbackSecret);
    }

    /**
     * Whether $signatureHeader is the valid signature of $rawBody (constant-time comparison).
     * False for a missing, empty, or malformed header and for an empty secret.
     */
    public static function verifySignature(
        string $rawBody,
        ?string $signatureHeader,
        // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPNativeAttributeFound -- a comment before PHP 8.0, hides the value from traces since 8.2.
        #[\SensitiveParameter]
        string $callbackSecret
    ): bool {
        if ($callbackSecret === '' || $signatureHeader === null) {
            return false;
        }
        if (preg_match(self::SIGNATURE_PATTERN, trim($signatureHeader, " \t\n\r\0\x0B"), $match) !== 1) {
            return false;
        }

        return hash_equals(self::computeSignature($rawBody, $callbackSecret), 'sha256=' . strtolower($match[1]));
    }

    /**
     * Verifies the signature, then decodes the body. The result always has string `event`,
     * `reference`, and `status`; other fields (`merchant_ref`, `amount`, `fee`, `total_paid`,
     * `method`, `paid_at`, `sandbox`, ...) are passed through as sent.
     *
     * @return array<string, mixed>
     *
     * @throws SignatureVerificationException when the signature is missing, malformed, or wrong (answer 401)
     * @throws UnexpectedValueException       when the verified body is not a callback object
     */
    public static function constructEvent(
        string $rawBody,
        ?string $signatureHeader,
        // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPNativeAttributeFound -- a comment before PHP 8.0, hides the value from traces since 8.2.
        #[\SensitiveParameter]
        string $callbackSecret
    ): array {
        if ($callbackSecret === '') {
            throw new SignatureVerificationException('No callback secret configured: cannot verify the CoolPay callback.');
        }
        if ($signatureHeader === null || trim($signatureHeader, " \t\n\r\0\x0B") === '') {
            throw new SignatureVerificationException('The ' . self::SIGNATURE_HEADER . ' header is missing.');
        }
        if (preg_match(self::SIGNATURE_PATTERN, trim($signatureHeader, " \t\n\r\0\x0B")) !== 1) {
            throw new SignatureVerificationException('The ' . self::SIGNATURE_HEADER . ' header is malformed: expected sha256=<64 hex characters>.');
        }
        if (!self::verifySignature($rawBody, $signatureHeader, $callbackSecret)) {
            throw new SignatureVerificationException('The ' . self::SIGNATURE_HEADER . ' header does not match the body and callback secret.');
        }

        $event = json_decode($rawBody, true, 64, JSON_BIGINT_AS_STRING);
        if (!is_array($event) || $event === [] || array_keys($event) === range(0, count($event) - 1)) {
            throw new UnexpectedValueException('The CoolPay callback body is not a JSON object.');
        }
        foreach (['event', 'reference', 'status'] as $field) {
            if (!isset($event[$field]) || !is_string($event[$field]) || $event[$field] === '') {
                throw new UnexpectedValueException(sprintf('The CoolPay callback body has no "%s".', $field));
            }
        }

        /** @var array<string, mixed> $event */
        return $event;
    }
}
