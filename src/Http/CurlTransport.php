<?php

declare(strict_types=1);

namespace CoolPay\Http;

use CoolPay\Exception\NetworkException;

/**
 * Transport on ext-curl. The default when the extension is loaded.
 */
final class CurlTransport implements TransportInterface
{
    public function __construct()
    {
        if (!function_exists('curl_init')) {
            throw new \LogicException('CurlTransport needs the PHP curl extension (ext-curl).');
        }
    }

    public function send(Request $request): Response
    {
        $handle = curl_init();
        if ($handle === false) {
            throw new NetworkException('Could not reach CoolPay: curl_init() failed.');
        }

        $headerLines = [];
        foreach ($request->getHeaders() as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        // No "Expect: 100-continue" round trip for larger bodies.
        $headerLines[] = 'Expect:';
        if ($request->getHeader('Content-Type') === null) {
            // Without this, curl labels an empty POST as application/x-www-form-urlencoded.
            $headerLines[] = 'Content-Type:';
        }

        $responseHeaders = [];
        $options = [
            CURLOPT_URL => $request->getUrl(),
            CURLOPT_CUSTOMREQUEST => $request->getMethod(),
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_TIMEOUT_MS => max(1, (int) round($request->getTimeout() * 1000)),
            CURLOPT_CONNECTTIMEOUT_MS => max(1, (int) round($request->getConnectTimeout() * 1000)),
            CURLOPT_ENCODING => '',
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
                $length = strlen($line);
                $line = trim($line, " \t\n\r\0\x0B");
                if ($line === '') {
                    return $length;
                }
                if (strncasecmp($line, 'HTTP/', 5) === 0) {
                    // A new status line (100 Continue, a proxy answer): keep the last block only.
                    $responseHeaders = [];

                    return $length;
                }
                $colon = strpos($line, ':');
                if ($colon !== false) {
                    $responseHeaders[] = [substr($line, 0, $colon), trim(substr($line, $colon + 1), " \t\n\r\0\x0B")];
                }

                return $length;
            },
        ];
        $body = $request->getBody();
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        } elseif ($request->getMethod() !== 'GET' && $request->getMethod() !== 'HEAD') {
            // Sends "Content-Length: 0" for a POST without a body.
            $options[CURLOPT_POSTFIELDS] = '';
        }
        curl_setopt_array($handle, $options);

        $raw = curl_exec($handle);
        if ($raw === false || !is_string($raw)) {
            $errno = curl_errno($handle);
            $error = curl_error($handle);
            self::close($handle);

            throw new NetworkException(sprintf(
                'Could not reach CoolPay (%s %s): cURL error %d: %s',
                $request->getMethod(),
                self::urlWithoutQuery($request->getUrl()),
                $errno,
                $error
            ));
        }
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        self::close($handle);

        $headers = [];
        foreach ($responseHeaders as $pair) {
            $headers[$pair[0]][] = $pair[1];
        }

        return new Response($status, $headers, $raw);
    }

    /**
     * @param resource|object $handle a curl handle (a CurlHandle object since PHP 8.0)
     */
    private static function close($handle): void
    {
        // curl_close() is a no-op since PHP 8.0 and deprecated since PHP 8.5.
        if (PHP_VERSION_ID < 80000) {
            // phpcs:ignore PHPCompatibility.FunctionUse.RemovedFunctions.curl_closeDeprecated -- PHP 7 only.
            curl_close($handle);
        }
    }

    private static function urlWithoutQuery(string $url): string
    {
        $query = strpos($url, '?');

        return $query === false ? $url : substr($url, 0, $query);
    }
}
