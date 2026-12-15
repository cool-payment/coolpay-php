<?php

declare(strict_types=1);

namespace CoolPay\Service;

/**
 * Payment links: a fixed-amount link to share with a customer (approved accounts only).
 */
final class PaymentLinkService extends AbstractService
{
    /**
     * `POST /v1/payment-links`.
     *
     * @param array<string, mixed> $params `title`, `amount`, optional `note`, `reusable`, `max_uses`
     * @param array<string, mixed> $opts   `idempotency_key`: one key per link, or a retry makes a second link
     *
     * @return array<mixed>
     */
    public function create(array $params, array $opts = []): array
    {
        return $this->client->request('POST', '/v1/payment-links', null, $params, $opts);
    }

    /**
     * `GET /v1/payment-links/{id}`: only links created through the API with a key of the same mode.
     *
     * @return array<mixed>
     */
    public function retrieve(string $id): array
    {
        return $this->client->request('GET', '/v1/payment-links/' . self::segment($id, 'payment link id'));
    }
}
