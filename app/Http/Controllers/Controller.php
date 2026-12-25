<?php

namespace App\Http\Controllers;

abstract class Controller
{
    /**
     * Return the active school for the current user.
     * Super-admins must explicitly select a school before managing its data.
     */
    protected function getSchoolId(): int
    {
        $user = auth()->user();

        if (! $user) {
            return 0;
        }

        $schoolId = $user->hasRole('super-admin')
            ? session('active_school_id')
            : $user->school_id;

        return (int) $schoolId;
    }
}
