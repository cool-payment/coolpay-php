# Changelog

All notable changes to this project are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [1.0.1] - 2026-12-20

### Changed

- The Composer package is now `cool-payment/coolpay-php`, after the GitHub organization. The code is the same as
  1.0.0; only the package name and the version in the `User-Agent` changed. The old name `coolpay-id/coolpay-php`
  is withdrawn.

## [1.0.0] - 2026-12-19

### Added

- `CoolPay\Client` for the CoolPay Merchant API with the services `checkoutSessions` (create, retrieve),
  `transactions` (create, all, retrieve, close), `paymentLinks` (create, retrieve), and `paymentMethods`
  (all, fees), plus a low-level `request()`.
- Secret key format check (`cp_test_sk_`, `cp_live_sk_`) and `mode()`. The key and the `Authorization`
  header are never object properties, so they appear neither in exception messages nor in `var_dump()`,
  `print_r()`, `var_export()`, or Symfony VarDumper output (`dd()`, Telescope, Debugbar, Ray); a client
  cannot be serialized or cloned, and a refused copy never takes the key from the original. A copied request
  keeps its own `Authorization` value. Key and secret parameters carry `#[\SensitiveParameter]` (PHP 8.2+;
  on older PHP keep `zend.exception_ignore_args=On`).
- `base_url` must be https; plain http is accepted only for `localhost`, `127.0.0.1`, and `::1`
  (`Client::isLoopbackHost()`).
- Path parameters that could change the route (empty, `.`, `..`, `/`, `\`, control characters, over 200
  characters) are refused before sending.
- `Idempotency-Key` on every POST: the caller's key, or a random UUID v4. The README documents the session
  reuse pattern: CoolPay replays the answer of a key for 24 hours, so store the session, reuse it while at
  least 20 minutes remain, and otherwise create a new one with `<prefix>-<order>-<amount>-<attempt>`.
- Automatic retries (default 2) for network errors, HTTP 429, and HTTP 5xx on GET and idempotent POST,
  honouring `Retry-After` up to 10 seconds.
- Exceptions per HTTP status (`AuthenticationException`, `PermissionException`, `NotFoundException`,
  `ConflictException`, `GoneException`, `ValidationException`, `RateLimitException`, `ServerException`)
  with the API `errorCode`, `details`, and `X-Request-Id`; `NetworkException`,
  `UnexpectedValueException`, and `SignatureVerificationException`. `ValidationException::isIdempotencyKeyReused()`
  tells the 422 for an `Idempotency-Key` already used with another body.
- HTTP transports on ext-curl and on PHP streams (no ext-curl needed), and `TransportInterface` for
  platform HTTP clients such as `wp_remote_request()`.
- `CoolPay\Webhook` to verify `X-CoolPay-Signature` callbacks and decode them. `constructEvent()` takes one
  callback secret or a list (sandbox and live share one callback URL and one ordered delivery queue, so a
  callback of the other mode must not be refused); `verify()` returns the mode of the secret that signed the
  body, `secretMode()` and `eventMode()` give the mode of a secret and of a decoded callback. Every secret is
  checked in constant time. `verifySignature()` still checks one secret. All of them, and
  `computeSignature()`, ignore whitespace around a secret through `normalizeSecret()`; a secret with
  whitespace inside throws `\InvalidArgumentException`.
- `CoolPay\Util\CheckoutItems`, `CoolPay\Util\Money`, and `CoolPay\Util\Phone` helpers.
  `Money::toRupiah()` refuses strings that look formatted (any comma, or dot thousand groups such as
  "15.000") instead of guessing, so an amount never changes quietly.
- `init.php` to load the library without Composer.
- PHP 7.4 to 8.4 support.

[1.0.1]: https://github.com/cool-payment/coolpay-php/releases/tag/v1.0.1
[1.0.0]: https://github.com/cool-payment/coolpay-php/releases/tag/v1.0.0
