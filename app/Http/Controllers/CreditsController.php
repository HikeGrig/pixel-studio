<?php

namespace App\Http\Controllers;

use App\Services\Ledger;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CreditsController extends Controller
{
    public const PACKS_USD = [1, 5, 10];

    /** Fake purchase: no payment, just adds credits. */
    public function store(Request $request, Ledger $ledger): RedirectResponse
    {
        $data = $request->validate(['usd' => ['required', 'integer', 'in:'.implode(',', self::PACKS_USD)]]);
        $ledger->purchase($request->user(), $data['usd'] * Money::NANO_PER_USD);

        return back();
    }
}
