<?php

declare(strict_types=1);

namespace CoolPay\Exception;

/**
 * A body that is not the JSON this library expects: a successful API response that is not a JSON
 * object, or a callback body that is not a JSON object with `event`, `reference`, and `status`.
 */
class UnexpectedValueException extends CoolPayException
{
}
