<?php

namespace App\Http\Controllers;

use App\Models\Generation;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PixelforgeException;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Operators' view: what users were charged, what Pixelforge charged us, and profit,
 * per UTC day (the day a generation completed, which is how Pixelforge bills) and per user.
 * Provider costs per day are compared with GET /v1/usage.
 */
class AdminReportController extends Controller
{
    public function __invoke(Request $request, PixelforgeClient $client): Response
    {
        abort_unless($request->user()->isAdmin(), 403);

        $end = Carbon::parse($request->query('end', now('UTC')->toDateString()), 'UTC');
        $start = Carbon::parse($request->query('start', $end->copy()->subDays(13)->toDateString()), 'UTC');
        if ($start->diffInDays($end) > 91) {
            $start = $end->copy()->subDays(91);
        }

        $rows = Generation::query()
            ->join('users', 'users.id', '=', 'generations.user_id')
            ->where('generations.status', Generation::SUCCEEDED)
            ->whereBetween('generations.completed_at', [$start->copy()->startOfDay(), $end->copy()->endOfDay()])
            ->groupBy('day', 'users.id', 'users.name', 'users.email')
            ->orderByDesc('day')->orderBy('users.name')
            ->get([
                DB::raw('DATE(generations.completed_at) as day'),
                'users.id as user_id', 'users.name', 'users.email',
                DB::raw('COUNT(*) as generations'),
                DB::raw('SUM(generations.charge_nano) as charged'),
                DB::raw('SUM(generations.provider_cost_nano) as provider'),
            ]);

        $byDay = [];
        foreach ($rows as $r) {
            $day = (string) $r->day;
            $byDay[$day] ??= ['date' => $day, 'generations' => 0, 'charged' => 0, 'provider' => 0, 'users' => []];
            $byDay[$day]['generations'] += (int) $r->generations;
            $byDay[$day]['charged'] += (int) $r->charged;
            $byDay[$day]['provider'] += (int) $r->provider;
            $byDay[$day]['users'][] = [
                'name' => $r->name, 'email' => $r->email, 'generations' => (int) $r->generations,
                'charged' => Money::nanoToUsd((int) $r->charged),
                'provider' => Money::nanoToUsd((int) $r->provider),
                'profit' => Money::nanoToUsd((int) $r->charged - (int) $r->provider),
            ];
        }

        $usageError = null;
        $usage = [];
        try {
            foreach ($client->usage($start->toDateString(), $end->toDateString())['data'] as $d) {
                $usage[$d['date']] = $d;
            }
        } catch (PixelforgeException $e) {
            $usageError = $e->getMessage();
        }

        $days = [];
        for ($d = $end->copy(); $d->gte($start); $d->subDay()) {
            $key = $d->toDateString();
            $ours = $byDay[$key] ?? ['generations' => 0, 'charged' => 0, 'provider' => 0, 'users' => []];
            $theirs = $usage[$key] ?? null;
            $theirsNano = $theirs ? Money::usdToNano($theirs['cost_usd']) : null;
            if ($ours['generations'] === 0 && ! ($theirs['generations'] ?? 0)) {
                continue;
            }
            $days[] = [
                'date' => $key,
                'generations' => $ours['generations'],
                'charged' => Money::nanoToUsd($ours['charged']),
                'provider' => Money::nanoToUsd($ours['provider']),
                'profit' => Money::nanoToUsd($ours['charged'] - $ours['provider']),
                'pixelforge_generations' => $theirs['generations'] ?? null,
                'pixelforge_cost' => $theirs['cost_usd'] ?? null,
                'matches' => $theirsNano === null ? null : $theirsNano === $ours['provider'],
                'users' => $ours['users'],
            ];
        }

        $tCharged = array_sum(array_column($byDay, 'charged'));
        $tProvider = array_sum(array_column($byDay, 'provider'));

        return Inertia::render('Admin/Report', [
            'start' => $start->toDateString(),
            'end' => $end->toDateString(),
            'days' => $days,
            'totals' => [
                'charged' => Money::nanoToUsd($tCharged),
                'provider' => Money::nanoToUsd($tProvider),
                'profit' => Money::nanoToUsd($tCharged - $tProvider),
            ],
            'usageError' => $usageError,
        ]);
    }
}
