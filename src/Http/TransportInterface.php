<?php

declare(strict_types=1);

namespace CoolPay\Http;

use CoolPay\Exception\NetworkException;

/**
 * Sends one HTTP request and returns the response, whatever its status code.
 *
 * Implement this to route CoolPay calls through your platform's HTTP client, for example
 * `wp_remote_request()` in WordPress. A transport must:
 *
 * - send exactly the method, URL, headers, and body of the Request, without following redirects;
 * - return a Response for every HTTP answer, including 4xx and 5xx (do not throw for them);
 * - throw NetworkException when no HTTP answer was received (DNS, connection, TLS, timeout);
 * - never log or expose the `Authorization` header.
 */
interface TransportInterface
{
    /**
     * @throws NetworkException when no HTTP response was received
     */
    public function send(Request $request): Response;
}
