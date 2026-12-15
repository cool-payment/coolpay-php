<?php

declare(strict_types=1);

namespace CoolPay\Http;

/**
 * One HTTP response, immutable.
 */
final class Response
{
    /** @var int */
    private $statusCode;

    /** @var array<string, string> */
    private $headers = [];

    /** @var string */
    private $body;

    /**
     * @param array<string, string|string[]> $headers header name => value; names are stored in lower case
     *                                               and repeated headers are joined with ", "
     */
    public function __construct(int $statusCode, array $headers, string $body)
    {
        $this->statusCode = $statusCode;
        foreach ($headers as $name => $value) {
            $name = strtolower(trim((string) $name, " \t\n\r\0\x0B"));
            $value = is_array($value) ? implode(', ', $value) : (string) $value;
            $this->headers[$name] = isset($this->headers[$name])
                ? $this->headers[$name] . ', ' . $value
                : $value;
        }
        $this->body = $body;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * @return array<string, string> header names in lower case
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /** A header value by case-insensitive name, or null. */
    public function getHeader(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function getBody(): string
    {
        return $this->body;
    }
}
