<?php

declare(strict_types=1);

namespace CoolPay\Service;

/**
 * Payment methods available to the account, with fees and amount limits.
 */
final class PaymentMethodService extends AbstractService
{
    /**
     * `GET /v1/payment-methods`: `sandbox` and `items`.
     *
     * @param array<string, scalar|null> $query `group` (`va`, `qris`, `ewallet`), `include_unavailable` (bool)
     *
     * @return array<mixed>
     */
    public function all(array $query = []): array
    {
        return $this->client->request('GET', '/v1/payment-methods', $query);
    }

    /**
     * `GET /v1/payment-methods/fees`: the fee per method for an amount.
     *
     * @param array<string, scalar|null> $query `amount` (required), optional `method`
     *
     * @return array<mixed>
     */
    public function fees(array $query): array
    {
        return $this->client->request('GET', '/v1/payment-methods/fees', $query);
    }
}
