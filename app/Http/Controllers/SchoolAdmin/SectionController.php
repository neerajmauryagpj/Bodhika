<?php

namespace App\Http\Controllers\SchoolAdmin;

use App\Http\Controllers\Controller;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Services\SchoolSetupDeletionGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use App\Http\Controllers\SchoolAdmin\Concerns\AuthorizesSchoolSetup;

class SectionController extends Controller
{
    use AuthorizesSchoolSetup;

    public function index(): Response
    {
        $this->authorizeSchoolSetup('view');

        $classes = SchoolClass::where('school_id', $this->getSchoolId())
            ->with(['sections' => fn ($q) => $q->orderBy('name')])
            ->orderBy('numeric_name')
            ->orderBy('name')
            ->get();

        return Inertia::render('SchoolAdmin/Sections/Index', [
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
            'class_id' => [
                'required',
                'integer',
                Rule::exists('classes', 'id')
                    ->where('school_id', $this->getSchoolId())
                    ->whereNull('deleted_at'),
            ],
            'name'     => [
                'required',
                'string',
                'max:100',
                Rule::unique('sections', 'name')
                    ->whereNull('deleted_at')
                    ->where('school_id', $this->getSchoolId())
                    ->where('class_id', $request->input('class_id')),
            ],
            'capacity' => 'nullable|integer|min:0',
        ]);

        Section::create(array_merge($data, ['school_id' => $this->getSchoolId()]));

        return back()->with('success', 'Section created.');
    }

    public function update(
        Request $request,
        Section $section,
        SchoolSetupDeletionGuard $deletionGuard
    ): RedirectResponse
    {
        $this->authorizeSchoolSetup('edit');
        abort_unless((int) $section->school_id === $this->getSchoolId(), 404);

        $data = $request->validate([
            'class_id' => [
                'required',
                'integer',
                Rule::exists('classes', 'id')
                    ->where('school_id', $this->getSchoolId())
                    ->whereNull('deleted_at'),
            ],
            'name'     => [
                'required',
                'string',
                'max:100',
                Rule::unique('sections', 'name')
                    ->whereNull('deleted_at')
                    ->where('school_id', $this->getSchoolId())
                    ->where('class_id', $request->input('class_id'))
                    ->ignore($section->id),
            ],
            'capacity' => 'nullable|integer|min:0',
        ]);

        if (
            (int) $section->class_id !== (int) $data['class_id']
            && $deletionGuard->hasDependents('sections', $section)
        ) {
            return back()->with('error', 'This section cannot be moved while other school records depend on it.');
        }

        $section->update($data);

        return back()->with('success', 'Section updated.');
    }

    public function destroy(Section $section, SchoolSetupDeletionGuard $deletionGuard): RedirectResponse
    {
        $this->authorizeSchoolSetup('delete');
        abort_unless((int) $section->school_id === $this->getSchoolId(), 404);

        if ($deletionGuard->hasDependents('sections', $section)) {
            return back()->with('error', 'This section cannot be deleted while other school records depend on it.');
        }

        $section->delete();

        return back()->with('success', 'Section deleted.');
    }
}
