<?php

declare(strict_types=1);

namespace CoolPay\Util;

/**
 * Builds the `items` of a checkout session from a platform's order lines.
 *
 * The API refuses a session (422 `amount_mismatch`) unless sum(qty x price) + shipping_fee equals
 * amount, and it has no line type for discounts, taxes, or fees. build() sends the real lines when
 * they add up, and one summary line otherwise.
 */
final class CheckoutItems
{
    public const MAX_ITEMS = 100;
    public const MAX_NAME_LENGTH = 120;
    public const MAX_QTY = 10000;
    public const MAX_PRICE = 100000000;
    public const MAX_IMAGE_URL_LENGTH = 2048;

    /** Invisible characters the API removes from item names. */
    private const INVISIBLE = '/[\x{00AD}\x{200B}\x{2060}\x{FEFF}]/u';

    /** Bidi direction controls the API refuses in item names. */
    private const BIDI_CONTROLS = '/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    private function __construct()
    {
    }

    /**
     * Returns items for `POST /v1/checkout/sessions` that always satisfy the API rule.
     *
     * Each line is `['name' => string, 'qty' => int, 'price' => int]` in whole rupiah, optionally with
     * `image_url` (kept only when it is a plain https URL of at most 2048 characters). Names are cleaned
     * (control and invisible characters removed, whitespace collapsed) and cut to 120 characters.
     *
     * When the lines do not add up to $amount - $shippingFee (coupons, taxes, fees, rounding), when a
     * price or quantity is not a whole number in range, when a name is empty, or when there are no lines
     * or more than 100, the result is exactly one line:
     * `['name' => $fallbackName, 'qty' => 1, 'price' => $amount - $shippingFee]`.
     *
     * @param array<mixed> $lines        order lines
     * @param int          $amount       the session `amount` in whole rupiah
     * @param int          $shippingFee  the session `shipping_fee` in whole rupiah (0 when none)
     * @param string       $fallbackName the summary line name, for example "Pesanan #123"
     *
     * @return list<array<string, int|string>>
     *
     * @throws \InvalidArgumentException when $amount or $shippingFee is negative, $shippingFee is larger
     *                                   than $amount, or $fallbackName is empty
     */
    public static function build(array $lines, int $amount, int $shippingFee, string $fallbackName): array
    {
        if ($amount < 0 || $shippingFee < 0) {
            throw new \InvalidArgumentException('The amount and the shipping fee cannot be negative.');
        }
        if ($shippingFee > $amount) {
            throw new \InvalidArgumentException('The shipping fee cannot be larger than the amount.');
        }
        $name = self::cleanName($fallbackName);
        if ($name === null) {
            throw new \InvalidArgumentException('The fallback item name cannot be empty.');
        }
        $fallback = [['name' => $name, 'qty' => 1, 'price' => $amount - $shippingFee]];

        $items = self::fromLines($lines);
        if ($items === null) {
            return $fallback;
        }
        $total = 0;
        foreach ($items as $item) {
            $total += $item['qty'] * $item['price'];
        }

        return $total + $shippingFee === $amount ? $items : $fallback;
    }

    /**
     * @param array<mixed> $lines
     *
     * @return list<array<string, int|string>>|null null when a line cannot be sent as is
     */
    private static function fromLines(array $lines): ?array
    {
        if ($lines === [] || count($lines) > self::MAX_ITEMS) {
            return null;
        }

        $items = [];
        foreach ($lines as $line) {
            if (!is_array($line) || !isset($line['name']) || !is_string($line['name'])) {
                return null;
            }
            $name = self::cleanName($line['name']);
            $qty = self::wholeNumber($line['qty'] ?? null);
            $price = self::wholeNumber($line['price'] ?? null);
            if ($name === null || $qty === null || $price === null) {
                return null;
            }
            if ($qty < 1 || $qty > self::MAX_QTY || $price > self::MAX_PRICE) {
                return null;
            }

            $item = ['name' => $name, 'qty' => $qty, 'price' => $price];
            $imageUrl = self::imageUrl($line['image_url'] ?? null);
            if ($imageUrl !== null) {
                $item['image_url'] = $imageUrl;
            }
            $items[] = $item;
        }

        return $items;
    }

    /**
     * A non-negative whole number from an int, an integral float, or a digit string ("15000",
     * "15000.00"); null otherwise.
     *
     * @param mixed $value
     */
    private static function wholeNumber($value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (is_float($value)) {
            if (is_finite($value) && $value >= 0 && $value <= self::MAX_PRICE * self::MAX_QTY && floor($value) === $value) {
                return (int) $value;
            }

            return null;
        }
        if (is_string($value) && preg_match('/^\s*(\d{1,15})(?:\.0*)?\s*$/', $value, $match) === 1) {
            return (int) $match[1];
        }

        return null;
    }

    /**
     * The name as the API will store it, cut to 120 UTF-16 code units (the API's length unit); null
     * when nothing is left.
     */
    private static function cleanName(string $name): ?string
    {
        if (preg_match('//u', $name) !== 1) {
            $name = self::latin1ToUtf8($name);
        }
        $name = (string) preg_replace([self::INVISIBLE, self::BIDI_CONTROLS], '', $name);
        $name = trim((string) preg_replace('/[\p{Cc}\p{Z}\s]+/u', ' ', $name), ' ');
        if ($name === '') {
            return null;
        }

        $characters = preg_split('//u', $name, -1, PREG_SPLIT_NO_EMPTY);
        if ($characters === false) {
            return null;
        }
        $result = '';
        $units = 0;
        foreach ($characters as $character) {
            // Characters outside the BMP (4 UTF-8 bytes, such as emoji) count as two UTF-16 units.
            $units += strlen($character) === 4 ? 2 : 1;
            if ($units > self::MAX_NAME_LENGTH) {
                break;
            }
            $result .= $character;
        }
        $result = rtrim($result, ' ');

        return $result === '' ? null : $result;
    }

    private static function latin1ToUtf8(string $text): string
    {
        $result = '';
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $byte = ord($text[$i]);
            $result .= $byte < 0x80 ? $text[$i] : chr(0xC0 | ($byte >> 6)) . chr(0x80 | ($byte & 0x3F));
        }

        return $result;
    }

    /**
     * @param mixed $value
     */
    private static function imageUrl($value): ?string
    {
        if (!is_string($value) || $value === '' || strlen($value) > self::MAX_IMAGE_URL_LENGTH) {
            return null;
        }
        if (filter_var($value, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $parts = parse_url($value);
        if (
            !is_array($parts)
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || ($parts['host'] ?? '') === ''
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            return null;
        }

        return $value;
    }
}
