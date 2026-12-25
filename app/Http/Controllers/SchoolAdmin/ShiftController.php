<?php

namespace App\Http\Controllers\SchoolAdmin;

use App\Http\Controllers\Controller;
use App\Models\Shift;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use App\Http\Controllers\SchoolAdmin\Concerns\AuthorizesSchoolSetup;

class ShiftController extends Controller
{
    use AuthorizesSchoolSetup;

    public function index(): Response
    {
        $this->authorizeSchoolSetup('view');

        return Inertia::render('SchoolAdmin/Shifts/Index', [
            'shifts' => Shift::where('school_id', $this->getSchoolId())->orderBy('start_time')->get(),
            'canManage' => $this->canManageSchoolSetup('create')
                && $this->canManageSchoolSetup('edit'),
            'canDelete' => $this->canManageSchoolSetup('delete'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeSchoolSetup('create');

        $data = $request->validate([
            'name'       => [
                'required',
                'string',
                'max:100',
                Rule::unique('shifts', 'name')
                    ->whereNull('deleted_at')
                    ->where('school_id', $this->getSchoolId()),
            ],
            'start_time' => 'required|date_format:H:i',
            'end_time'   => 'required|date_format:H:i|after_or_equal:start_time',
        ]);

        Shift::create(array_merge($data, ['school_id' => $this->getSchoolId()]));

        return back()->with('success', 'Shift created.');
    }

    public function update(Request $request, Shift $shift): RedirectResponse
    {
        $this->authorizeSchoolSetup('edit');
        abort_unless((int) $shift->school_id === $this->getSchoolId(), 404);

        $data = $request->validate([
            'name'       => [
                'required',
                'string',
                'max:100',
                Rule::unique('shifts', 'name')
                    ->whereNull('deleted_at')
                    ->where('school_id', $this->getSchoolId())
                    ->ignore($shift->id),
            ],
            'start_time' => 'required|date_format:H:i',
            'end_time'   => 'required|date_format:H:i|after_or_equal:start_time',
        ]);

        $shift->update($data);

        return back()->with('success', 'Shift updated.');
    }

    public function destroy(Shift $shift): RedirectResponse
    {
        $this->authorizeSchoolSetup('delete');
        abort_unless((int) $shift->school_id === $this->getSchoolId(), 404);

        $shift->delete();

        return back()->with('success', 'Shift deleted.');
    }
}
