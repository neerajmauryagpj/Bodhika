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
            'holidays' => Holiday::where('school_id', $this->getSchoolId())->orderBy('date')->get(),
            'canManage' => $this->canManageSchoolSetup('create')
                && $this->canManageSchoolSetup('edit'),
            'canDelete' => $this->canManageSchoolSetup('delete'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeSchoolSetup('create');
        $schoolId = $this->getSchoolId();

        $data = $request->validate([
            'name'        => 'required|string|max:150',
            'date'        => [
                'required',
                'date',
                Rule::unique('holidays', 'date')->where('school_id', $schoolId),
                function (string $attribute, mixed $value, \Closure $fail) use ($schoolId): void {
                    if (
                        Holiday::withoutGlobalScopes()
                            ->where('school_id', $schoolId)
                            ->whereDate('date', $value)
                            ->exists()
                    ) {
                        $fail('A holiday already exists for this date.');
                    }
                },
            ],
            'description' => 'nullable|string|max:300',
        ]);

        Holiday::create(array_merge($data, ['school_id' => $schoolId]));

        return back()->with('success', 'Holiday added.');
    }

    public function update(Request $request, Holiday $holiday): RedirectResponse
    {
        $this->authorizeSchoolSetup('edit');
        abort_unless((int) $holiday->school_id === $this->getSchoolId(), 404);
        $schoolId = $this->getSchoolId();

        $data = $request->validate([
            'name'        => 'required|string|max:150',
            'date'        => [
                'required',
                'date',
                Rule::unique('holidays', 'date')
                    ->where('school_id', $schoolId)
                    ->ignore($holiday->id),
                function (string $attribute, mixed $value, \Closure $fail) use ($schoolId, $holiday): void {
                    $duplicate = Holiday::withoutGlobalScopes()
                        ->where('school_id', $schoolId)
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
        abort_unless((int) $holiday->school_id === $this->getSchoolId(), 404);

        $holiday->delete();

        return back()->with('success', 'Holiday deleted.');
    }
}
