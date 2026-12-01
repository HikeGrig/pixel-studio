<?php

namespace App\Http\Controllers;

use App\Models\WebhookEvent;
use App\Services\Pixelforge\GenerationSync;
use App\Services\Pixelforge\WebhookSignature;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class PixelforgeWebhookController
{
    public function __invoke(Request $request, GenerationSync $sync): Response
    {
        $payload = $request->getContent(); // raw body, before any JSON decoding
        if (! WebhookSignature::verify($payload, $request->header('Pixelforge-Signature'), config('pixelforge.webhook_secret'), config('pixelforge.webhook_tolerance'))) {
            return response('Invalid signature', 400);
        }

        $event = json_decode($payload, true);
        if (! is_array($event) || empty($event['id'])) {
            return response('Bad payload', 400);
        }

        try {
            // Recording the event and applying it happen in ONE transaction:
            // if applying fails we answer 500, nothing is stored, and Pixelforge retries.
            DB::transaction(function () use ($event, $request, $sync) {
                WebhookEvent::create([
                    'event_id' => $event['id'],
                    'type' => $event['type'] ?? 'unknown',
                    'provider_generation_id' => $event['data']['object']['id'] ?? null,
                    'delivery_attempt' => (int) $request->header('Pixelforge-Delivery-Attempt') ?: null,
                    'payload' => $event,
                ]);

                if (str_starts_with($event['type'] ?? '', 'generation.') && isset($event['data']['object'])) {
                    $sync->apply($event['data']['object']);
                }
            });
        } catch (UniqueConstraintViolationException) {
            // Same event id seen before: already applied. Acknowledge so it isn't retried.
        }

        return response()->noContent();
    }
}
