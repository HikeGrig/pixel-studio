<?php

namespace App\Http\Controllers;

use App\Http\Requests\GenerationRequest;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Services\Ledger;
use App\Services\Pixelforge\Pricing;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class GenerationController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Dashboard', [
            'balance' => $this->money($user->balanceNano()),
            'sizes' => GenerationRequest::SIZES,
            'qualities' => GenerationRequest::QUALITIES,
            'creditPacks' => CreditsController::PACKS_USD,
            'generations' => $user->generations()->latest('id')->limit(50)->get()->map(fn (Generation $g) => [
                'id' => $g->public_id,
                'provider_id' => $g->provider_id,
                'status' => $g->status,
                'prompt' => $g->prompt,
                'size' => $g->size,
                'quality' => $g->quality,
                'reference_images' => $g->reference_images,
                'estimate' => $this->money($g->estimate_nano),
                'max_price' => $this->money($g->max_price_nano),
                'charge' => $g->charge_nano === null ? null : $this->money($g->charge_nano),
                'usage' => $g->usage,
                'image_url' => $g->image_url,
                'image_expired' => $g->image_url_expires_at?->isPast() ?? false,
                'error' => $g->error_message,
                'created_at' => $g->created_at->toIso8601String(),
                'completed_at' => $g->completed_at?->toIso8601String(),
            ]),
        ]);
    }

    public function estimate(GenerationRequest $request, Pricing $pricing): JsonResponse
    {
        $e = $pricing->estimate($request->prompt, $request->size, $request->quality, count($request->reference_images ?? []));

        return response()->json([
            'typical' => $this->money($e['user_typical_nano']),
            'max' => $this->money($e['user_max_nano']),
            'typical_tokens' => $e['typical_tokens'],
            'max_tokens' => $e['max_tokens'],
            'can_afford' => $request->user()->balanceNano() >= $e['user_max_nano'],
        ]);
    }

    public function store(GenerationRequest $request, Pricing $pricing, Ledger $ledger): RedirectResponse
    {
        $user = $request->user();
        $refs = $request->reference_images ?? [];
        $e = $pricing->estimate($request->prompt, $request->size, $request->quality, count($refs));

        $generation = DB::transaction(function () use ($user, $request, $refs, $e, $ledger) {
            // Lock the user row so two quick submits can't both spend the same balance.
            $user->newQuery()->whereKey($user->id)->lockForUpdate()->first();
            if ($user->balanceNano() < $e['user_max_nano']) {
                throw ValidationException::withMessages([
                    'prompt' => 'Not enough credits. This generation can cost up to '.Money::format($e['user_max_nano']).'; buy credits to continue.',
                ]);
            }

            $g = $user->generations()->create([
                'public_id' => (string) Str::uuid(),
                'status' => Generation::SUBMITTING,
                'prompt' => $request->prompt,
                'size' => $request->size,
                'quality' => $request->quality,
                'reference_images' => $refs,
                'estimate_nano' => $e['user_typical_nano'],
                'max_price_nano' => $e['user_max_nano'],
            ]);
            $ledger->hold($g);

            return $g;
        });

        SubmitGeneration::dispatch($generation->id)->afterCommit();

        return back();
    }

    private function money(int $nano): array
    {
        return ['nano' => $nano, 'usd' => Money::nanoToUsd($nano), 'display' => Money::format($nano)];
    }
}
