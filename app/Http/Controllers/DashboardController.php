<?php

namespace App\Http\Controllers;

use App\Models\Activation;
use App\Models\Customer;
use App\Models\License;
use App\Models\LicenseServer;
use App\Models\Product;

class DashboardController extends Controller
{
    public function __invoke()
    {
        $user = auth()->user();
        // Everything on the dashboard is scoped to what the user may see.
        $activeQuery = fn () => License::visibleTo($user)->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', now()));

        $stats = [
            'licenses' => License::visibleTo($user)->count(),
            'active' => $activeQuery()->count(),
            'products' => Product::count(),
            'customers' => Customer::visibleTo($user)->count(),
        ];

        $expiringSoon = License::visibleTo($user)->where('status', 'active')
            ->whereNotNull('expires_at')
            ->whereBetween('expires_at', [now(), now()->addDays(30)])
            ->count();

        $revoked = License::visibleTo($user)->where('status', 'revoked')->count();
        $activations24h = Activation::visibleTo($user)->where('last_seen_at', '>=', now()->subDay())->count();

        $recent = License::visibleTo($user)->with('product', 'customer')->latest()->limit(8)->get();
        $servers = LicenseServer::visibleTo($user)->with('location')->latest()->limit(6)->get();

        // License status distribution (effective status resolved in PHP for portability).
        $dist = License::visibleTo($user)->get(['status', 'expires_at'])
            ->groupBy(fn ($l) => $l->effectiveStatus())->map->count();
        $statusDist = [
            'active' => (int) ($dist['active'] ?? 0),
            'suspended' => (int) ($dist['suspended'] ?? 0),
            'expired' => (int) ($dist['expired'] ?? 0),
            'revoked' => (int) ($dist['revoked'] ?? 0),
        ];
        $distTotal = array_sum($statusDist);

        // 14-day activation trend, bucketed in SQL rather than in PHP. The
        // previous version hydrated every activation in the window into Eloquent
        // models and then filtered that collection once per day; the same shape in
        // monitor-mgr peaked at 344 MB against a 256 MB pool and 500'd the
        // dashboard once the table grew. DATE() is available on both SQLite and
        // MySQL, so the portability the old comment protected still holds.
        // app.timezone is UTC and timestamps are stored in it, so DATE() and
        // startOfDay() agree on day boundaries.
        $since = now()->subDays(13)->startOfDay();
        $buckets = Activation::visibleTo($user)
            ->where('created_at', '>=', $since)
            ->groupBy('day')
            ->selectRaw('DATE(created_at) as day')
            ->selectRaw('COUNT(*) as total')
            ->get()
            ->keyBy('day');

        $activity = collect(range(0, 13))->map(function ($i) use ($buckets) {
            $day = now()->subDays(13 - $i)->startOfDay();

            return [
                'label' => $day->format('M j'),
                'total' => (int) ($buckets->get($day->format('Y-m-d'))->total ?? 0),
            ];
        })->all();

        $windowTotal = (int) array_sum(array_column($activity, 'total'));

        return view('dashboard', compact(
            'stats', 'expiringSoon', 'revoked', 'activations24h', 'recent', 'servers',
            'statusDist', 'distTotal', 'activity', 'windowTotal',
        ));
    }
}
