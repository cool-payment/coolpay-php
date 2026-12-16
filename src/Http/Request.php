<?php

declare(strict_types=1);

namespace CoolPay\Http;

use CoolPay\Internal\SecretStore;

/**
 * One outgoing HTTP request, immutable. The `Authorization` header value is not kept in the object: dumps of any
 * kind (var_dump(), print_r(), var_export(), Symfony VarDumper, serialize()) show `[redacted]` instead.
 */
final class Request
{
    private const REDACTED = '[redacted]';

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

    /** @var string handle of the Authorization value in SecretStore, '' without one */
    private $authorization = '';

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
        $this->body = $body;
        $this->timeout = $timeout;
        $this->connectTimeout = $connectTimeout;
        foreach ($headers as $name => $value) {
            if (strcasecmp((string) $name, 'Authorization') === 0 && $this->authorization === '') {
                $this->authorization = SecretStore::put((string) $value);
                $headers[$name] = self::REDACTED;
            }
        }
        $this->headers = $headers;
    }

    public function __destruct()
    {
        if ($this->authorization !== '') {
            SecretStore::release($this->authorization);
        }
    }

    /**
     * A copy gets its own entry in SecretStore, so destroying either one never takes the value from the other.
     */
    public function __clone()
    {
        $original = $this->authorization;
        // Cleared before put(): if storing fails, the half-made copy is destructed and must not release the original.
        $this->authorization = '';
        if ($original !== '') {
            $this->authorization = SecretStore::put(SecretStore::get($original));
        }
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
        $headers = $this->headers;
        if ($this->authorization !== '') {
            foreach ($headers as $name => $value) {
                if (strcasecmp((string) $name, 'Authorization') === 0) {
                    $headers[$name] = SecretStore::get($this->authorization);
                    break;
                }
            }
        }

        return $headers;
    }

    /** A header value by case-insensitive name, or null. */
    public function getHeader(string $name): ?string
    {
        foreach ($this->getHeaders() as $key => $value) {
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
        return [
            'method' => $this->method,
            'url' => $this->url,
            'headers' => $this->headers,
            'body' => $this->body,
            'timeout' => $this->timeout,
            'connectTimeout' => $this->connectTimeout,
        ];
    }

    /**
     * Serialized without the Authorization value (it shows as `[redacted]`).
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return [
            'method' => $this->method,
            'url' => $this->url,
            'headers' => $this->headers,
            'body' => $this->body,
            'timeout' => $this->timeout,
            'connectTimeout' => $this->connectTimeout,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $this->method = (string) ($data['method'] ?? 'GET');
        $this->url = (string) ($data['url'] ?? '');
        /** @var array<string, string> $headers */
        $headers = is_array($data['headers'] ?? null) ? $data['headers'] : [];
        $this->headers = $headers;
        $this->body = isset($data['body']) ? (string) $data['body'] : null;
        $this->timeout = (float) ($data['timeout'] ?? 30);
        $this->connectTimeout = (float) ($data['connectTimeout'] ?? 10);
        $this->authorization = '';
    }
}
