<?php

namespace App\Services\Pixelforge;

use App\Models\Generation;
use App\Services\Ledger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The single place where a Pixelforge generation object changes our records.
 * Called from webhooks, from the submit job and from polling, in any order, any number of times.
 *
 * Rules:
 *  - status only moves forward (never back from succeeded/failed, never from processing to queued);
 *  - money is recorded once, when the generation first becomes final;
 *  - the row is locked while we change it, so two webhooks at once can't both settle it.
 */
class GenerationSync
{
    public function __construct(private readonly Ledger $ledger, private readonly int $markupPercent) {}

    /** @return Generation|null null if the object isn't ours */
    public function apply(array $object): ?Generation
    {
        return DB::transaction(function () use ($object) {
            $g = $this->findLocked($object);
            if (! $g) {
                Log::warning('Pixelforge object for unknown generation', ['id' => $object['id'] ?? null]);

                return null;
            }

            // Fill in things that never change once known (also when the event is old).
            $g->provider_id ??= $object['id'] ?? null;
            if (! $g->rates && ! empty($object['rates'])) {
                $g->rates = $object['rates'];
            }
            $g->last_synced_at = now();

            $new = $object['status'] ?? null;
            $forward = isset(Generation::RANK[$new]) && Generation::RANK[$new] > Generation::RANK[$g->status];

            if ($forward) {
                $g->status = $new;
                if ($new === Generation::SUCCEEDED) {
                    $this->markSucceeded($g, $object);
                } elseif ($new === Generation::FAILED) {
                    $this->markFailed($g, $object['error']['code'] ?? 'failed', $object['error']['message'] ?? 'Generation failed');
                }
            } elseif ($g->status === Generation::SUCCEEDED && $new === Generation::SUCCEEDED && ! empty($object['image_url'])) {
                // A later fetch can carry a fresh signed URL; money stays as recorded.
                $g->image_url = $object['image_url'];
                $g->image_url_expires_at = $this->time($object['image_url_expires_at'] ?? null);
            }

            $g->save();

            return $g;
        });
    }

    /** Pixelforge rejected the request before creating anything: nothing billed. */
    public function failBeforeSubmit(Generation $g, string $code, string $message): void
    {
        DB::transaction(function () use ($g, $code, $message) {
            $g = Generation::whereKey($g->id)->lockForUpdate()->first();
            if ($g->isFinal() || $g->status !== Generation::SUBMITTING) {
                return; // already accepted or finished: don't touch it
            }
            $g->status = Generation::FAILED;
            $this->markFailed($g, $code, $message);
            $g->save();
        });
    }

    private function markSucceeded(Generation $g, array $o): void
    {
        $g->usage = $o['usage'];
        $g->rates = $o['rates'] ?? $g->rates;
        $g->provider_cost_nano = Pricing::providerCostNano($o['usage'], $g->rates);
        $g->charge_nano = Pricing::userPriceFor($g->provider_cost_nano, $this->markupPercent);
        $g->image_url = $o['image_url'] ?? null;
        $g->image_url_expires_at = $this->time($o['image_url_expires_at'] ?? null);
        $g->completed_at = $this->time($o['completed_at'] ?? null) ?? now();
        $g->error_code = null;
        $g->error_message = null;
        $this->ledger->settle($g);
    }

    private function markFailed(Generation $g, string $code, string $message): void
    {
        $g->error_code = $code;
        $g->error_message = $message;
        $g->provider_cost_nano = 0;
        $g->charge_nano = 0;
        $g->completed_at ??= now();
        $this->ledger->refundHold($g);
    }

    private function findLocked(array $o): ?Generation
    {
        $q = Generation::query()->lockForUpdate();
        if (! empty($o['id']) && ($g = (clone $q)->where('provider_id', $o['id'])->first())) {
            return $g;
        }
        // A webhook can arrive before our POST returned, so we also match on our own id in metadata.
        $local = $o['metadata']['local_id'] ?? null;

        return $local ? $q->where('public_id', $local)->first() : null;
    }

    private function time(?string $iso): ?Carbon
    {
        return $iso ? Carbon::parse($iso)->utc() : null;
    }
}
