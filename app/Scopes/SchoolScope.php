<?php

namespace App\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class SchoolScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (! auth()->check()) {
            return;
        }

        $user = auth()->user();
        $schoolId = $user->hasRole('super-admin')
            ? session('active_school_id')
            : $user->school_id;

        if ($schoolId) {
            $builder->where($model->getTable() . '.school_id', $schoolId);
        } else {
            $builder->whereRaw('1 = 0');
        }
    }
}
