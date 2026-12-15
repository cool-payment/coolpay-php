<?php

declare(strict_types=1);

namespace CoolPay\Exception;

/**
 * HTTP 404: no such resource for this key (it does not exist, belongs to another merchant, or
 * belongs to the other mode).
 */
class NotFoundException extends ApiErrorException
{
}
