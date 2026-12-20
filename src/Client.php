<?php

declare(strict_types=1);

namespace CoolPay;

use CoolPay\Exception\ApiErrorException;
use CoolPay\Exception\NetworkException;
use CoolPay\Exception\RateLimitException;
use CoolPay\Exception\UnexpectedValueException;
use CoolPay\Http\CurlTransport;
use CoolPay\Http\Request;
use CoolPay\Http\Response;
use CoolPay\Http\StreamTransport;
use CoolPay\Http\TransportInterface;
use CoolPay\Internal\SecretStore;
use CoolPay\Service\CheckoutSessionService;
use CoolPay\Service\PaymentLinkService;
use CoolPay\Service\PaymentMethodService;
use CoolPay\Service\TransactionService;

/**
 * Client of the CoolPay Merchant API.
 *
 *     $coolpay = new \CoolPay\Client(getenv('COOLPAY_SECRET_KEY'));
 *     $session = $coolpay->checkoutSessions->create([...], ['idempotency_key' => 'order-123-150000-1']);
 *
 * Every method returns the decoded JSON response as an associative array and throws a
 * CoolPay\Exception\CoolPayException subclass on failure.
 *
 * @property-read CheckoutSessionService $checkoutSessions POST/GET /v1/checkout/sessions
 * @property-read TransactionService     $transactions     /v1/transactions
 * @property-read PaymentLinkService     $paymentLinks     /v1/payment-links
 * @property-read PaymentMethodService   $paymentMethods   /v1/payment-methods
 */
final class Client
{
    /** Version of this library, sent in the User-Agent. */
    public const VERSION = '1.0.1';

    /** Base URL of the CoolPay API; sandbox and live use the same URL, the key decides the mode. */
    public const DEFAULT_BASE_URL = 'https://api.coolpay.id';

    /**
     * The current default minimum payment in rupiah. The API is the authority: the minimum that
     * applies to your account is `min_amount` in paymentMethods->all(). Not enforced by this library.
     */
    public const MIN_AMOUNT = 10000;

    /**
     * The current default maximum payment in rupiah. The API is the authority; not enforced by this
     * library.
     */
    public const MAX_AMOUNT = 100000000;

    /** mode() of a `cp_test_sk_` key. */
    public const MODE_SANDBOX = 'sandbox';

    /** mode() of a `cp_live_sk_` key. */
    public const MODE_LIVE = 'live';

    /** A Retry-After longer than this (seconds) is not waited for: the error is thrown instead. */
    public const MAX_RETRY_AFTER = 10;

    private const KEY_PATTERN = '/^cp_(test|live)_sk_[A-Za-z0-9_-]{16,256}$/';

    private const DEFAULT_OPTIONS = [
        'base_url' => self::DEFAULT_BASE_URL,
        'timeout' => 30,
        'connect_timeout' => 10,
        'max_retries' => 2,
        'transport' => null,
        'app_info' => null,
        'sleeper' => null,
    ];

    /**
     * Handle of the secret key in SecretStore. The key itself is never an object property, so debug dumps that read
     * properties directly (Symfony VarDumper, var_export()) cannot show it.
     *
     * @var string
     */
    private $keyHandle = '';

    /** @var string */
    private $mode;

    /** @var string */
    private $baseUrl;

    /** @var float */
    private $timeout;

    /** @var float */
    private $connectTimeout;

    /** @var int */
    private $maxRetries;

    /** @var TransportInterface */
    private $transport;

    /** @var string */
    private $userAgent;

    /** @var callable(float): void */
    private $sleeper;

    /** @var array<string, object> */
    private $services;

