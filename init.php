<?php

/**
 * Loads the CoolPay PHP library without Composer.
 *
 *     require_once __DIR__ . '/coolpay-php/init.php';
 *
 * With Composer, use vendor/autoload.php instead; this file is not needed.
 */

declare(strict_types=1);

if (PHP_VERSION_ID < 70400) {
    throw new RuntimeException('The CoolPay PHP library needs PHP 7.4 or newer.');
}

// Order matters: parents and interfaces before the classes that use them.
require_once __DIR__ . '/src/Exception/CoolPayException.php';
require_once __DIR__ . '/src/Exception/ApiErrorException.php';
require_once __DIR__ . '/src/Exception/AuthenticationException.php';
require_once __DIR__ . '/src/Exception/PermissionException.php';
require_once __DIR__ . '/src/Exception/NotFoundException.php';
require_once __DIR__ . '/src/Exception/ConflictException.php';
require_once __DIR__ . '/src/Exception/GoneException.php';
require_once __DIR__ . '/src/Exception/ValidationException.php';
require_once __DIR__ . '/src/Exception/RateLimitException.php';
require_once __DIR__ . '/src/Exception/ServerException.php';
require_once __DIR__ . '/src/Exception/NetworkException.php';
require_once __DIR__ . '/src/Exception/SignatureVerificationException.php';
require_once __DIR__ . '/src/Exception/UnexpectedValueException.php';
require_once __DIR__ . '/src/Internal/SecretStore.php';
require_once __DIR__ . '/src/Http/TransportInterface.php';
require_once __DIR__ . '/src/Http/Request.php';
require_once __DIR__ . '/src/Http/Response.php';
require_once __DIR__ . '/src/Http/CurlTransport.php';
require_once __DIR__ . '/src/Http/StreamTransport.php';
require_once __DIR__ . '/src/Service/AbstractService.php';
require_once __DIR__ . '/src/Service/CheckoutSessionService.php';
require_once __DIR__ . '/src/Service/TransactionService.php';
require_once __DIR__ . '/src/Service/PaymentLinkService.php';
require_once __DIR__ . '/src/Service/PaymentMethodService.php';
require_once __DIR__ . '/src/Util/CheckoutItems.php';
require_once __DIR__ . '/src/Util/Money.php';
require_once __DIR__ . '/src/Util/Phone.php';
require_once __DIR__ . '/src/Webhook.php';
require_once __DIR__ . '/src/Client.php';
