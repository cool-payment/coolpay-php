<?php

declare(strict_types=1);

namespace CoolPay\Exception;

use CoolPay\Http\Response;

/**
 * CoolPay answered with an HTTP error status (4xx or 5xx).
 *
 * The API error body is `{ "errorCode": "...", "message": "...", "details": ... }`. Branch on
 * getErrorCode(), never on the message: the message is an English text for developers and may
 * change. Statuses without a dedicated subclass (400, 413, 415, ...) are thrown as this class.
 */
class ApiErrorException extends CoolPayException
{
    /** @var int */
    private $httpStatus;

    /** @var string|null */
    private $errorCode;

    /** @var mixed */
    private $details;

    /** @var string|null */
    private $requestId;

    /**
     * Response headers, names in lower case.
     *
     * @var array<string, string>
     */
    protected $responseHeaders;

    /**
     * @param mixed                 $details
     * @param array<string, string> $responseHeaders names in lower case
     */
    public function __construct(
        string $message,
        int $httpStatus,
        ?string $errorCode = null,
        $details = null,
        ?string $requestId = null,
        array $responseHeaders = [],
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $httpStatus, $previous);
        $this->httpStatus = $httpStatus;
        $this->errorCode = $errorCode;
        $this->details = $details;
        $this->requestId = $requestId;
        $this->responseHeaders = $responseHeaders;
    }

    /**
     * Builds the exception that matches an error response (the subclass follows the HTTP status).
     */
    public static function fromResponse(Response $response): self
    {
        $status = $response->getStatusCode();
        $requestId = $response->getHeader('x-request-id');
        $errorCode = null;
        $apiMessage = null;
        $details = null;

        $decoded = json_decode($response->getBody(), true);
        if (is_array($decoded)) {
            if (isset($decoded['errorCode']) && is_string($decoded['errorCode'])) {
                $errorCode = $decoded['errorCode'];
            } elseif (isset($decoded['code']) && is_string($decoded['code'])) {
                $errorCode = $decoded['code'];
            }
            if (isset($decoded['message']) && is_string($decoded['message'])) {
                $apiMessage = $decoded['message'];
            }
            $details = $decoded['details'] ?? null;
        }

        $message = 'CoolPay API error ' . $status;
        if ($errorCode !== null) {
            $message .= ' ' . self::clean($errorCode, 100);
        }
        $message .= ': ' . ($apiMessage !== null
            ? self::clean($apiMessage, 500)
            : (is_array($decoded) ? 'no message in the response' : 'the response body is not JSON'));
        if ($requestId !== null) {
            $message .= ' (request ID ' . self::clean($requestId, 100) . ')';
        }

        $class = self::classForStatus($status);

        return new $class($message, $status, $errorCode, $details, $requestId, $response->getHeaders());
    }

    /**
     * @return class-string<ApiErrorException>
     */
    private static function classForStatus(int $status): string
    {
        switch ($status) {
            case 401:
                return AuthenticationException::class;
            case 403:
                return PermissionException::class;
            case 404:
                return NotFoundException::class;
            case 409:
                return ConflictException::class;
            case 410:
                return GoneException::class;
            case 422:
                return ValidationException::class;
            case 429:
                return RateLimitException::class;
        }

        return $status >= 500 ? ServerException::class : self::class;
    }

    private static function clean(string $text, int $max): string
    {
        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text);

        return strlen($text) > $max ? substr($text, 0, $max) . '...' : $text;
    }

    /** The HTTP status code of the response, for example 422. */
    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    /** The stable `errorCode` of the body, for example `validation` or `amount_mismatch`; null without one. */
    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    /**
     * The `details` of the body; its shape depends on the error code (null when absent).
     *
     * @return mixed
     */
    public function getDetails()
    {
        return $this->details;
    }

    /** The `X-Request-Id` response header: quote it when you contact CoolPay support. */
    public function getRequestId(): ?string
    {
        return $this->requestId;
    }
}
