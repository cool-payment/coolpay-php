<?php

declare(strict_types=1);

namespace CoolPay\Tests\Support;

use CoolPay\Client;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    /** A well-formed sandbox key that exists nowhere (43 base64url characters, like real keys). */
    public const TEST_KEY = 'cp_test_sk_Zm9vYmFyYmF6cXV4LXRlc3Qta2V5LW5vdC1yZWFsXzEyMzQ1Njc';

    /** A well-formed live key that exists nowhere. */
    public const LIVE_KEY = 'cp_live_sk_bGl2ZS1rZXktbm90LXJlYWwtMDAwMDAwMDAwMDAwMDAwMDAwMDAw';

    /** @var FakeTransport */
    protected $transport;

    /** @var list<float> */
    protected $sleeps = [];

    /**
     * @param array<string, mixed> $options
     */
    protected function client(array $options = [], string $key = self::TEST_KEY): Client
    {
        $this->transport = new FakeTransport();
        $this->sleeps = [];

        return new Client($key, $options + [
            'transport' => $this->transport,
            'sleeper' => function (float $seconds): void {
                $this->sleeps[] = $seconds;
            },
        ]);
    }
}
