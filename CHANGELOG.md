# Changelog

All notable changes to this project are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [1.0.0] - 2026-12-16

### Added

- `CoolPay\Client` for the CoolPay Merchant API with the services `checkoutSessions` (create, retrieve),
  `transactions` (create, all, retrieve, close), `paymentLinks` (create, retrieve), and `paymentMethods`
  (all, fees), plus a low-level `request()`.
- Secret key format check (`cp_test_sk_`, `cp_live_sk_`) and `mode()`; the key never appears in exception
  messages, `var_dump()`, or `print_r()`, and a client cannot be serialized.
- `Idempotency-Key` on every POST: the caller's key, or a random UUID v4.
- Automatic retries (default 2) for network errors, HTTP 429, and HTTP 5xx on GET and idempotent POST,
  honouring `Retry-After` up to 10 seconds.
- Exceptions per HTTP status (`AuthenticationException`, `PermissionException`, `NotFoundException`,
  `ConflictException`, `GoneException`, `ValidationException`, `RateLimitException`, `ServerException`)
  with the API `errorCode`, `details`, and `X-Request-Id`; `NetworkException`,
  `UnexpectedValueException`, and `SignatureVerificationException`.
- HTTP transports on ext-curl and on PHP streams (no ext-curl needed), and `TransportInterface` for
  platform HTTP clients such as `wp_remote_request()`.
- `CoolPay\Webhook` to verify `X-CoolPay-Signature` callbacks and decode them.
- `CoolPay\Util\CheckoutItems`, `CoolPay\Util\Money`, and `CoolPay\Util\Phone` helpers.
  `Money::toRupiah()` refuses strings that look formatted (any comma, or dot thousand groups such as
  "15.000") instead of guessing, so an amount never changes quietly.
- `init.php` to load the library without Composer.
- PHP 7.4 to 8.4 support.

[1.0.0]: https://github.com/coolpay-id/coolpay-php/releases/tag/v1.0.0
