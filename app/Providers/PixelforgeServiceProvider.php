<?php

namespace App\Providers;

use App\Services\Ledger;
use App\Services\Pixelforge\GenerationSync;
use App\Services\Pixelforge\Pricing;
use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Support\ServiceProvider;

class PixelforgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PixelforgeClient::class, fn () => new PixelforgeClient(
            config('pixelforge.base_url'),
            (string) config('pixelforge.api_key'),
        ));
        $this->app->bind(GenerationSync::class, fn ($app) => new GenerationSync(
            $app->make(Ledger::class),
            (int) config('pixelforge.markup_percent'),
        ));
        $this->app->bind(Pricing::class, fn ($app) => new Pricing(
            $app->make(PixelforgeClient::class)->pricing(),
            (int) config('pixelforge.markup_percent'),
        ));
    }
}
