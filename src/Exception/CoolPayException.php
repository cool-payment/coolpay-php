<?php

declare(strict_types=1);

namespace CoolPay\Exception;

/**
 * Base class of every runtime error thrown by this library.
 *
 * Programmer errors (an invalid secret key format, an unknown option, an empty id) are thrown as
 * \InvalidArgumentException instead, because they should be fixed in code, not handled.
 */
class CoolPayException extends \RuntimeException
{
}
