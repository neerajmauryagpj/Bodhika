<?php

namespace App\Traits;

use App\Models\School;
use App\Scopes\SchoolScope;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Apply to every school-scoped model.
 * Automatically:
 *   - Adds a global WHERE school_id = ? scope
 *   - Sets school_id on create from the user's school or active super-admin context
 *   - Provides a ->school() relation
 */
trait BelongsToSchool
{
    public static function bootBelongsToSchool(): void
    {
        static::addGlobalScope(new SchoolScope());

        static::creating(function ($model) {
            if (empty($model->school_id) && auth()->check()) {
                $user = auth()->user();
                $model->school_id = $user->hasRole('super-admin')
                    ? session('active_school_id')
                    : $user->school_id;
            }
        });
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }
}
