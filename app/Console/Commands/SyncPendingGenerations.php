<?php

namespace App\Console\Commands;

use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Services\Pixelforge\GenerationSync;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PixelforgeException;
use Illuminate\Console\Command;

/**
 * Safety net for lost webhooks (delivery isn't guaranteed): poll generations that
 * have been pending for a while. Runs every minute from the scheduler.
 */
class SyncPendingGenerations extends Command
{
    protected $signature = 'pixelforge:sync {--older-than=60 : seconds without news}';

    protected $description = 'Poll Pixelforge for generations whose webhooks have not arrived';

    public function handle(PixelforgeClient $client, GenerationSync $sync): int
    {
        $cutoff = now()->subSeconds((int) $this->option('older-than'));

        Generation::whereIn('status', [Generation::QUEUED, Generation::PROCESSING])
            ->whereNotNull('provider_id')
            ->where(fn ($q) => $q->whereNull('last_synced_at')->orWhere('last_synced_at', '<', $cutoff))
            ->orderBy('id')->limit(30)
            ->each(function (Generation $g) use ($client, $sync) {
                try {
                    $sync->apply($client->getGeneration($g->provider_id));
                } catch (PixelforgeException $e) {
                    $this->warn("{$g->provider_id}: {$e->errorCode}");
                }
            });

        // A submit job that died (worker restart) leaves a row in "submitting": try again.
        // Same Idempotency-Key, so this can't create a duplicate.
        Generation::where('status', Generation::SUBMITTING)
            ->where('updated_at', '<', now()->subMinutes(5))
            ->limit(30)->get()
            ->each(function (Generation $g) {
                $g->touch();
                SubmitGeneration::dispatch($g->id);
            });

        return self::SUCCESS;
    }
}
