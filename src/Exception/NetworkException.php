<?php

declare(strict_types=1);

namespace CoolPay\Exception;

/**
 * The request did not get an HTTP response: DNS failure, connection refused, TLS error, or a
 * timeout. The request may or may not have reached CoolPay, so retry a POST only with the same
 * Idempotency-Key.
 */
class NetworkException extends CoolPayException
{
}
