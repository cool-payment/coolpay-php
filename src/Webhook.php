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
 * Sandbox and live callbacks of one merchant go to the SAME callback URL through one ordered queue,
 * and a refused callback is retried for about an hour while it holds every later one. So pass the
 * callback secrets of both modes when you have them, and ignore (answer 200) a verified callback of
 * the mode you are not using:
 *
 *     $secrets = [$sandboxCallbackSecret, $liveCallbackSecret];   // empty strings are skipped
 *     try {
 *         $event = \CoolPay\Webhook::constructEvent($rawBody, $signature, $secrets);
 *     } catch (\CoolPay\Exception\SignatureVerificationException $e) {
 *         http_response_code(401);   // no secret verifies
 *         exit;
 *     }
 *     $mode = \CoolPay\Webhook::verify($rawBody, $signature, $secrets);   // "sandbox" or "live"
 *     if ($mode !== $activeMode || \CoolPay\Webhook::eventMode($event) !== $mode) {
 *         http_response_code(200);   // log it; never touch an order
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

    private const SECRET_MODES = [
        'cp_test_whsec_' => Client::MODE_SANDBOX,
        'cp_live_whsec_' => Client::MODE_LIVE,
    ];

    private function __construct()
    {
    }

    /**
     * The signature header value CoolPay sends for a body: `sha256=<lowercase hex>`. Useful to
     * build signed callbacks in your own tests.
     *
     * Every method of this class takes the secret as normalizeSecret() returns it, so whitespace
     * around a pasted secret (a trailing newline from an env file) never changes the result.
     *
     * @throws \InvalidArgumentException when the secret has whitespace inside (see normalizeSecret())
     */
    public static function computeSignature(
        string $rawBody,
        // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPNativeAttributeFound -- a comment before PHP 8.0, hides the value from traces since 8.2.
        #[\SensitiveParameter]
        string $callbackSecret
    ): string {
        return 'sha256=' . hash_hmac('sha256', $rawBody, self::normalizeSecret($callbackSecret));
    }

    /**
     * The callback secret without surrounding whitespace ('' for an empty or blank one). This is the
     * one place that cleans a secret; computeSignature(), verifySignature(), verify(), secretMode(),
     * and constructEvent() all use it.
     *
     * @throws \InvalidArgumentException when whitespace or a control character remains inside the
     *                                   secret: it was copied wrongly, and no callback could verify
     */
    public static function normalizeSecret(
        // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPNativeAttributeFound -- a comment before PHP 8.0, hides the value from traces since 8.2.
        #[\SensitiveParameter]
        string $callbackSecret
    ): string {
        $secret = trim($callbackSecret, " \t\n\r\0\x0B");
        if (preg_match('/[\s\x00-\x1F\x7F]/', $secret) === 1) {
            throw new \InvalidArgumentException('The CoolPay callback secret contains whitespace or a line break inside; copy it again from the CoolPay Dashboard.');
        }

        return $secret;
    }

    /**
     * Whether $signatureHeader is the valid signature of $rawBody (constant-time comparison).
     * False for a missing, empty, or malformed header and for an empty secret. Whitespace around the
     * secret is ignored.
     *
     * @throws \InvalidArgumentException when the secret has whitespace inside (a configuration error)
     */
    public static function verifySignature(
        string $rawBody,
        ?string $signatureHeader,
        // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPNativeAttributeFound -- a comment before PHP 8.0, hides the value from traces since 8.2.
        #[\SensitiveParameter]
        string $callbackSecret
    ): bool {
        $callbackSecret = self::normalizeSecret($callbackSecret);
        if ($callbackSecret === '' || $signatureHeader === null) {
            return false;
        }
        if (preg_match(self::SIGNATURE_PATTERN, trim($signatureHeader, " \t\n\r\0\x0B"), $match) !== 1) {
            return false;
        }

        return hash_equals(self::computeSignature($rawBody, $callbackSecret), 'sha256=' . strtolower($match[1]));
    }

    /**
     * The mode of the callback secret that signed this body: `sandbox` (`cp_test_whsec_`) or `live`
     * (`cp_live_whsec_`), or null when none of them verifies. Each secret is checked in constant time
     * and all of them are always checked. Empty strings in the list are skipped, so you can pass both
     * configured secrets as they are.
     *
     * @param list<string> $callbackSecrets
     *
     * @throws \InvalidArgumentException when a secret does not start with cp_test_whsec_ or cp_live_whsec_
     *                                   (its mode cannot be told), or has whitespace inside
     */
    public static function verify(
        string $rawBody,
        ?string $signatureHeader,
        // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPNativeAttributeFound -- a comment before PHP 8.0, hides the value from traces since 8.2.
        #[\SensitiveParameter]
        array $callbackSecrets
    ): ?string {
        $secrets = self::secretList($callbackSecrets);
        $modes = [];
        foreach ($secrets as $secret) {
            $mode = self::secretMode($secret);
            if ($mode === null) {
                throw new \InvalidArgumentException('A CoolPay callback secret starts with cp_test_whsec_ (sandbox) or cp_live_whsec_ (live); one of the configured secrets does not.');
            }
            $modes[] = $mode;
        }
        $index = self::matchingSecret($rawBody, $signatureHeader, $secrets);

        return $index === null ? null : $modes[$index];
    }

    /**
     * `sandbox` for a `cp_test_whsec_` callback secret, `live` for `cp_live_whsec_`, otherwise null
     * (also for a secret with whitespace inside, which cannot verify anything). Whitespace around the
     * secret is ignored, as everywhere in this class.
     */
    public static function secretMode(
        // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPNativeAttributeFound -- a comment before PHP 8.0, hides the value from traces since 8.2.
        #[\SensitiveParameter]
        string $callbackSecret
    ): ?string {
        try {
            $callbackSecret = self::normalizeSecret($callbackSecret);
        } catch (\InvalidArgumentException $e) {
            return null;
        }
        foreach (self::SECRET_MODES as $prefix => $mode) {
            if (strpos($callbackSecret, $prefix) === 0 && strlen($callbackSecret) > strlen($prefix)) {
                return $mode;
            }
        }

        return null;
    }

    /**
     * The mode a decoded callback says it belongs to: `sandbox` when its `sandbox` field is true,
     * `live` when it is false, null when the field is missing or not a boolean. Compare it with the
     * mode from verify(): a callback whose flag disagrees with the secret that signed it is ignored.
     *
     * @param array<string, mixed> $event
     */
    public static function eventMode(array $event): ?string
    {
        $flag = $event['sandbox'] ?? null;
        if ($flag === true) {
            return Client::MODE_SANDBOX;
        }

        return $flag === false ? Client::MODE_LIVE : null;
    }

    /**
     * Verifies the signature, then decodes the body. The result always has string `event`,
     * `reference`, and `status`; other fields (`merchant_ref`, `amount`, `fee`, `total_paid`,
     * `method`, `paid_at`, `sandbox`, ...) are passed through as sent.
     *
     * $callbackSecrets is one secret or a list (for example the sandbox and the live secret); the body
     * is accepted when any of them verifies. Empty or blank strings in a list are skipped, and whitespace
     * around a secret is ignored. Use verify() to learn which mode signed it.
     *
     * @param string|list<string> $callbackSecrets
     *
     * @return array<string, mixed>
     *
     * @throws SignatureVerificationException when the signature is missing, malformed, or wrong (answer 401)
     * @throws UnexpectedValueException       when the verified body is not a callback object
     * @throws \InvalidArgumentException      when a secret has whitespace inside (a configuration error)
     */
    public static function constructEvent(
        string $rawBody,
        ?string $signatureHeader,
        // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPNativeAttributeFound -- a comment before PHP 8.0, hides the value from traces since 8.2.
        #[\SensitiveParameter]
        $callbackSecrets
    ): array {
        $secrets = self::secretList($callbackSecrets);
        if ($secrets === []) {
            throw new SignatureVerificationException('No callback secret configured: cannot verify the CoolPay callback.');
        }
        if ($signatureHeader === null || trim($signatureHeader, " \t\n\r\0\x0B") === '') {
            throw new SignatureVerificationException('The ' . self::SIGNATURE_HEADER . ' header is missing.');
        }
        if (preg_match(self::SIGNATURE_PATTERN, trim($signatureHeader, " \t\n\r\0\x0B")) !== 1) {
            throw new SignatureVerificationException('The ' . self::SIGNATURE_HEADER . ' header is malformed: expected sha256=<64 hex characters>.');
        }
        if (self::matchingSecret($rawBody, $signatureHeader, $secrets) === null) {
            throw new SignatureVerificationException(
                'The ' . self::SIGNATURE_HEADER . ' header does not match the body and '
                . (count($secrets) === 1 ? 'callback secret.' : 'any of the ' . count($secrets) . ' callback secrets.')
            );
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

    /**
     * @param mixed $callbackSecrets
     *
     * @return list<string>
     */
    private static function secretList(
        // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPNativeAttributeFound -- a comment before PHP 8.0, hides the value from traces since 8.2.
        #[\SensitiveParameter]
        $callbackSecrets
    ): array {
        if (is_string($callbackSecrets)) {
            $callbackSecrets = [$callbackSecrets];
        }
        if (!is_array($callbackSecrets)) {
            throw new \InvalidArgumentException('The callback secret must be a string or a list of strings.');
        }
        $secrets = [];
        foreach ($callbackSecrets as $secret) {
            if (!is_string($secret)) {
                throw new \InvalidArgumentException('The callback secret must be a string or a list of strings.');
            }
            $secret = self::normalizeSecret($secret);
            if ($secret !== '') {
                $secrets[] = $secret;
            }
        }

        return $secrets;
    }

    /**
     * Index of the secret that verifies the body, or null. Every secret is checked (constant time
     * each), also after a match, so the time taken does not tell which one matched.
     *
     * @param list<string> $secrets
     */
    private static function matchingSecret(
        string $rawBody,
        ?string $signatureHeader,
        // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPNativeAttributeFound -- a comment before PHP 8.0, hides the value from traces since 8.2.
        #[\SensitiveParameter]
        array $secrets
    ): ?int {
        $match = null;
        foreach ($secrets as $index => $secret) {
            if (self::verifySignature($rawBody, $signatureHeader, $secret) && $match === null) {
                $match = $index;
            }
        }

        return $match;
    }
}
