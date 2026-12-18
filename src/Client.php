<?php

declare(strict_types=1);

namespace SMounters\Billing;

use GuzzleHttp\Client as Guzzle;
use Http\Discovery\Psr17FactoryDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use SMounters\Billing\Gen\Api\Catalog;
use SMounters\Billing\Gen\Api\Customers;

/** The secret signs every request: keep it on the server, never in a browser or an app. */
final class Client
{
    private readonly Customers $customers;
    private readonly Catalog $catalog;

    /**
     * Without $httpClient the client is Guzzle when installed (timeout applied), else the PSR-18 client found by discovery.
     * With your own client, set its timeout there: $timeout then bounds the whole call with its retries.
     */
    public function __construct(
        string $apiKey,
        string $secret,
        string $baseUrl = Transport::DEFAULT_BASE_URL,
        float $timeout = 30.0,
        int $maxRetries = 3,
        ?ClientInterface $httpClient = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
    ) {
        $httpClient ??= class_exists(Guzzle::class) ? new Guzzle(['timeout' => $timeout, 'http_errors' => false]) : Psr18ClientDiscovery::find();
        $transport = new Transport(
            $httpClient,
            $requestFactory ?? Psr17FactoryDiscovery::findRequestFactory(),
            $streamFactory ?? Psr17FactoryDiscovery::findStreamFactory(),
            $apiKey,
            $secret,
            $baseUrl,
            $timeout,
            $maxRetries,
        );
        $this->customers = new Customers($transport);
        $this->catalog = new Catalog($transport);
    }

    public function customers(): Customers
    {
        return $this->customers;
    }

    public function catalog(): Catalog
    {
        return $this->catalog;
    }
}
