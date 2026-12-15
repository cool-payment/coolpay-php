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
     * A path parameter, percent-encoded with rawurlencode().
     */
    protected static function segment(string $value, string $name): string
    {
        if ($value === '') {
            throw new \InvalidArgumentException(sprintf('The %s must be a non-empty string.', $name));
        }

        return rawurlencode($value);
    }
}
