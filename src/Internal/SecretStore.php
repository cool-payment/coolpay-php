<?php

declare(strict_types=1);

namespace CoolPay\Internal;

/**
 * Holds secret values (the secret key, the Authorization header) outside the objects that use them.
 *
 * Debug tools read an object's properties directly: Symfony VarDumper (dd(), Telescope, Debugbar, Ray) casts the
 * object to an array and only adds __debugInfo() entries, and var_export() ignores __debugInfo() altogether. An object
 * therefore keeps only an opaque handle; the value lives in this static map until the last holder releases it.
 *
 * @internal not part of the public API; may change without notice.
 */
final class SecretStore
{
    /** @var array<string, array{0: string, 1: int}> handle => [value, holders] */
    private static $entries = [];

    private function __construct()
    {
    }

    /** Stores a value for one holder and returns its handle. */
    public static function put(
        // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPNativeAttributeFound -- a comment before PHP 8.0, hides the value from traces since 8.2.
        #[\SensitiveParameter]
        string $value
    ): string {
        do {
            $handle = bin2hex(random_bytes(12));
        } while (isset(self::$entries[$handle]));
        self::$entries[$handle] = [$value, 1];

        return $handle;
    }

    /** The value of a handle, or '' when it was released. */
    public static function get(string $handle): string
    {
        return self::$entries[$handle][0] ?? '';
    }

    /** One more holder of the handle (a clone). */
    public static function retain(string $handle): void
    {
        if (isset(self::$entries[$handle])) {
            self::$entries[$handle][1]++;
        }
    }

    /** One holder less; the value is dropped with the last one. */
    public static function release(string $handle): void
    {
        if (!isset(self::$entries[$handle])) {
            return;
        }
        if (--self::$entries[$handle][1] <= 0) {
            unset(self::$entries[$handle]);
        }
    }

    /** Number of stored values (for tests). */
    public static function count(): int
    {
        return count(self::$entries);
    }
}
