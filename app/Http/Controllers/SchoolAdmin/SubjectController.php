<?php

namespace App\Http\Controllers\SchoolAdmin;

use App\Http\Controllers\Controller;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Services\SchoolSetupDeletionGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use App\Http\Controllers\SchoolAdmin\Concerns\AuthorizesSchoolSetup;

class SubjectController extends Controller
{
    use AuthorizesSchoolSetup;

    public function index(): Response
    {
        $this->authorizeSchoolSetup('view');

        $schoolId = $this->getSchoolId();
        $subjects = Subject::where('school_id', $schoolId)
            ->with('schoolClass')
            ->orderBy('name')
            ->get();

        $classes = SchoolClass::where('school_id', $schoolId)
            ->orderBy('numeric_name')
            ->orderBy('name')
            ->get(['id', 'name']);

        return Inertia::render('SchoolAdmin/Subjects/Index', [
            'subjects' => $subjects,
            'classes'  => $classes,
            'canManage' => $this->canManageSchoolSetup('create')
                && $this->canManageSchoolSetup('edit'),
            'canDelete' => $this->canManageSchoolSetup('delete'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeSchoolSetup('create');

        $data = $request->validate([
            'class_id'   => [
                'required',
                'integer',
                Rule::exists('classes', 'id')
                    ->where('school_id', $this->getSchoolId())
                    ->whereNull('deleted_at'),
            ],
            'name'       => [
                'required',
                'string',
                'max:150',
                Rule::unique('subjects', 'name')
                    ->whereNull('deleted_at')
                    ->where('school_id', $this->getSchoolId())
                    ->where('class_id', $request->input('class_id')),
            ],
            'code'       => [
                'nullable',
                'string',
                'max:20',
                Rule::unique('subjects', 'code')
                    ->whereNull('deleted_at')
                    ->where('school_id', $this->getSchoolId())
                    ->where('class_id', $request->input('class_id')),
            ],
            'type'       => 'required|in:theory,practical',
            'full_marks' => 'nullable|integer|min:1',
            'pass_marks' => 'nullable|integer|min:1',
        ]);

        Subject::create(array_merge($data, ['school_id' => $this->getSchoolId()]));

        return back()->with('success', 'Subject created.');
    }

    public function update(
        Request $request,
        Subject $subject,
        SchoolSetupDeletionGuard $deletionGuard
    ): RedirectResponse
    {
        $this->authorizeSchoolSetup('edit');
        abort_unless((int) $subject->school_id === $this->getSchoolId(), 404);

        $data = $request->validate([
            'class_id'   => [
                'required',
                'integer',
                Rule::exists('classes', 'id')
                    ->where('school_id', $this->getSchoolId())
                    ->whereNull('deleted_at'),
            ],
            'name'       => [
                'required',
                'string',
                'max:150',
                Rule::unique('subjects', 'name')
                    ->whereNull('deleted_at')
                    ->where('school_id', $this->getSchoolId())
                    ->where('class_id', $request->input('class_id'))
                    ->ignore($subject->id),
            ],
            'code'       => [
                'nullable',
                'string',
                'max:20',
                Rule::unique('subjects', 'code')
                    ->whereNull('deleted_at')
                    ->where('school_id', $this->getSchoolId())
                    ->where('class_id', $request->input('class_id'))
                    ->ignore($subject->id),
            ],
            'type'       => 'required|in:theory,practical',
            'full_marks' => 'nullable|integer|min:1',
            'pass_marks' => 'nullable|integer|min:1',
        ]);

        if (
            (int) $subject->class_id !== (int) $data['class_id']
            && $deletionGuard->hasDependents('subjects', $subject)
        ) {
            return back()->with('error', 'This subject cannot be moved while other school records depend on it.');
        }

        $subject->update($data);

        return back()->with('success', 'Subject updated.');
    }

    public function destroy(Subject $subject, SchoolSetupDeletionGuard $deletionGuard): RedirectResponse
    {
        $this->authorizeSchoolSetup('delete');
        abort_unless((int) $subject->school_id === $this->getSchoolId(), 404);

        if ($deletionGuard->hasDependents('subjects', $subject)) {
            return back()->with('error', 'This subject cannot be deleted while other school records depend on it.');
        }

        $subject->delete();

        return back()->with('success', 'Subject deleted.');
    }
}
