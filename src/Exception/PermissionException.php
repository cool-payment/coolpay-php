<?php

declare(strict_types=1);

namespace CoolPay\Exception;

/**
 * HTTP 403: the key is valid but the request is not allowed. `live_mode_unavailable` means live keys
 * are not accepted yet; `forbidden` with `details.reason` `ip_not_allowed` means the server IP is
 * outside the IP allowlist of the account.
 */
class PermissionException extends ApiErrorException
{
}
