<?php

declare(strict_types=1);

namespace CoolPay\Service;

use CoolPay\Client;

/**
 * Shared plumbing of the API services.
 */
abstract class AbstractService
{
    /** @var Client */
    protected $client;

    public function __construct(Client $client)
    {
        $this->client = $client;
    }

    /**
     * A path parameter, percent-encoded with rawurlencode(). Refuses values that could change which route is called:
     * empty, `.` or `..` (removed by URL normalisation, so `retrieve('.')` would read the list route), a slash or
     * backslash, control characters, and values over 200 characters.
     */
    protected static function segment(string $value, string $name): string
    {
        if ($value === '') {
            throw new \InvalidArgumentException(sprintf('The %s must be a non-empty string.', $name));
        }
        if (
            $value === '.'
            || $value === '..'
            || strlen($value) > 200
            || preg_match('#[/\\\\\x00-\x1F\x7F]#', $value) === 1
        ) {
            throw new \InvalidArgumentException(sprintf(
                'The %s is not a valid CoolPay identifier: no "/", "\\", control characters, "." or "..", at most 200 characters.',
                $name
            ));
        }

        return rawurlencode($value);
    }
}
