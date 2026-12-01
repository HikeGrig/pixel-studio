<?php

use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use App\Services\Ledger;
use App\Services\Pixelforge\WebhookSignature;
use Illuminate\Support\Str;

const SECRET = 'whsec_test';

beforeEach(function () {
    config(['pixelforge.webhook_secret' => SECRET]);
    $this->user = User::factory()->create();
    app(Ledger::class)->purchase($this->user, 1_000_000_000); // $1
    $this->g = $this->user->generations()->create([
        'public_id' => (string) Str::uuid(), 'status' => Generation::SUBMITTING, 'prompt' => 'p',
        'size' => '1024x1024', 'quality' => 'medium', 'reference_images' => [],
        'estimate_nano' => 50_000_000, 'max_price_nano' => 100_000_000,
    ]);
    app(Ledger::class)->hold($this->g);
});

function genObject(Generation $g, string $status, array $extra = []): array
{
    return array_merge([
        'id' => 'gen_TEST1', 'object' => 'generation', 'status' => $status,
        'metadata' => ['local_id' => $g->public_id],
        'rates' => ['input_text_tokens' => '5.00', 'input_image_tokens' => '10.00', 'output_tokens' => '40.00', 'reasoning_tokens' => '12.50'],
        'usage' => null, 'image_url' => null, 'error' => null, 'completed_at' => null,
    ], $extra);
}

function succeeded(Generation $g): array
{
    return genObject($g, 'succeeded', [
        'usage' => ['input_text_tokens' => 10, 'input_image_tokens' => 0, 'output_tokens' => 1100, 'reasoning_tokens' => 1000, 'total_tokens' => 2110],
        'image_url' => 'https://pixelforge.promptedit.dev/images/gen_TEST1.png', 'image_url_expires_at' => '2026-12-02T10:00:00Z',
        'completed_at' => '2026-12-01T10:00:00Z',
    ]);
}

function sendWebhook($test, string $eventId, string $type, array $object, ?int $t = null, ?string $secret = null)
{
    $body = json_encode(['id' => $eventId, 'object' => 'event', 'type' => $type, 'created_at' => now()->toIso8601String(), 'data' => ['object' => $object]]);
    $sig = WebhookSignature::sign($body, $secret ?? SECRET, $t ?? time());

    return $test->call('POST', '/webhooks/pixelforge', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_PIXELFORGE_SIGNATURE' => $sig, 'HTTP_PIXELFORGE_EVENT_ID' => $eventId,
    ], $body);
}

it('rejects a bad signature and an old timestamp', function () {
    sendWebhook($this, 'evt_1', 'generation.succeeded', succeeded($this->g), secret: 'wrong')->assertStatus(400);
    sendWebhook($this, 'evt_1', 'generation.succeeded', succeeded($this->g), t: time() - 3600)->assertStatus(400);
    expect($this->g->fresh()->status)->toBe(Generation::SUBMITTING);
});

it('charges the exact price once, even when the event is delivered twice', function () {
    sendWebhook($this, 'evt_1', 'generation.succeeded', succeeded($this->g))->assertNoContent();
    sendWebhook($this, 'evt_1', 'generation.succeeded', succeeded($this->g))->assertNoContent();

    $g = $this->g->fresh();
    // (10*5 + 1100*40 + 1000*12.5)/1M = 0.05655 ; +25% = 0.0706875
    expect($g->status)->toBe('succeeded')
        ->and($g->provider_cost_nano)->toBe(56_550_000)
        ->and($g->charge_nano)->toBe(70_687_500)
        ->and(CreditTransaction::where('generation_id', $g->id)->where('type', 'charge')->count())->toBe(1)
        ->and($this->user->balanceNano())->toBe(1_000_000_000 - 70_687_500);
});

it('does not charge twice when two different events say succeeded', function () {
    sendWebhook($this, 'evt_1', 'generation.succeeded', succeeded($this->g));
    sendWebhook($this, 'evt_2', 'generation.succeeded', succeeded($this->g)); // e.g. resent from dashboard with a new id
    expect($this->user->balanceNano())->toBe(1_000_000_000 - 70_687_500);
});

it('never moves a finished generation back when events arrive out of order', function () {
    sendWebhook($this, 'evt_2', 'generation.succeeded', succeeded($this->g));
    sendWebhook($this, 'evt_1', 'generation.processing', genObject($this->g, 'processing'));
    expect($this->g->fresh()->status)->toBe('succeeded');
});

it('handles a webhook that arrives before our create request returned', function () {
    // provider_id is still null locally; the match is by metadata.local_id
    sendWebhook($this, 'evt_1', 'generation.processing', genObject($this->g, 'processing'))->assertNoContent();
    expect($this->g->fresh())->status->toBe('processing')->provider_id->toBe('gen_TEST1');
});

it('makes failed generations free and returns the hold', function () {
    sendWebhook($this, 'evt_1', 'generation.failed', genObject($this->g, 'failed', ['error' => ['code' => 'generation_failed', 'message' => 'nope']]));
    $g = $this->g->fresh();
    expect($g->status)->toBe('failed')->and($g->charge_nano)->toBe(0)
        ->and($this->user->balanceNano())->toBe(1_000_000_000);
});

it('ignores a late failed event after success', function () {
    sendWebhook($this, 'evt_1', 'generation.succeeded', succeeded($this->g));
    sendWebhook($this, 'evt_2', 'generation.failed', genObject($this->g, 'failed', ['error' => ['code' => 'internal_error', 'message' => 'x']]));
    expect($this->g->fresh()->status)->toBe('succeeded')->and($this->user->balanceNano())->toBe(1_000_000_000 - 70_687_500);
});

it('accepts ping events', function () {
    sendWebhook($this, 'evt_ping', 'ping', [])->assertNoContent();
});
