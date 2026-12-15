<?php

declare(strict_types=1);

namespace CoolPay\Exception;

/**
 * HTTP 429: too many requests with this key, or too many sandbox actions per minute for this
 * business. Wait getRetryAfter() seconds before trying again.
 */
class RateLimitException extends ApiErrorException
{
    /**
     * Seconds to wait, from the `Retry-After` header (seconds or an HTTP date) or from
     * `details.retryAfter`; null when CoolPay did not say.
     */
    public function getRetryAfter(): ?int
    {
        $seconds = self::parseRetryAfter($this->responseHeaders['retry-after'] ?? null);
        if ($seconds !== null) {
            return $seconds;
        }

        $details = $this->getDetails();
        if (is_array($details) && isset($details['retryAfter']) && is_numeric($details['retryAfter'])) {
            return max(0, (int) ceil((float) $details['retryAfter']));
        }

        return null;
    }

    /**
     * Reads a Retry-After header value: delta seconds or an HTTP date. Null when absent or invalid.
     *
     * @internal
     */
    public static function parseRetryAfter(?string $value, ?int $now = null): ?int
    {
        if ($value === null) {
            return null;
        }
        $value = trim($value, " \t\n\r\0\x0B");
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d{1,9}$/', $value) === 1) {
            return (int) $value;
        }
        // HTTP date (IMF-fixdate), for example "Wed, 16 Dec 2026 01:02:03 GMT".
        $date = \DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \G\M\T', $value, new \DateTimeZone('UTC'));
        if ($date === false) {
            return null;
        }

        return max(0, $date->getTimestamp() - ($now ?? time()));
    }
}
