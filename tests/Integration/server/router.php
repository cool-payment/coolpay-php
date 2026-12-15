<?php

// Router for `php -S`: a tiny HTTP peer for the transport integration tests.

declare(strict_types=1);

$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
parse_str((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY), $query);

switch ($path) {
    case '/echo':
        http_response_code(isset($query['status']) ? (int) $query['status'] : 200);
        header('Content-Type: application/json');
        header('X-Request-Id: req-echo-1');
        echo json_encode([
            'method' => $_SERVER['REQUEST_METHOD'],
            'uri' => $_SERVER['REQUEST_URI'],
            'headers' => array_change_key_case(getallheaders(), CASE_LOWER),
            'body' => file_get_contents('php://input'),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        break;

    case '/headers':
        header('Content-Type: application/json');
        header('Set-Cookie: a=1', false);
        header('Set-Cookie: b=2', false);
        header('Retry-After: 7');
        echo '{"ok":true}';
        break;

    case '/slow':
        usleep((int) ($query['ms'] ?? 2000) * 1000);
        header('Content-Type: application/json');
        echo '{"slow":true}';
        break;

    case '/big':
        header('Content-Type: application/json');
        // Flushed in parts, so the built-in server answers with chunked transfer encoding.
        echo '{"data":"';
        for ($i = 0; $i < 50; $i++) {
            echo str_repeat('x', 4096);
            flush();
        }
        echo '"}';
        break;

    case '/redirect':
        header('Location: /echo', true, 302);
        break;

    default:
        http_response_code(404);
        header('Content-Type: application/json');
        echo '{"errorCode":"not_found","message":"Cannot GET ' . $path . '"}';
}
