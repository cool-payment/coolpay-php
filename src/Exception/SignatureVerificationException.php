<?php

declare(strict_types=1);

namespace CoolPay\Exception;

/**
 * A callback signature is missing, malformed, or does not match the raw body. Answer the callback
 * with HTTP 401 and do not process it.
 */
class SignatureVerificationException extends CoolPayException
{
}
