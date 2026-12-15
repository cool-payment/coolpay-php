<?php

declare(strict_types=1);

namespace CoolPay\Exception;

/**
 * HTTP 401: the secret key is missing, unknown, rotated, or not a secret key (for example the
 * callback secret was used instead).
 */
class AuthenticationException extends ApiErrorException
{
}
