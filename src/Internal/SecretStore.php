<?php

declare(strict_types=1);

namespace CoolPay\Internal;

/**
 * Holds secret values (the secret key, the Authorization header) outside the objects that use them.
 *
 * Debug tools read an object's properties directly: Symfony VarDumper (dd(), Telescope, Debugbar, Ray) casts the
 * object to an array and only adds __debugInfo() entries, and var_export() ignores __debugInfo() altogether. An object
 * therefore keeps only an opaque handle; the value lives in this static map until its owner releases it. Every handle
 * has exactly one owner: a copy of an object stores the value again under its own handle, and an object that must not
 * be copied clears its handle before refusing, so destroying a copy never takes the value from the original.
 *
 * @internal not part of the public API; may change without notice.
 */
final class SecretStore
{
    /** @var array<string, string> handle => value */
    private static $entries = [];

    private function __construct()
    {
    }

    /** Stores a value and returns its new handle. */
    public static function put(
        // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPNativeAttributeFound -- a comment before PHP 8.0, hides the value from traces since 8.2.
        #[\SensitiveParameter]
        string $value
    ): string {
        do {
            $handle = bin2hex(random_bytes(12));
        } while (isset(self::$entries[$handle]));
        self::$entries[$handle] = $value;

        return $handle;
    }

    /** The value of a handle, or '' when it was released. */
    public static function get(string $handle): string
    {
        return self::$entries[$handle] ?? '';
    }

    /** Drops the value of a handle. Only the owner of the handle calls this, once (from its __destruct()). */
    public static function release(string $handle): void
    {
        unset(self::$entries[$handle]);
    }

    /** Number of stored values (for tests). */
    public static function count(): int
    {
        return count(self::$entries);
    }
}
