<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_admin')->default(false);
        });

        // All money columns are integer nanodollars (1 USD = 1_000_000_000).
        Schema::create('generations', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();          // our id: Idempotency-Key + metadata.local_id
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider_id')->nullable()->unique(); // gen_...
            $table->string('status')->index();              // submitting, queued, processing, succeeded, failed
            $table->text('prompt');
            $table->string('size');
            $table->string('quality');
            $table->json('reference_images');
            $table->json('rates')->nullable();              // fixed by Pixelforge at creation
            $table->unsignedBigInteger('estimate_nano');    // user price, typical
            $table->unsignedBigInteger('max_price_nano');   // user price, worst case (held from balance)
            $table->json('usage')->nullable();
            $table->unsignedBigInteger('provider_cost_nano')->nullable();
            $table->unsignedBigInteger('charge_nano')->nullable();
            $table->text('image_url')->nullable();
            $table->timestamp('image_url_expires_at')->nullable();
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('completed_at')->nullable()->index(); // UTC; Pixelforge bills on this day
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_id')->unique();           // dedupe key
            $table->string('type');
            $table->string('provider_generation_id')->nullable()->index();
            $table->unsignedInteger('delivery_attempt')->nullable();
            $table->json('payload');
            $table->timestamps();
        });

        // Append-only ledger. Balance = SUM(amount_nano).
        Schema::create('credit_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('generation_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type');                         // purchase, hold, release, charge
            $table->bigInteger('amount_nano');
            $table->string('description')->nullable();
            $table->timestamps();
            $table->unique(['generation_id', 'type']);      // each step happens once per generation
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_transactions');
        Schema::dropIfExists('webhook_events');
        Schema::dropIfExists('generations');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('is_admin'));
    }
};
