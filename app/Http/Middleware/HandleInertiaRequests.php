<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user(),
            ],
            'wooRetired' => (bool) config('services.woocommerce.retired'),
            'pendingOrders' => fn () => $request->user() ? \App\Models\Order::pendingFulfillmentByPlatform() + [
                'claimsOpen' => \App\Models\MlClaim::where('status', 'opened')->count(),
                'claimsAction' => \App\Models\MlClaim::where('status', 'opened')->where('needs_action', true)->count(),
            ] : null,
            'flash' => [
                'success' => $request->session()->get('success'),
                'error'   => $request->session()->get('error'),
                'warning' => $request->session()->get('warning'),
            ],
        ];
    }
}
