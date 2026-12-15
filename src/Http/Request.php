<?php

declare(strict_types=1);

namespace CoolPay\Http;

/**
 * One outgoing HTTP request, immutable. The `Authorization` header is hidden from var_dump() and
 * print_r() output.
 */
final class Request
{
    /** @var string */
    private $method;

    /** @var string */
    private $url;

    /** @var array<string, string> */
    private $headers;

    /** @var string|null */
    private $body;

    /** @var float */
    private $timeout;

    /** @var float */
    private $connectTimeout;

    /**
     * @param array<string, string> $headers header name => value
     */
    public function __construct(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        float $timeout,
        float $connectTimeout
    ) {
        $this->method = strtoupper($method);
        $this->url = $url;
        $this->headers = $headers;
        $this->body = $body;
        $this->timeout = $timeout;
        $this->connectTimeout = $connectTimeout;
    }

    /** The HTTP method in upper case, for example `POST`. */
    public function getMethod(): string
    {
        return $this->method;
    }

    /** The absolute URL, query string included. */
    public function getUrl(): string
    {
        return $this->url;
    }

    /**
     * Header name => value, names as sent (for example `Idempotency-Key`).
     *
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /** A header value by case-insensitive name, or null. */
    public function getHeader(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    /** The JSON body, or null for a request without a body. */
    public function getBody(): ?string
    {
        return $this->body;
    }

    /** Total time limit of the request in seconds. */
    public function getTimeout(): float
    {
        return $this->timeout;
    }

    /** Time limit for establishing the connection in seconds. */
    public function getConnectTimeout(): float
    {
        return $this->connectTimeout;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $headers = $this->headers;
        foreach ($headers as $name => $value) {
            if (strcasecmp($name, 'Authorization') === 0) {
                $headers[$name] = '[redacted]';
            }
        }

        return [
            'method' => $this->method,
            'url' => $this->url,
            'headers' => $headers,
            'body' => $this->body,
            'timeout' => $this->timeout,
            'connectTimeout' => $this->connectTimeout,
        ];
    }
}
