<?php

declare(strict_types=1);

namespace CoolPay\Util;

/**
 * Rupiah amounts. The API takes whole rupiah as integers.
 */
final class Money
{
    private function __construct()
    {
    }

    /**
     * Converts a machine number (int, float, or numeric string such as "15000" or "15000.50") to
     * whole rupiah, rounding half up: 15000.5 becomes 15001, 15000.49 becomes 15000.
     *
     * Pass the raw number from your platform, not a formatted price. Strings that look formatted are
     * refused instead of guessed: any comma ("15,000", "15000,50"), thousand groups with dots
     * ("15.000", "1.500.000"; in Indonesian notation "15.000" is fifteen thousand), and text such as
     * "Rp 15000".
     *
     * @param int|float|string $value
     *
     * @throws \InvalidArgumentException for a negative, non-numeric, formatted, non-finite, or too large value
     */
    public static function toRupiah($value): int
    {
        if (is_int($value)) {
            if ($value < 0) {
                throw new \InvalidArgumentException('A rupiah amount cannot be negative.');
            }

            return $value;
        }

        if (is_float($value)) {
            if (is_nan($value) || is_infinite($value)) {
                throw new \InvalidArgumentException('A rupiah amount must be a finite number.');
            }
            // Fixed decimals first, so 1.4999999999999998 (a float meant as 1.5) rounds like 1.5.
            $text = sprintf('%.6F', $value);
        } elseif (is_string($value)) {
            $text = trim($value, " \t\n\r\0\x0B");
            if (strpos($text, ',') !== false || preg_match('/^[+-]?\d{1,3}(\.\d{3})+$/', $text) === 1) {
                throw new \InvalidArgumentException(sprintf(
                    'The rupiah amount "%s" looks like a formatted number with thousand separators or a decimal comma; '
                    . 'pass the raw number, for example 15000 or "15000.50".',
                    substr($text, 0, 40)
                ));
            }
            if (preg_match('/^[+-]?(\d+(\.\d*)?|\.\d+)$/', $text) !== 1) {
                if (!is_numeric($text)) {
                    throw new \InvalidArgumentException('A rupiah amount must be numeric, for example "15000" or "15000.50".');
                }
                // Exponent notation such as "1.5e4".
                return self::toRupiah((float) $text);
            }
        } else {
            throw new \InvalidArgumentException('A rupiah amount must be an int, a float, or a numeric string.');
        }

        return self::roundDecimalString($text);
    }

    private static function roundDecimalString(string $text): int
    {
        $negative = false;
        if ($text[0] === '+' || $text[0] === '-') {
            $negative = $text[0] === '-';
            $text = substr($text, 1);
        }
        $dot = strpos($text, '.');
        $whole = $dot === false ? $text : substr($text, 0, $dot);
        $fraction = $dot === false ? '' : substr($text, $dot + 1);
        $whole = ltrim($whole, '0');
        if ($whole === '') {
            $whole = '0';
        }

        $isZero = $whole === '0' && trim($fraction, '0') === '';
        if ($negative && !$isZero) {
            throw new \InvalidArgumentException('A rupiah amount cannot be negative.');
        }

        $max = (string) PHP_INT_MAX;
        if (strlen($whole) > strlen($max) || (strlen($whole) === strlen($max) && strcmp($whole, $max) >= 0)) {
            throw new \InvalidArgumentException('The rupiah amount is too large.');
        }

        $result = (int) $whole;
        if ($fraction !== '' && $fraction[0] >= '5') {
            $result++;
        }

        return $result;
    }
}
