<?php

namespace App\Http\Controllers;

use App\Models\AssessmentSession;
use App\Models\Assignment;
use App\Models\AttendanceSession;
use App\Models\Enrollment;
use App\Models\Module;
use App\Models\Section;
use App\Models\Semester;
use App\Models\Submission;
use App\Services\CurrentClassService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $user = $request->user();

        if ($user->isStudent()) {
            return redirect()->route('student.dashboard');
        }

        if ($user->isAdmin()) {
            return redirect()->route('admin.dashboard');
        }

        $activeSemester = Semester::getActive();

        $sectionQuery = Section::where('faculty_id', $user->id);

        if ($activeSemester) {
            $sectionQuery->where('semester_id', $activeSemester->id);
        }

        $mySections = $sectionQuery->with(['subject', 'semester'])->withCount('enrollments')->get();

        $sectionIds = $mySections->pluck('id');

        $studentCount = $sectionIds->isEmpty()
            ? 0
            : Enrollment::whereIn('section_id', $sectionIds)->distinct()->count('student_id');

        $stats = [
            'sections' => $mySections->count(),
            'students' => $studentCount,
            'modules' => $sectionIds->isEmpty() ? 0 : Module::whereIn('section_id', $sectionIds)->count(),
            'assignments' => $sectionIds->isEmpty() ? 0 : Assignment::whereIn('section_id', $sectionIds)->count(),
        ];

        $attendance = $this->latestAttendance($sectionIds);

        return Inertia::render('Dashboard', [
            'activeSemester' => $activeSemester
                ? ['name' => $activeSemester->name, 'school_year' => $activeSemester->school_year]
                : null,
            'mySections' => $mySections->map(fn (Section $section) => [
                'id' => Crypt::encryptString((string) $section->id),
                'name' => $section->name,
                'schedule' => $section->schedule,
                'enrollments_count' => $section->enrollments_count,
                'subject_code' => $section->subject?->code,
                'subject_name' => $section->subject?->name,
                'cover' => CurrentClassService::cover($section->id),
                'attendance' => $attendance->get($section->id),
            ])->values(),
            'stats' => $stats,
            'toGrade' => $this->toGrade($sectionIds),
            'liveLobbies' => $this->liveLobbies($sectionIds),
            'deadlines' => $this->deadlines($sectionIds),
            'recentSubmissions' => $this->recentSubmissions($sectionIds),
        ]);
    }

    /** Submitted work only: a running attempt is not submitted yet. */
    private function submitted(Builder $query): Builder
    {
        return $query->where(fn ($done) => $done->whereNull('started_at')->orWhereNotNull('finalized_at'));
    }

    /** The newest attendance session of each section, keyed by section id. */
    private function latestAttendance(Collection $sectionIds): Collection
    {
        return AttendanceSession::whereIn('section_id', $sectionIds)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get(['id', 'section_id', 'date'])
            ->unique('section_id')
            ->loadCount([
                'records',
                'records as attended_count' => fn ($query) => $query->whereIn('status', ['present', 'late']),
            ])
            ->toBase()
            ->mapWithKeys(fn (AttendanceSession $session) => [$session->section_id => [
                'id' => Crypt::encryptString((string) $session->id),
                'date' => $session->date->toDateString(),
                'attended' => $session->attended_count,
                'total' => $session->records_count,
            ]]);
    }

    /** Published work that is still open, nearest deadline first. */
    private function deadlines(Collection $sectionIds): Collection
    {
        return Assignment::whereIn('section_id', $sectionIds)
            ->where('is_published', true)
            ->where('due_date', '>=', now())
            ->withCount(['submissions as submitted_count' => fn (Builder $query) => $this->submitted($query)])
            ->with(['section' => fn ($query) => $query->withCount('enrollments')])
            ->orderBy('due_date')
            ->limit(5)
            ->get()
            ->map(fn (Assignment $assignment) => [
                'id' => Crypt::encryptString((string) $assignment->id),
                'title' => $assignment->title,
                'due_date' => $assignment->due_date->toIso8601String(),
                'submitted_count' => $assignment->submitted_count,
                'students_count' => $assignment->section->enrollments_count,
                'section_name' => $assignment->section->name,
                'cover' => CurrentClassService::cover($assignment->section_id),
            ]);
    }

    private function recentSubmissions(Collection $sectionIds): Collection
    {
        return $this->submitted(Submission::query())
            ->whereHas('assignment', fn ($query) => $query->whereIn('section_id', $sectionIds))
            ->with(['student', 'assignment.section'])
            ->orderByDesc('submitted_at')
            ->limit(5)
            ->get()
            ->map(fn (Submission $submission) => [
                'id' => Crypt::encryptString((string) $submission->id),
                'student' => trim("{$submission->student?->first_name} {$submission->student?->last_name}"),
                'title' => $submission->assignment->title,
                'section_name' => $submission->assignment->section?->name,
                'submitted_at' => $submission->submitted_at?->toIso8601String(),
            ]);
    }

    /** Assignments with submitted work the teacher has not approved yet. */
    private function toGrade(Collection $sectionIds): Collection
    {
        // A running attempt is not submitted work yet.
        $waiting = fn ($query) => $query
            ->where('status', '!=', 'approved')
            ->where(fn ($done) => $done->whereNull('started_at')->orWhereNotNull('finalized_at'));

        return Assignment::whereIn('section_id', $sectionIds)
            ->whereHas('submissions', $waiting)
            ->withCount(['submissions as waiting_count' => $waiting])
            ->with('section.subject')
            ->orderByDesc('waiting_count')
            ->limit(6)
            ->get()
            ->map(fn (Assignment $assignment) => [
                'id' => Crypt::encryptString((string) $assignment->id),
                'title' => $assignment->title,
                'waiting_count' => $assignment->waiting_count,
                'section_name' => $assignment->section?->name,
                'subject_code' => $assignment->section?->subject?->code,
                'cover' => CurrentClassService::cover($assignment->section_id),
            ]);
    }

    /** Exams running right now. */
    private function liveLobbies(Collection $sectionIds): Collection
    {
        return AssessmentSession::inState(AssessmentSession::RUNNING)
            ->whereHas('assignment', fn ($query) => $query->whereIn('section_id', $sectionIds))
            ->with('assignment.section')
            ->withCount('participants')
            ->orderBy('ends_at')
            ->limit(6)
            ->get()
            ->map(fn (AssessmentSession $lobby) => [
                'id' => Crypt::encryptString((string) $lobby->id),
                'number' => $lobby->number,
                'assignment_id' => Crypt::encryptString((string) $lobby->assignment_id),
                'title' => $lobby->assignment->title,
                'section_name' => $lobby->assignment->section?->name,
                'participants_count' => $lobby->participants_count,
                'ends_at' => $lobby->ends_at?->toIso8601String(),
                'cover' => CurrentClassService::cover($lobby->assignment->section_id),
            ]);
    }
}
