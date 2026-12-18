<?php

declare(strict_types=1);

namespace SMounters\Billing;

use Composer\InstalledVersions;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use SMounters\Billing\Exception\BillingException;
use Throwable;

/** Signs each POST over its exact body bytes; retries the safe cases, re-signing each attempt. */
final class Transport
{
    public const DEFAULT_BASE_URL = 'https://api.smounters.com';
    private const RETRY_STATUS = [429, 502, 503, 504];

    private readonly string $baseUrl;
    private readonly string $userAgent;

    /** @param (callable(float): void)|null $sleep seconds; replaceable in tests */
    public function __construct(
        private readonly ClientInterface $http,
        private readonly RequestFactoryInterface $requests,
        private readonly StreamFactoryInterface $streams,
        private readonly string $apiKey,
        private readonly string $secret,
        string $baseUrl = self::DEFAULT_BASE_URL,
        private readonly float $timeout = 30.0,
        private readonly int $maxRetries = 3,
        private $sleep = null,
    ) {
        if ($apiKey === '' || $secret === '') {
            throw new \InvalidArgumentException('apiKey and secret are required');
        }
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->userAgent = 'smounters-billing-php/' . (InstalledVersions::getPrettyVersion('smounters/billing') ?? 'dev');
    }

    /**
     * @template Req of Dto
     * @template Res of Dto
     * @param Req|array<array-key, mixed>|null $request
     * @param class-string<Req> $requestClass
     * @param class-string<Res> $responseClass
     * @return Res
     */
    public function call(string $procedure, Dto|array|null $request, string $requestClass, string $responseClass): Dto
    {
        $model = match (true) {
            $request instanceof Dto => $request,
            is_array($request) => $requestClass::fromArray($request),
            default => new $requestClass(),
        };
        $data = $model->jsonSerialize();
        // The key makes a repeated call safe: set once, before the first attempt, reused by retries.
        if (property_exists($requestClass, 'idempotencyKey') && empty($data['idempotencyKey'])) {
            $data['idempotencyKey'] = self::uuidv7();
        }
        $body = $data === [] ? '{}' : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $method = substr($procedure, (int) strrpos($procedure, '/') + 1);
        $retryable = str_starts_with($method, 'Get') || str_starts_with($method, 'List') || !empty($data['idempotencyKey']);

        $deadline = hrtime(true) + (int) ($this->timeout * 1e9);
        for ($attempt = 0;; $attempt++) {
            if (hrtime(true) >= $deadline) {
                throw new BillingException('the call timed out', 'deadline_exceeded');
            }
            try {
                $res = $this->http->sendRequest($this->build($procedure, $body));
            } catch (ClientExceptionInterface $e) {
                if (!$retryable || $attempt >= $this->maxRetries) {
                    $timedOut = preg_match('/time(d)?[ -]?out/i', $e->getMessage()) === 1;

                    throw new BillingException($e->getMessage() ?: $e::class, $timedOut ? 'deadline_exceeded' : 'unavailable', previous: $e);
                }
                $this->pause(self::backoff($attempt));
                continue;
            }
            $status = $res->getStatusCode();
            if ($status >= 200 && $status < 300) {
                return $this->parse($res, $responseClass);
            }
            if (!$retryable || $attempt >= $this->maxRetries || !in_array($status, self::RETRY_STATUS, true)) {
                throw Errors::fromResponse($res);
            }
            $wait = $status === 429 ? Errors::retryAfter($res) : null;
            $this->pause($wait ?? self::backoff($attempt));
        }
    }

    /** UUIDv7 (RFC 9562): 48-bit unix ms, then random bits. */
    public static function uuidv7(): string
    {
        $raw = substr(pack('J', (int) (microtime(true) * 1000)), 2) . substr(random_bytes(16), 6);
        $raw[6] = chr((ord($raw[6]) & 0x0F) | 0x70);
        $raw[8] = chr((ord($raw[8]) & 0x3F) | 0x80);
        $h = bin2hex($raw);

        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
    }

    /** Full jitter: a random delay up to 0.5 s * 2^attempt, capped at 8 s. */
    public static function backoff(int $attempt): float
    {
        return mt_rand() / mt_getrandmax() * min(8.0, 0.5 * 2 ** $attempt);
    }

    private function build(string $procedure, string $body): \Psr\Http\Message\RequestInterface
    {
        $request = $this->requests->createRequest('POST', "{$this->baseUrl}/rpc/$procedure")
            ->withBody($this->streams->createStream($body))
            ->withHeader('content-type', 'application/json')
            ->withHeader('connect-protocol-version', '1')
            ->withHeader('user-agent', $this->userAgent)
            ->withHeader('sm-api-key', $this->apiKey);
        foreach (Signer::sign($this->secret, $procedure, $body) as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $request;
    }

    /**
     * @template Res of Dto
     * @param class-string<Res> $class
     * @return Res
     */
    private function parse(ResponseInterface $res, string $class): Dto
    {
        $text = (string) $res->getBody();
        try {
            $data = $text === '' ? [] : json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new BillingException('the response is not valid JSON', 'unknown', $res->getStatusCode(), previous: $e);
        }
        if (!is_array($data)) {
            throw new BillingException('the response is not a JSON object', 'unknown', $res->getStatusCode());
        }

        return $class::fromArray($data);
    }

    private function pause(float $seconds): void
    {
        $this->sleep !== null ? ($this->sleep)($seconds) : usleep((int) ($seconds * 1e6));
    }
}
