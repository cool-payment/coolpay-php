<?php

declare(strict_types=1);

namespace CoolPay\Service;

/**
 * Checkout sessions: the order the customer pays in the CoolPay popup (`CoolPay.pay(token)`).
 */
final class CheckoutSessionService extends AbstractService
{
    /**
     * `POST /v1/checkout/sessions`. Send the returned `token` to the browser and store the `id`
     * with the order.
     *
     * Required: `merchant_ref`, `amount`, `items` (sum of qty x price plus `shipping_fee` must equal
     * `amount`; see CoolPay\Util\CheckoutItems). Optional: `shipping_fee`, `customer`, `methods`, `expires_in`.
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed> $opts   `idempotency_key`: pass one stable key per order and amount
     *
     * @return array<mixed>
     */
    public function create(array $params, array $opts = []): array
    {
        return $this->client->request('POST', '/v1/checkout/sessions', null, $params, $opts);
    }

    /**
     * `GET /v1/checkout/sessions/{id}`: `status` is `open`, `completed`, or `expired`; `payment` holds
     * the latest bill. A fallback when the callback has not arrived; the callback stays the main path.
     *
     * @param string $id the `id` from create() (not the token)
     *
     * @return array<mixed>
     */
    public function retrieve(string $id): array
    {
        return $this->client->request('GET', '/v1/checkout/sessions/' . self::segment($id, 'checkout session id'));
    }
}