    /**
     * @param string               $secretKey the secret key, `cp_test_sk_...` (sandbox) or `cp_live_sk_...` (live)
     * @param array<string, mixed> $options   base_url, timeout, connect_timeout, max_retries, transport,
     *                                        app_info, sleeper; see README
     *
     * @throws \InvalidArgumentException when the key format or an option is invalid
     */
    public function __construct(
        // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPNativeAttributeFound -- a comment before PHP 8.0, hides the value from traces since 8.2.
        #[\SensitiveParameter]
        string $secretKey,
        array $options = []
    ) {
        $secretKey = self::validateKey($secretKey);
        $this->mode = strpos($secretKey, 'cp_live_') === 0 ? self::MODE_LIVE : self::MODE_SANDBOX;

        $unknown = array_diff(array_keys($options), array_keys(self::DEFAULT_OPTIONS));
        if ($unknown !== []) {
            throw new \InvalidArgumentException(
                'Unknown CoolPay client option(s): ' . implode(', ', $unknown)
                . '. Allowed: ' . implode(', ', array_keys(self::DEFAULT_OPTIONS)) . '.'
            );
        }
        $options += self::DEFAULT_OPTIONS;

        $this->baseUrl = self::validateBaseUrl($options['base_url']);
        $this->timeout = self::positiveSeconds($options['timeout'], 'timeout');
        $this->connectTimeout = self::positiveSeconds($options['connect_timeout'], 'connect_timeout');
        if (!is_int($options['max_retries']) || $options['max_retries'] < 0 || $options['max_retries'] > 10) {
            throw new \InvalidArgumentException('The max_retries option must be an integer from 0 to 10.');
        }
        $this->maxRetries = $options['max_retries'];

        if ($options['transport'] === null) {
            $this->transport = function_exists('curl_init') ? new CurlTransport() : new StreamTransport();
        } elseif ($options['transport'] instanceof TransportInterface) {
            $this->transport = $options['transport'];
        } else {
            throw new \InvalidArgumentException('The transport option must implement ' . TransportInterface::class . '.');
        }

        if ($options['sleeper'] === null) {
            $this->sleeper = static function (float $seconds): void {
                if ($seconds > 0) {
                    usleep((int) round($seconds * 1000000));
                }
            };
        } elseif (is_callable($options['sleeper'])) {
            $this->sleeper = $options['sleeper'];
        } else {
            throw new \InvalidArgumentException('The sleeper option must be a callable that takes the seconds to wait.');
        }

        $this->userAgent = self::buildUserAgent($options['app_info']);

        $this->services = [
            'checkoutSessions' => new CheckoutSessionService($this),
            'transactions' => new TransactionService($this),
            'paymentLinks' => new PaymentLinkService($this),
            'paymentMethods' => new PaymentMethodService($this),
        ];

        // Last, after every check that can throw: a constructor that throws never runs __destruct().
        $this->keyHandle = SecretStore::put($secretKey);
    }

    public function __destruct()
    {
        if ($this->keyHandle !== '') {
            SecretStore::release($this->keyHandle);
        }
    }

    /**
     * A client is not cloned: build another one from your configuration.
     */
    public function __clone()
    {
        // PHP still destructs the half-made copy after this throws. It holds the original's handle, so clear it
        // first: otherwise the copy's __destruct() would release the original's key and leave it without one.
        $this->keyHandle = '';

        throw new \LogicException('A CoolPay\Client cannot be cloned; build a new one from your configuration.');
    }

    /**
     * `sandbox` for a `cp_test_sk_` key, `live` for a `cp_live_sk_` key.
     */
    public function mode(): string
    {
        return $this->mode;
    }

    /** The base URL requests go to, without a trailing slash. */
    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    /** The User-Agent header sent with every request. */
    public function getUserAgent(): string
    {
        return $this->userAgent;
    }

    /**
     * Sends one request to the API and returns the decoded JSON object. The services use this;
     * call it directly only for a route this library does not wrap yet.
     *
     * @param string                    $method `GET` or `POST`
     * @param string                    $path   path from the base URL, for example `/v1/payment-methods`;
     *                                          encode path parameters with rawurlencode()
     * @param array<string, mixed>|null $query  query parameters (scalars; booleans become `true`/`false`; nulls are left out)
     * @param array<string, mixed>|null $body   JSON body
     * @param array<string, mixed>      $opts   `idempotency_key` (POST only)
     *
     * @return array<mixed>
     *
     * @throws ApiErrorException        for an HTTP error status (a subclass per status)
     * @throws NetworkException         when no HTTP response was received
     * @throws UnexpectedValueException when a successful response is not a JSON object
     */
    public function request(string $method, string $path, ?array $query = null, ?array $body = null, array $opts = []): array
    {
        $method = strtoupper($method);
        $unknown = array_diff(array_keys($opts), ['idempotency_key']);
        if ($unknown !== []) {
            throw new \InvalidArgumentException('Unknown request option(s): ' . implode(', ', $unknown) . '. Allowed: idempotency_key.');
        }
        if ($path === '' || $path[0] !== '/') {
            throw new \InvalidArgumentException('The request path must start with "/".');
        }

        $url = $this->baseUrl . $path;
        if ($query !== null && $query !== []) {
            $url .= '?' . self::buildQuery($query);
        }

        $headers = [
            'Authorization' => 'Bearer ' . SecretStore::get($this->keyHandle),
            'Accept' => 'application/json',
            'User-Agent' => $this->userAgent,
        ];

        $payload = null;
        if ($body !== null) {
            $payload = self::encodeJson($body);
            $headers['Content-Type'] = 'application/json';
        }

        if ($method === 'POST') {
            $headers['Idempotency-Key'] = self::idempotencyKey($opts['idempotency_key'] ?? null);
        } elseif (isset($opts['idempotency_key'])) {
            throw new \InvalidArgumentException('The idempotency_key option applies to POST requests only.');
        }

        $request = new Request($method, $url, $headers, $payload, $this->timeout, $this->connectTimeout);
        // Safe to repeat: reads, and writes that CoolPay deduplicates by Idempotency-Key.
        $retryable = $method === 'GET' || isset($headers['Idempotency-Key']);

        for ($attempt = 0;; $attempt++) {
            $canRetry = $retryable && $attempt < $this->maxRetries;
            try {
                $response = $this->transport->send($request);
            } catch (NetworkException $e) {
                if (!$canRetry) {
                    throw $e;
                }
                ($this->sleeper)($this->backoff($attempt));
                continue;
            }

            $status = $response->getStatusCode();
            if ($status >= 200 && $status < 300) {
                return self::decode($response);
            }

            if ($canRetry && ($status === 429 || $status >= 500)) {
                $retryAfter = RateLimitException::parseRetryAfter($response->getHeader('retry-after'));
                if ($retryAfter === null || $retryAfter <= self::MAX_RETRY_AFTER) {
                    ($this->sleeper)(max((float) ($retryAfter ?? 0), $this->backoff($attempt)));
                    continue;
                }
            }

            throw ApiErrorException::fromResponse($response);
        }
    }

