<?php

namespace App\Http\Controllers\SchoolAdmin;

use App\Http\Controllers\Controller;
use App\Models\SchoolClass;
use App\Services\SchoolSetupDeletionGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use App\Http\Controllers\SchoolAdmin\Concerns\AuthorizesSchoolSetup;

class ClassController extends Controller
{
    use AuthorizesSchoolSetup;

    public function index(): Response
    {
        $this->authorizeSchoolSetup('view');

        $schoolId = $this->getSchoolId();
        $classes = SchoolClass::where('school_id', $schoolId)
            ->withCount(['sections', 'subjects'])
            ->orderBy('numeric_name')
            ->orderBy('name')
            ->get();

        return Inertia::render('SchoolAdmin/Classes/Index', [
            'classes' => $classes,
            'canManage' => $this->canManageSchoolSetup('create')
                && $this->canManageSchoolSetup('edit'),
            'canDelete' => $this->canManageSchoolSetup('delete'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeSchoolSetup('create');

        $data = $request->validate([
            'name'         => [
                'required',
                'string',
                'max:100',
                Rule::unique('classes', 'name')
                    ->where('school_id', $this->getSchoolId())
                    ->whereNull('deleted_at'),
            ],
            'numeric_name' => 'nullable|integer|min:1',
            'capacity'     => 'nullable|integer|min:0',
        ]);

        SchoolClass::create(array_merge($data, ['school_id' => $this->getSchoolId()]));

        return back()->with('success', 'Class created.');
    }

    public function update(Request $request, SchoolClass $class): RedirectResponse
    {
        $this->authorizeSchoolSetup('edit');
        abort_unless((int) $class->school_id === $this->getSchoolId(), 404);

        $data = $request->validate([
            'name'         => [
                'required',
                'string',
                'max:100',
                Rule::unique('classes', 'name')
                    ->where('school_id', $this->getSchoolId())
                    ->whereNull('deleted_at')
                    ->ignore($class->id),
            ],
            'numeric_name' => 'nullable|integer|min:1',
            'capacity'     => 'nullable|integer|min:0',
        ]);

        $class->update($data);

        return back()->with('success', 'Class updated.');
    }

    public function destroy(SchoolClass $class, SchoolSetupDeletionGuard $deletionGuard): RedirectResponse
    {
        $this->authorizeSchoolSetup('delete');
        abort_unless((int) $class->school_id === $this->getSchoolId(), 404);

        if ($deletionGuard->hasDependents('classes', $class)) {
            return back()->with('error', 'This class cannot be deleted while other school records depend on it.');
        }

        $class->delete();

        return back()->with('success', 'Class deleted.');
    }
}
