<?php

namespace App\Services;

use App\Models\Announcement;
use App\Models\Exam;
use App\Models\FeeStructure;
use App\Models\Homework;
use App\Models\LessonPlan;
use App\Models\Mark;
use App\Models\OnlineClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Syllabus;
use App\Models\Timetable;
use Illuminate\Database\Eloquent\Model;

class SchoolSetupDeletionGuard
{
    private const DEPENDENTS = [
        'classes' => [
            [Section::class, 'class_id'],
            [Subject::class, 'class_id'],
            [Student::class, 'class_id'],
            [Timetable::class, 'class_id'],
            [Exam::class, 'class_id'],
            [FeeStructure::class, 'class_id'],
            [Announcement::class, 'class_id'],
            [Homework::class, 'class_id'],
            [LessonPlan::class, 'class_id'],
            [Syllabus::class, 'class_id'],
            [OnlineClass::class, 'class_id'],
        ],
        'sections' => [
            [Student::class, 'section_id'],
            [Timetable::class, 'section_id'],
        ],
        'subjects' => [
            [Timetable::class, 'subject_id'],
            [Mark::class, 'subject_id'],
            [Homework::class, 'subject_id'],
            [LessonPlan::class, 'subject_id'],
            [Syllabus::class, 'subject_id'],
            [OnlineClass::class, 'subject_id'],
        ],
    ];

    public function hasDependents(string $resource, Model $record): bool
    {
        foreach (self::DEPENDENTS[$resource] ?? [] as [$model, $foreignKey]) {
            if ($model::withoutGlobalScopes()->where($foreignKey, $record->getKey())->exists()) {
                return true;
            }
        }

        return false;
    }
}
