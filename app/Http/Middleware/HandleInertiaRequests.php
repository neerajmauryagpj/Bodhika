<?php

namespace App\Http\Middleware;

use App\Models\PlatformSetting;
use App\Models\School;
use Illuminate\Http\Request;
use Inertia\Middleware;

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
            'auth' => [
                'user' => $request->user() ? [
                    'id'        => $request->user()->id,
                    'name'      => $request->user()->name,
                    'email'     => $request->user()->email,
                    'avatar'    => $request->user()->avatar ?? null,
                    'role'      => $request->user()->roles()->first()?->name ?? null,
                    'school_id' => $request->user()->school_id ?? null,
                ] : null,
            ],
            'schoolContext' => fn () => $request->user()?->hasRole('super-admin')
                ? $this->schoolContext($request)
                : null,
            'flash' => [
                'success' => fn () => session('success'),
                'error'   => fn () => session('error'),
            ],
            'currencySymbol' => fn () => config('currency.symbol', '₹'),
            'faviconUrl' => fn () => once(function () {
                $path = PlatformSetting::get('platform_favicon');
                return $path ? asset('storage/' . $path) : null;
            }),
        ];
    }

    private function schoolContext(Request $request): array
    {
        $schools = School::query()->orderBy('name')->get(['id', 'name', 'status']);
        $activeSchoolId = (int) $request->session()->get('active_school_id', 0);

        if (! $schools->contains('id', $activeSchoolId)) {
            $request->session()->forget('active_school_id');
            $activeSchoolId = 0;
        }

        return [
            'schools' => $schools,
            'activeSchoolId' => $activeSchoolId ?: null,
        ];
    }
}
