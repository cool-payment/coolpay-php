<?php

declare(strict_types=1);

namespace CoolPay\Tests\Support;

use CoolPay\Http\Request;
use CoolPay\Http\Response;
use CoolPay\Http\TransportInterface;

/**
 * Records requests and answers them from a queue of responses or exceptions.
 */
final class FakeTransport implements TransportInterface
{
    /** @var list<Request> */
    public $requests = [];

    /** @var list<Response|\Throwable> */
    private $queue = [];

    /**
     * @param array<string, string> $headers
     * @param array<mixed>|string   $body    an array is JSON-encoded
     */
    public function push(int $status, $body = [], array $headers = []): self
    {
        $this->queue[] = new Response($status, $headers, is_string($body) ? $body : (string) json_encode($body));

        return $this;
    }

    public function pushException(\Throwable $exception): self
    {
        $this->queue[] = $exception;

        return $this;
    }

    public function send(Request $request): Response
    {
        $this->requests[] = $request;
        if ($this->queue === []) {
            throw new \LogicException('FakeTransport: no response queued for ' . $request->getMethod() . ' ' . $request->getUrl());
        }
        $next = array_shift($this->queue);
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }

    public function lastRequest(): Request
    {
        if ($this->requests === []) {
            throw new \LogicException('FakeTransport: no request sent');
        }

        return $this->requests[count($this->requests) - 1];
    }
}