    /**
     * @return CheckoutSessionService|TransactionService|PaymentLinkService|PaymentMethodService
     */
    public function __get(string $name)
    {
        if (!isset($this->services[$name])) {
            throw new \LogicException(sprintf('Undefined property %s::$%s.', self::class, $name));
        }

        /** @var CheckoutSessionService|TransactionService|PaymentLinkService|PaymentMethodService */
        return $this->services[$name];
    }

    public function __isset(string $name): bool
    {
        return isset($this->services[$name]);
    }

    /**
     * @param mixed $value
     */
    public function __set(string $name, $value): void
    {
        throw new \LogicException(sprintf('%s::$%s is read-only.', self::class, $name));
    }

    /**
     * What var_dump() and print_r() show: never the secret key.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'secretKey' => self::maskKey(SecretStore::get($this->keyHandle)),
            'mode' => $this->mode,
            'baseUrl' => $this->baseUrl,
            'timeout' => $this->timeout,
            'connectTimeout' => $this->connectTimeout,
            'maxRetries' => $this->maxRetries,
            'transport' => get_class($this->transport),
            'userAgent' => $this->userAgent,
        ];
    }

    /**
     * A client holds the secret key, so it is never serialized (for example into a cache).
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new \LogicException('A CoolPay\Client holds the secret key and cannot be serialized; build a new one from your configuration.');
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $this->keyHandle = '';

        throw new \LogicException('A CoolPay\Client cannot be unserialized.');
    }

    private static function validateKey(
        // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPNativeAttributeFound -- a comment before PHP 8.0, hides the value from traces since 8.2.
        #[\SensitiveParameter]
        string $key
    ): string {
        $key = trim($key, " \t\n\r\0\x0B");
        if (preg_match(self::KEY_PATTERN, $key) === 1) {
            return $key;
        }
        if (preg_match('/^cp_(test|live)_whsec_/', $key) === 1) {
            throw new \InvalidArgumentException(
                'This is a CoolPay callback secret (cp_..._whsec_), not a secret key. Pass the secret key '
                . '(cp_test_sk_... or cp_live_sk_...) to CoolPay\Client and use the callback secret with CoolPay\Webhook.'
            );
        }

        throw new \InvalidArgumentException(
            'Invalid CoolPay secret key: expected a key that starts with cp_test_sk_ (sandbox) or cp_live_sk_ (live), '
            . 'from Dashboard > Integrasi.'
        );
    }

    private static function maskKey(
        // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPNativeAttributeFound -- a comment before PHP 8.0, hides the value from traces since 8.2.
        #[\SensitiveParameter]
        string $key
    ): string {
        $prefix = strpos($key, 'cp_live_') === 0 ? 'cp_live_sk_' : 'cp_test_sk_';

        return $prefix . '********' . substr($key, -4);
    }

    /**
     * @param mixed $value
     */
    private static function validateBaseUrl($value): string
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException('The base_url option must be a string such as https://api.coolpay.id.');
        }
        $parts = parse_url($value);
        if (
            $parts === false
            || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || isset($parts['query'])
            || isset($parts['fragment'])
            || isset($parts['user'])
        ) {
            throw new \InvalidArgumentException('The base_url option must be an https URL without a query, such as https://api.coolpay.id.');
        }
        if (strtolower($parts['scheme']) !== 'https' && !self::isLoopbackHost($parts['host'])) {
            throw new \InvalidArgumentException(
                'The base_url option must use https (the secret key travels in every request); plain http is allowed only for localhost, 127.0.0.1, and ::1.'
            );
        }

        return rtrim($value, '/');
    }

    /**
     * Whether a URL host is the local machine: `localhost`, `127.0.0.1`, or `::1`. Plain http is accepted only there,
     * for a CoolPay stack running on the same machine.
     */
    public static function isLoopbackHost(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));

        return in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    }

    /**
     * @param mixed $value
     */
    private static function positiveSeconds($value, string $name): float
    {
        if ((!is_int($value) && !is_float($value)) || !($value > 0) || is_infinite((float) $value)) {
            throw new \InvalidArgumentException(sprintf('The %s option must be a positive number of seconds.', $name));
        }

        return (float) $value;
    }

    /**
     * @param mixed $appInfo
     */
    private static function buildUserAgent($appInfo): string
    {
        $runtime = 'PHP ' . PHP_VERSION;
        $library = 'coolpay-php/' . self::VERSION;
        if ($appInfo === null) {
            return $library . ' (' . $runtime . ')';
        }
        if (!is_array($appInfo)) {
            throw new \InvalidArgumentException('The app_info option must be an array with name, version, and platform.');
        }
        $unknown = array_diff(array_keys($appInfo), ['name', 'version', 'platform']);
        if ($unknown !== []) {
            throw new \InvalidArgumentException('Unknown app_info key(s): ' . implode(', ', $unknown) . '. Allowed: name, version, platform.');
        }

        $name = $appInfo['name'] ?? null;
        if (!is_string($name) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]{0,63}$/', $name) !== 1) {
            throw new \InvalidArgumentException('app_info name must be a product token such as CoolPay-WooCommerce (letters, digits, ".", "_", "+", "-").');
        }
        $product = $name;

        $version = $appInfo['version'] ?? null;
        if ($version !== null) {
            if (!is_string($version) || preg_match('/^[A-Za-z0-9._+-]{1,64}$/', $version) !== 1) {
                throw new \InvalidArgumentException('app_info version must be a version token such as 1.0.0.');
            }
            $product .= '/' . $version;
        }

        $comment = [];
        $platform = $appInfo['platform'] ?? null;
        if ($platform !== null) {
            if (!is_string($platform) || preg_match('/[\x00-\x1F\x7F()]/', $platform) === 1 || strlen($platform) > 200) {
                throw new \InvalidArgumentException('app_info platform must be a short text without control characters or parentheses, such as "WordPress 6.9; WooCommerce 10.3".');
            }
            $platform = trim($platform, ' ');
            if ($platform !== '') {
                $comment[] = $platform;
            }
        }
        $comment[] = $runtime;

        return $product . ' (' . implode('; ', $comment) . ') ' . $library;
    }

    /**
     * @param array<string, mixed> $query
     */
    private static function buildQuery(array $query): string
    {
        $pairs = [];
        foreach ($query as $name => $value) {
            if ($value === null) {
                continue;
            }
            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            } elseif (is_int($value) || is_float($value) || is_string($value)) {
                $value = (string) $value;
            } else {
                throw new \InvalidArgumentException(sprintf('Query parameter "%s" must be a string, number, boolean, or null.', $name));
            }
            $pairs[(string) $name] = $value;
        }

        return http_build_query($pairs, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param array<mixed> $body
     */
    private static function encodeJson(array $body): string
    {
        if ($body === []) {
            return '{}';
        }
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new \InvalidArgumentException('The request body cannot be encoded as JSON: ' . json_last_error_msg() . '. Texts must be valid UTF-8.');
        }

        return $json;
    }

    /**
     * @param mixed $key
     */
    private static function idempotencyKey($key): string
    {
        if ($key === null) {
            return self::uuid4();
        }
        if (!is_string($key) || preg_match('/^[\x20-\x7E]{1,255}$/', $key) !== 1) {
            throw new \InvalidArgumentException('The idempotency_key option must be 1 to 255 printable ASCII characters.');
        }

        return $key;
    }

    private static function uuid4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-'
            . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    }

    /** Seconds to wait before retry number $attempt + 1: 0.5, 1, 2, ... capped at 4, with +-20% jitter. */
    private function backoff(int $attempt): float
    {
        $base = min(4.0, 0.5 * (2 ** min($attempt, 10)));

        return $base * (0.8 + mt_rand(0, 400) / 1000);
    }

    /**
     * @return array<mixed>
     */
    private static function decode(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($decoded)) {
            $requestId = $response->getHeader('x-request-id');

            throw new UnexpectedValueException(sprintf(
                'CoolPay answered HTTP %d with a body that is not a JSON object%s.',
                $response->getStatusCode(),
                $requestId !== null ? ' (request ID ' . preg_replace('/[^\x20-\x7E]/', '', $requestId) . ')' : ''
            ));
        }

        return $decoded;
    }
}
