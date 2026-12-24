<?php

namespace App\Http\Controllers\SchoolAdmin;

use App\Http\Controllers\Controller;
use App\Models\Holiday;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use App\Http\Controllers\SchoolAdmin\Concerns\AuthorizesSchoolSetup;

class HolidayController extends Controller
{
    use AuthorizesSchoolSetup;

    public function index(): Response
    {
        $this->authorizeSchoolSetup('view');

        return Inertia::render('SchoolAdmin/Holidays/Index', [
            'holidays' => Holiday::orderBy('date')->get(),
            'canManage' => request()->user()->can('school-setup.create')
                && request()->user()->can('school-setup.edit'),
            'canDelete' => request()->user()->can('school-setup.delete'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeSchoolSetup('create');

        $data = $request->validate([
            'name'        => 'required|string|max:150',
            'date'        => [
                'required',
                'date',
                Rule::unique('holidays', 'date')->where('school_id', $request->user()->school_id),
                function (string $attribute, mixed $value, \Closure $fail) use ($request): void {
                    if (
                        Holiday::withoutGlobalScopes()
                            ->where('school_id', $request->user()->school_id)
                            ->whereDate('date', $value)
                            ->exists()
                    ) {
                        $fail('A holiday already exists for this date.');
                    }
                },
            ],
            'description' => 'nullable|string|max:300',
        ]);

        Holiday::create($data);

        return back()->with('success', 'Holiday added.');
    }

    public function update(Request $request, Holiday $holiday): RedirectResponse
    {
        $this->authorizeSchoolSetup('edit');

        $data = $request->validate([
            'name'        => 'required|string|max:150',
            'date'        => [
                'required',
                'date',
                Rule::unique('holidays', 'date')
                    ->where('school_id', $request->user()->school_id)
                    ->ignore($holiday->id),
                function (string $attribute, mixed $value, \Closure $fail) use ($request, $holiday): void {
                    $duplicate = Holiday::withoutGlobalScopes()
                        ->where('school_id', $request->user()->school_id)
                        ->whereDate('date', $value)
                        ->where('id', '!=', $holiday->id)
                        ->exists();

                    if ($duplicate) {
                        $fail('A holiday already exists for this date.');
                    }
                },
            ],
            'description' => 'nullable|string|max:300',
        ]);

        $holiday->update($data);

        return back()->with('success', 'Holiday updated.');
    }

    public function destroy(Holiday $holiday): RedirectResponse
    {
        $this->authorizeSchoolSetup('delete');

        $holiday->delete();

        return back()->with('success', 'Holiday deleted.');
    }
}
