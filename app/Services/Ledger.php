<?php

namespace App\Services;

use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Database\QueryException;

/**
 * Append-only credit ledger. Every generation step is unique per (generation_id, type),
 * so a duplicate webhook or a retried job can never charge or refund twice.
 */
class Ledger
{
    public function purchase(User $user, int $amountNano): CreditTransaction
    {
        return $user->creditTransactions()->create([
            'type' => CreditTransaction::PURCHASE,
            'amount_nano' => $amountNano,
            'description' => 'Bought credits (demo, no real payment)',
        ]);
    }

    public function hold(Generation $g): void
    {
        $this->once($g, CreditTransaction::HOLD, -$g->max_price_nano, 'Held max price');
    }

    /** Generation succeeded: give back the hold, take the real price. */
    public function settle(Generation $g): void
    {
        $this->once($g, CreditTransaction::RELEASE, $g->max_price_nano, 'Released hold');
        $this->once($g, CreditTransaction::CHARGE, -$g->charge_nano, 'Charged for generation');
    }

    /** Generation failed: free, give back the hold. */
    public function refundHold(Generation $g): void
    {
        $this->once($g, CreditTransaction::RELEASE, $g->max_price_nano, 'Released hold (failed, not charged)');
    }

    private function once(Generation $g, string $type, int $amountNano, string $description): void
    {
        try {
            CreditTransaction::firstOrCreate(
                ['generation_id' => $g->id, 'type' => $type],
                ['user_id' => $g->user_id, 'amount_nano' => $amountNano, 'description' => $description],
            );
        } catch (QueryException $e) {
            // Lost a race on the unique index: the row exists, which is what we want.
            if (! CreditTransaction::where(['generation_id' => $g->id, 'type' => $type])->exists()) {
                throw $e;
            }
        }
    }
}
