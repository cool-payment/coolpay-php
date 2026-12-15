<?php

declare(strict_types=1);

namespace CoolPay\Exception;

/**
 * HTTP 409: the request conflicts with the current state, for example another request with the
 * same Idempotency-Key is still being processed (retry later with the same key), the account is
 * not approved for payment links yet, or an open payment code is already closed.
 */
class ConflictException extends ApiErrorException
{
}
