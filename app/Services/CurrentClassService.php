<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\AttendanceSession;
use App\Models\Module;
use App\Models\Section;
use App\Models\Semester;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Tells the page layout which class the visitor is in, so every class page
 * shows the same cover, tabs and breadcrumbs.
 */
class CurrentClassService
{
    /** How many cover colours the stylesheet defines (.cover-0, .cover-1, …). */
    private const COVERS = 8;

    /** Route name prefix => the tab it belongs to. The first match wins. */
    private const AREAS = [
        'sections.modules.' => 'modules',
        'modules.' => 'modules',
        'sections.assignments.' => 'assignments',
        'assignments.' => 'assignments',
        'submissions.' => 'assignments',
        'attendance.' => 'attendance',
        'sections.class-record' => 'class-record',
        'sections.components' => 'class-record',
        'sections.items' => 'class-record',
        'sections.transmutation' => 'class-record',
        'sections.show' => 'overview',
        'sections.edit' => 'overview',
        'student.section' => 'modules',
        'student.module' => 'modules',
        'student.submissions' => 'assignments',
        'student.grades' => 'grades',
    ];

    /** @return array<string, mixed>|null */
    public function forRequest(Request $request): ?array
    {
        $user = $request->user();
        $area = $this->area((string) $request->route()?->getName());

        if (! $user || ! $area) {
            return null;
        }

        $section = $this->resolveSection($request, (string) $request->route()->getName());

        // Error pages share props too, so a refused visitor must learn nothing.
        if (! $section || ! $this->canSee($user, $section)) {
            return null;
        }

        $section->loadMissing(['subject', 'semester']);

        return [
            ...$this->transform($section),
            'term' => $section->semester
                ? trim($section->semester->name.' '.$section->semester->school_year)
                : null,
            'area' => $area,
        ];
    }

    /** The teacher's classes this semester, for the sidebar. */
    public function taughtBy(?User $user): array
    {
        if (! $user || $user->isStudent()) {
            return [];
        }

        $semester = Semester::getActive();

        return Section::where('faculty_id', $user->id)
            ->when($semester, fn ($query) => $query->where('semester_id', $semester->id))
            ->with('subject')
            ->orderBy('name')
            ->limit(12)
            ->get()
            ->map(fn (Section $section) => $this->transform($section))
            ->all();
    }

    /** The same class keeps the same colour for everyone who opens it. */
    public static function cover(int $sectionId): int
    {
        return $sectionId % self::COVERS;
    }

    private function transform(Section $section): array
    {
        return [
            'id' => Crypt::encryptString((string) $section->id),
            'name' => $section->name,
            'subject_code' => $section->subject?->code,
            'subject_name' => $section->subject?->name,
            'cover' => self::cover($section->id),
        ];
    }

    private function area(string $routeName): ?string
    {
        foreach (self::AREAS as $prefix => $area) {
            if (Str::startsWith($routeName, $prefix)) {
                return $area;
            }
        }

        return null;
    }

    private function resolveSection(Request $request, string $routeName): ?Section
    {
        $route = $request->route();

        if ($route->parameter('sectionId')) {
            return $this->find(Section::class, $route->parameter('sectionId'));
        }

        if ($route->parameter('assignmentId')) {
            return $this->find(Assignment::class, $route->parameter('assignmentId'))?->section;
        }

        $id = $route->parameter('id');

        return match (true) {
            ! $id => null,
            Str::startsWith($routeName, ['sections.', 'student.']) => $this->find(Section::class, $id),
            Str::startsWith($routeName, 'modules.') => $this->find(Module::class, $id)?->section,
            Str::startsWith($routeName, 'assignments.') => $this->find(Assignment::class, $id)?->section,
            Str::startsWith($routeName, 'submissions.') => $this->find(Submission::class, $id)?->assignment?->section,
            Str::startsWith($routeName, 'attendance.') => $this->find(AttendanceSession::class, $id)?->section,
            default => null,
        };
    }

    private function canSee(User $user, Section $section): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        if ($user->isFaculty()) {
            return (int) $section->faculty_id === (int) $user->id;
        }

        return $user->student !== null
            && $section->enrollments()
                ->where('student_id', $user->student->id)
                ->where('status', 'active')
                ->exists();
    }

    /** A bad identifier is the controller's 404 to report, not the layout's. */
    private function find(string $model, string $encryptedId): mixed
    {
        try {
            return $model::query()->find(Crypt::decryptString($encryptedId));
        } catch (\Throwable) {
            return null;
        }
    }
}
