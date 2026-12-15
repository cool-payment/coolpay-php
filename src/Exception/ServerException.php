<?php

declare(strict_types=1);

namespace CoolPay\Exception;

/**
 * HTTP 5xx: CoolPay or a service behind it could not complete the request. Nothing was created
 * for `pjp_unavailable` and `unavailable`; it is safe to try again later with the same
 * Idempotency-Key.
 */
class ServerException extends ApiErrorException
{
}
