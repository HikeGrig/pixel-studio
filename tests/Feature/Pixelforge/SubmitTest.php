<?php

use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Models\User;
use App\Services\Ledger;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Http::preventStrayRequests();
    $pricing = json_decode(file_get_contents(__DIR__.'/../../fixtures/pricing.json'), true);
    Http::fake(['*/v1/pricing' => Http::response($pricing)]);
    $this->user = User::factory()->create();
});

it('blocks generating when the user cannot afford the maximum price', function () {
    Queue::fake();
    $this->actingAs($this->user)->post('/generations', ['prompt' => 'a cat', 'size' => '1024x1024', 'quality' => 'high'])
        ->assertSessionHasErrors('prompt');
    expect(Generation::count())->toBe(0);
});

it('holds the max price and queues the submit', function () {
    Queue::fake();
    app(Ledger::class)->purchase($this->user, 1_000_000_000);
    $this->actingAs($this->user)->post('/generations', ['prompt' => 'a cat', 'size' => '1024x1024', 'quality' => 'low'])
        ->assertSessionHasNoErrors();
    $g = Generation::firstOrFail();
    expect($this->user->balanceNano())->toBe(1_000_000_000 - $g->max_price_nano);
    Queue::assertPushed(SubmitGeneration::class);
});

it('sends the same Idempotency-Key on every retry and records the accepted generation', function () {
    app(Ledger::class)->purchase($this->user, 1_000_000_000);
    Queue::fake();
    $this->actingAs($this->user)->post('/generations', ['prompt' => 'a cat', 'size' => '1024x1024', 'quality' => 'low']);
    $g = Generation::firstOrFail();

    Http::fake([
        '*/v1/pricing' => Http::response(json_decode(file_get_contents(__DIR__.'/../../fixtures/pricing.json'), true)),
        '*/v1/generations' => Http::sequence()
            ->push(['error' => ['type' => 'api_error', 'code' => 'overloaded', 'message' => 'busy']], 503, ['Retry-After' => '2'])
            ->push(['id' => 'gen_OK', 'status' => 'queued', 'metadata' => ['local_id' => $g->public_id], 'rates' => ['output_tokens' => '40.00']], 202),
    ]);

    $job = (new SubmitGeneration($g->id))->withFakeQueueInteractions();
    $job->handle(app(\App\Services\Pixelforge\PixelforgeClient::class), app(\App\Services\Pixelforge\GenerationSync::class));
    $job->assertReleased(2);

    $job2 = (new SubmitGeneration($g->id))->withFakeQueueInteractions();
    $job2->handle(app(\App\Services\Pixelforge\PixelforgeClient::class), app(\App\Services\Pixelforge\GenerationSync::class));

    expect($g->fresh())->status->toBe('queued')->provider_id->toBe('gen_OK');
    $keys = collect(Http::recorded())->filter(fn ($p) => str_ends_with($p[0]->url(), '/generations'))->map(fn ($p) => $p[0]->header('Idempotency-Key')[0])->unique();
    expect($keys->all())->toBe([$g->public_id]);
});

it('fails a blocked prompt without charging', function () {
    app(Ledger::class)->purchase($this->user, 1_000_000_000);
    Queue::fake();
    $this->actingAs($this->user)->post('/generations', ['prompt' => '[blocked] x', 'size' => '1024x1024', 'quality' => 'low']);
    $g = Generation::firstOrFail();

    Http::fake(['*/v1/generations' => Http::response(['error' => ['type' => 'invalid_request_error', 'code' => 'content_policy_violation', 'message' => 'no']], 400)]);
    (new SubmitGeneration($g->id))->withFakeQueueInteractions()->handle(app(\App\Services\Pixelforge\PixelforgeClient::class), app(\App\Services\Pixelforge\GenerationSync::class));

    expect($g->fresh())->status->toBe('failed')->error_code->toBe('content_policy_violation');
    expect($this->user->balanceNano())->toBe(1_000_000_000);
});
