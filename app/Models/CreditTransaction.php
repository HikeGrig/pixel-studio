<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CreditTransaction extends Model
{
    public const PURCHASE = 'purchase';
    public const HOLD = 'hold';        // -max price when a generation is submitted
    public const RELEASE = 'release';  // +max price when it finishes (either way)
    public const CHARGE = 'charge';    // -actual price when it succeeds

    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount_nano' => 'integer'];
    }
}
