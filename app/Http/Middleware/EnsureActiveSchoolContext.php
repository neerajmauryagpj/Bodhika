<?php

namespace App\Http\Middleware;

use App\Models\School;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveSchoolContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user?->hasRole('super-admin')) {
            return $next($request);
        }

        $schoolId = $request->session()->get('active_school_id');

        if ($schoolId && School::query()->whereKey($schoolId)->exists()) {
            return $next($request);
        }

        $request->session()->forget('active_school_id');

        if (! $request->isMethodSafe()) {
            return redirect()
                ->route('super-admin.dashboard')
                ->with('error', 'Select a school before changing school data.');
        }

        return $next($request);
    }
}
