<?php

namespace App\Services\Pixelforge;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class PixelforgeClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
    ) {}

    /** POST /v1/generations. Safe to repeat with the same $idempotencyKey. */
    public function createGeneration(array $params, string $idempotencyKey): array
    {
        return $this->send(fn () => $this->http()
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->post('/generations', $params));
    }

    public function getGeneration(string $id): array
    {
        return $this->send(fn () => $this->http()->get('/generations/'.$id));
    }

    public function usage(string $startDate, string $endDate): array
    {
        return $this->send(fn () => $this->http()->get('/usage', ['start_date' => $startDate, 'end_date' => $endDate]));
    }

    /** GET /v1/pricing (public). Cached briefly; each generation keeps the rates it was created with. */
    public function pricing(): array
    {
        return Cache::remember('pixelforge.pricing', now()->addMinutes(10), fn () => $this->send(
            fn () => Http::baseUrl($this->baseUrl)->acceptJson()->timeout(10)->get('/pricing')
        ));
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->withToken($this->apiKey)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(15);
    }

    /** @param callable():Response $request */
    private function send(callable $request): array
    {
        try {
            $response = $request();
        } catch (ConnectionException $e) {
            throw new PixelforgeException(0, 'network_error', $e->getMessage(), 2);
        }

        if ($response->successful()) {
            return $response->json();
        }

        $error = $response->json('error') ?? [];
        $retryAfter = $response->header('Retry-After');

        throw new PixelforgeException(
            $response->status(),
            $error['code'] ?? ($response->serverError() ? 'server_error' : 'unknown_error'),
            $error['message'] ?? 'Pixelforge returned HTTP '.$response->status(),
            $retryAfter !== '' && $retryAfter !== null ? (int) $retryAfter : null,
        );
    }
}
