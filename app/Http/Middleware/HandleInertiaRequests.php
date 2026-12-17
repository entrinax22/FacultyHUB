<?php

namespace App\Http\Middleware;

use App\Services\CurrentClassService;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Illuminate\Support\Facades\Crypt;
class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user()
                    ? [
                        'id' => Crypt::encryptString(
                            (string) $request->user()->id
                        ),
                        'name' => $request->user()->name,
                        'first_name' => $request->user()->first_name,
                        'middle_name' => $request->user()->middle_name,
                        'last_name' => $request->user()->last_name,
                        'email' => $request->user()->email,
                        'role' => $request->user()->role,
                        'email_verified_at' => $request->user()->email_verified_at,
                    ]
                    : null,

                'role' => $request->user()?->role,

                'needs_email_verification' => $request->user()
                    ? ! $request->user()->hasVerifiedEmail()
                    : false,

                // Stable, non-reversible namespace for this user's in-browser
                // assessment backups (cleared on logout or user change).
                'backup_owner' => $request->user()
                    ? substr(hash_hmac('sha256', 'backup-owner:'.$request->user()->id, (string) config('app.key')), 0, 24)
                    : null,
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'currentClass' => fn () => app(CurrentClassService::class)->forRequest($request),
            'taughtClasses' => fn () => app(CurrentClassService::class)->taughtBy($request->user()),
            'flash' => [
                'success' => session('success'),
                'error' => session('error'),
                'warning' => session('warning')
            ],
        ];
    }
}
