<?php

declare(strict_types=1);

namespace CoolPay\Service;

/**
 * Transactions: bills created directly from your server (VA or QRIS) and every payment of the
 * account, from any source.
 */
final class TransactionService extends AbstractService
{
    /**
     * `POST /v1/transactions`: one VA or QRIS bill without the popup; the payment details are in
     * `instructions`.
     *
     * @param array<string, mixed> $params `method`, `merchant_ref`, `amount`, and optional fields
     * @param array<string, mixed> $opts   `idempotency_key`
     *
     * @return array<mixed>
     */
    public function create(array $params, array $opts = []): array
    {
        return $this->client->request('POST', '/v1/transactions', null, $params, $opts);
    }

    /**
     * `GET /v1/transactions`: one page, newest first: `data`, `has_more`, `next_cursor`. Pass
     * `next_cursor` as `cursor` with the same filters for the next page.
     *
     * @param array<string, scalar|null> $query `limit`, `cursor`, `status`, `method`, `merchant_ref`,
     *                                          `created_from`, `created_to`
     *
     * @return array<mixed>
     */
    public function all(array $query = []): array
    {
        return $this->client->request('GET', '/v1/transactions', $query);
    }

    /**
     * `GET /v1/transactions/{reference}`.
     *
     * @param string $reference the CoolPay reference, for example `TEST-0042` (not your merchant_ref)
     *
     * @return array<mixed>
     */
    public function retrieve(string $reference): array
    {
        return $this->client->request('GET', '/v1/transactions/' . self::segment($reference, 'transaction reference'));
    }

    /**
     * `POST /v1/transactions/{reference}/close`: closes an open payment code (`payment_type` `open`)
     * so it no longer accepts payments.
     *
     * @param array<string, mixed> $opts `idempotency_key`
     *
     * @return array<mixed>
     */
    public function close(string $reference, array $opts = []): array
    {
        return $this->client->request(
            'POST',
            '/v1/transactions/' . self::segment($reference, 'transaction reference') . '/close',
            null,
            null,
            $opts
        );
    }
}
