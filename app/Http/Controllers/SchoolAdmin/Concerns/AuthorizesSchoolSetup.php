<?php

namespace App\Http\Controllers\SchoolAdmin\Concerns;

trait AuthorizesSchoolSetup
{
    protected function authorizeSchoolSetup(string $action): void
    {
        $user = request()->user();
        $isAllowedRole = $action === 'view'
            ? $user?->hasAnyRole(['school-admin', 'principal'])
            : $user?->hasRole('school-admin');

        abort_unless(
            $user && $user->school_id && $isAllowedRole && $user->can("school-setup.{$action}"),
            403
        );
    }
}
