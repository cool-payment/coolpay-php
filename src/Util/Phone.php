<?php

declare(strict_types=1);

namespace CoolPay\Util;

/**
 * Indonesian mobile numbers, as the API accepts them for `customer.phone`.
 */
final class Phone
{
    private function __construct()
    {
    }

    /**
     * An Indonesian mobile number in the `08...` form, or null when the input is not one.
     *
     * Accepts `08...`, `628...`, and `+628...` with spaces and dashes, followed by 8 to 11 more
     * digits (the API rule). Landline numbers, other countries, and anything else give null: leave
     * `customer.phone` out of the request in that case instead of sending it.
     *
     *     Phone::normalize('+62 812-3456-7890'); // "081234567890"
     *     Phone::normalize('021 555 1234');      // null
     */
    public static function normalize(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }
        $compact = (string) preg_replace('/[\s-]+/', '', $phone);
        if (preg_match('/^(?:\+62|62|0)(8\d{8,11})$/', $compact, $match) !== 1) {
            return null;
        }

        return '0' . $match[1];
    }
}
