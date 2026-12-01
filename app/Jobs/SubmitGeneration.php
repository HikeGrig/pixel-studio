<?php

namespace App\Jobs;

use App\Models\Generation;
use App\Services\Pixelforge\GenerationSync;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PixelforgeException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Sends a generation to Pixelforge. Every attempt uses the same Idempotency-Key (our public_id),
 * so a retry after a timeout or a 503 can never create or bill a second generation.
 */
class SubmitGeneration implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 8;

    public function __construct(public readonly int $generationId) {}

    public function handle(PixelforgeClient $client, GenerationSync $sync): void
    {
        $g = Generation::find($this->generationId);
        if (! $g || $g->status !== Generation::SUBMITTING) {
            return; // already accepted (maybe a webhook got here first) or finished
        }

        $params = array_filter([
            'prompt' => $g->prompt,
            'size' => $g->size,
            'quality' => $g->quality,
            'reference_images' => $g->reference_images ?: null,
            'metadata' => ['local_id' => $g->public_id, 'user_id' => (string) $g->user_id],
        ], fn ($v) => $v !== null);

        try {
            $object = $client->createGeneration($params, $g->public_id);
        } catch (PixelforgeException $e) {
            if ($e->isRetryable() && $this->attempts() < $this->tries) {
                // Respect Retry-After, and back off more on each attempt (2s, 4s, 8s ... max 60s).
                $this->release(max($e->retryAfter ?? 0, min(60, 2 ** $this->attempts())));

                return;
            }
            $sync->failBeforeSubmit($g, $e->errorCode, $this->friendly($e));

            return;
        }

        $sync->apply($object);
    }

    /** Unexpected crash after all tries: release the hold so the user isn't left out of pocket. */
    public function failed(?\Throwable $e): void
    {
        if ($g = Generation::find($this->generationId)) {
            app(GenerationSync::class)->failBeforeSubmit($g, 'submit_failed', 'We could not reach Pixelforge. You were not charged; please try again.');
        }
    }

    private function friendly(PixelforgeException $e): string
    {
        return match ($e->errorCode) {
            'content_policy_violation' => 'The prompt was rejected by the content policy. You were not charged.',
            'daily_limit_exceeded' => 'The daily generation limit is used up. Try again tomorrow (UTC). You were not charged.',
            'overloaded', 'rate_limit_exceeded', 'concurrency_limit_exceeded', 'network_error', 'server_error'
                => 'Pixelforge stayed busy after several retries. You were not charged; please try again.',
            default => $e->getMessage().' You were not charged.',
        };
    }
}
