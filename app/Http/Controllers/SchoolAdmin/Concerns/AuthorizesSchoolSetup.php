<?php

namespace App\Http\Controllers\SchoolAdmin\Concerns;

trait AuthorizesSchoolSetup
{
    protected function authorizeSchoolSetup(string $action): void
    {
        $user = request()->user();
        $isSuperAdmin = $user?->hasRole('super-admin') ?? false;
        $isAllowedRole = $action === 'view'
            ? $user?->hasAnyRole(['super-admin', 'school-admin', 'principal'])
            : $user?->hasAnyRole(['super-admin', 'school-admin']);
        $hasSchoolContext = $isSuperAdmin
            ? ($action === 'view' || $this->getSchoolId() > 0)
            : (bool) $user?->school_id;
        $hasPermission = $isSuperAdmin || $user?->can("school-setup.{$action}");

        abort_unless(
            $user && $hasSchoolContext && $isAllowedRole && $hasPermission,
            403
        );
    }

    protected function canManageSchoolSetup(string $action): bool
    {
        $user = request()->user();

        if (! $user) {
            return false;
        }

        if ($user->hasRole('super-admin')) {
            return $this->getSchoolId() > 0;
        }

        return $user->can("school-setup.{$action}");
    }
}
