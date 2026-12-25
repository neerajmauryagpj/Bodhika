<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\School;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SchoolContextController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'school_id' => [
                'nullable',
                'integer',
                Rule::exists('schools', 'id')->whereNull('deleted_at'),
            ],
        ]);

        $schoolId = $data['school_id'] ?? null;

        if ($schoolId === null) {
            $request->session()->forget('active_school_id');
        } else {
            $request->session()->put('active_school_id', (int) $schoolId);
        }

        return back()->with('success', 'Active school updated.');
    }
}
