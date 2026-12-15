<?php

declare(strict_types=1);

namespace CoolPay\Http;

use CoolPay\Exception\NetworkException;

/**
 * Transport on PHP's http(s) stream wrapper, for hosts without ext-curl. HTTPS needs ext-openssl.
 *
 * The stream wrapper has no separate connect timeout: the connection and every read wait at most
 * the request timeout, and reading the body stops when the total timeout has passed.
 */
final class StreamTransport implements TransportInterface
{
    public function send(Request $request): Response
    {
        $url = $request->getUrl();
        $label = $request->getMethod() . ' ' . self::urlWithoutQuery($url);
        if (stripos($url, 'https://') === 0 && !extension_loaded('openssl')) {
            throw new NetworkException(sprintf(
                'Could not reach CoolPay (%s): HTTPS needs ext-openssl or ext-curl, and neither is loaded.',
                $label
            ));
        }

        $headerLines = [];
        foreach ($request->getHeaders() as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        $headerLines[] = 'Connection: close';
        $body = $request->getBody();
        if ($body === null && $request->getMethod() !== 'GET' && $request->getMethod() !== 'HEAD') {
            $body = '';
        }
        if ($body !== null) {
            $headerLines[] = 'Content-Length: ' . strlen($body);
        }

        $timeout = $request->getTimeout();
        $http = [
            'method' => $request->getMethod(),
            'header' => implode("\r\n", $headerLines),
            'protocol_version' => 1.1,
            'follow_location' => 0,
            'max_redirects' => 1,
            'ignore_errors' => true,
            'timeout' => $timeout,
        ];
        if ($body !== null) {
            $http['content'] = $body;
        }
        $context = stream_context_create([
            'http' => $http,
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
                'SNI_enabled' => true,
            ],
        ]);

        $deadline = microtime(true) + $timeout;
        $warning = null;
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning = $message;

            return true;
        });
        try {
            $stream = fopen($url, 'rb', false, $context);
        } finally {
            restore_error_handler();
        }
        if ($stream === false) {
            throw new NetworkException(sprintf(
                'Could not reach CoolPay (%s): %s',
                $label,
                self::describe($warning)
            ));
        }

        try {
            $meta = stream_get_meta_data($stream);
            $wrapperData = isset($meta['wrapper_data']) && is_array($meta['wrapper_data']) ? $meta['wrapper_data'] : [];

            $raw = '';
            while (!feof($stream)) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0) {
                    throw new NetworkException(sprintf('Could not reach CoolPay (%s): timed out reading the response.', $label));
                }
                stream_set_timeout($stream, (int) floor($remaining), (int) (($remaining - floor($remaining)) * 1000000));
                $chunk = fread($stream, 8192);
                if ($chunk === false) {
                    throw new NetworkException(sprintf('Could not reach CoolPay (%s): the response could not be read.', $label));
                }
                $raw .= $chunk;
                $state = stream_get_meta_data($stream);
                if (!empty($state['timed_out'])) {
                    throw new NetworkException(sprintf('Could not reach CoolPay (%s): timed out reading the response.', $label));
                }
            }
        } finally {
            fclose($stream);
        }

        [$status, $headers] = self::parseHeaders($wrapperData);
        if ($status === 0) {
            throw new NetworkException(sprintf('Could not reach CoolPay (%s): no HTTP status line in the response.', $label));
        }

        return new Response($status, $headers, $raw);
    }

    /**
     * Status and headers of the last response block (redirects are not followed, but a proxy may
     * add its own block before it).
     *
     * @param array<int, mixed> $lines
     *
     * @return array{0: int, 1: array<string, string[]>}
     */
    private static function parseHeaders(array $lines): array
    {
        $status = 0;
        $headers = [];
        foreach ($lines as $line) {
            if (!is_string($line)) {
                continue;
            }
            if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $line, $match) === 1) {
                $status = (int) $match[1];
                $headers = [];
                continue;
            }
            $colon = strpos($line, ':');
            if ($colon !== false) {
                $headers[trim(substr($line, 0, $colon), " \t\n\r\0\x0B")][] = trim(substr($line, $colon + 1), " \t\n\r\0\x0B");
            }
        }

        return [$status, $headers];
    }

    private static function describe(?string $warning): string
    {
        if ($warning === null || $warning === '') {
            return 'the connection failed.';
        }
        // "fopen(https://...): Failed to open stream: ..." -> the part after the URL.
        $position = strpos($warning, '): ');

        return $position === false ? $warning : substr($warning, $position + 3);
    }

    private static function urlWithoutQuery(string $url): string
    {
        $query = strpos($url, '?');

        return $query === false ? $url : substr($url, 0, $query);
    }
}
