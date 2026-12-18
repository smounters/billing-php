<?php

declare(strict_types=1);

namespace SMounters\Billing\Tests\Support;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use SMounters\Billing\Gen\Api\Catalog;
use SMounters\Billing\Gen\Api\Customers;
use SMounters\Billing\Transport;

final class NetworkError extends RuntimeException implements ClientExceptionInterface
{
}

/** A PSR-18 client that plays queued responses (or throws queued exceptions) and records the requests. */
final class Fake implements ClientInterface
{
    public const KEY = 'smk_test_vectorkey01';
    public const SECRET = 'test_secret_vector_0001';
    public const UUID = '0190f3a2-7b1c-7d2e-8f3a-000000000001';

    /** @var list<RequestInterface> */
    public array $requests = [];
    /** @var list<float> */
    public array $slept = [];
    /** @var list<ResponseInterface|\Throwable> */
    private array $queue;

    public function __construct(ResponseInterface|\Throwable ...$queue)
    {
        $this->queue = array_values($queue);
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $item = array_shift($this->queue) ?? throw new RuntimeException('no response queued');
        if ($item instanceof \Throwable) {
            throw $item;
        }

        return $item;
    }

    public function transport(int $retries = 3): Transport
    {
        $factory = new HttpFactory();

        return new Transport($this, $factory, $factory, self::KEY, self::SECRET, maxRetries: $retries, sleep: function (float $s): void {
            $this->slept[] = $s;
        });
    }

    public function customers(int $retries = 3): Customers
    {
        return new Customers($this->transport($retries));
    }

    public function catalog(): Catalog
    {
        return new Catalog($this->transport());
    }

    public static function ok(string $body = '{}'): Response
    {
        return new Response(200, ['content-type' => 'application/json'], $body);
    }

    /** @param array<string, string> $headers */
    public static function failure(int $status, string $body, array $headers = []): Response
    {
        return new Response($status, ['content-type' => 'application/json'] + $headers, $body);
    }

    /** @return array<string, mixed> */
    public function json(int $i = 0): array
    {
        $data = json_decode($this->body($i), true, 512, JSON_THROW_ON_ERROR);
        \assert(is_array($data));
        /** @var array<string, mixed> $data */
        return $data;
    }

    public function body(int $i = 0): string
    {
        return (string) $this->requests[$i]->getBody();
    }
}
