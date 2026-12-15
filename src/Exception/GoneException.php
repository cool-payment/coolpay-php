<?php

declare(strict_types=1);

namespace CoolPay\Exception;

/**
 * HTTP 410: the resource is no longer usable, for example a checkout session that is already
 * completed or expired (`checkout_session_closed`).
 */
class GoneException extends ApiErrorException
{
}
