<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\Student;
use App\Models\Submission;
use App\Models\User;
use App\Notifications\StudentActivityNotification;
use Illuminate\Support\Facades\Crypt;

class StudentNotificationService
{
    public function notifySectionStudents(int $sectionId, array $data): void
    {
        User::query()
            ->where('role', 'student')
            ->whereHas('student.enrollments', fn ($query) => $query
                ->where('section_id', $sectionId)
                ->where('status', 'active'))
            ->lazyById(100)
            ->each(fn (User $user) => $user->notify(
                new StudentActivityNotification($data)
            ));
    }

    public function notifyStudents(iterable $studentIds, array $data): void
    {
        $userIds = Student::query()
            ->whereIn('id', collect($studentIds)->unique())
            ->whereNotNull('user_id')
            ->pluck('user_id')
            ->unique();

        $this->notifyUsers($userIds, $data, ['student']);
    }

    public function notifyAssignmentStaff(
        Assignment $assignment,
        Student $student,
        Submission $submission
    ): void {
        $this->notifyStaff($assignment, [
            'type' => 'assignment_submission',
            'title' => 'Assignment submitted',
            'message' => "{$student->first_name} {$student->last_name} submitted {$assignment->title}.",
            'url' => '/submissions/'.Crypt::encryptString((string) $submission->id).'/grade',
        ]);
    }

    /** Links to the assessment page, where the request is approved or declined. */
    public function notifyRetakeRequest(Assignment $assignment, Student $student): void
    {
        $this->notifyStaff($assignment, [
            'type' => 'assignment_submission',
            'title' => 'Retake requested',
            'message' => "{$student->first_name} {$student->last_name} asks to retake {$assignment->title}.",
            'url' => '/assignments/'.Crypt::encryptString((string) $assignment->id),
        ]);
    }

    /** The section's teacher and the admins. */
    private function notifyStaff(Assignment $assignment, array $data): void
    {
        $assignment->loadMissing('section');

        User::query()
            ->where(function ($query) use ($assignment) {
                $query->where('role', 'admin');

                if ($assignment->section?->faculty_id) {
                    $query->orWhere('id', $assignment->section->faculty_id);
                }
            })
            ->whereIn('role', ['admin', 'faculty'])
            ->lazyById(100)
            ->each(fn (User $user) => $user->notify(
                new StudentActivityNotification($data)
            ));
    }

    private function notifyUsers(
        iterable $userIds,
        array $data,
        array $roles
    ): void {
        User::query()
            ->whereKey(collect($userIds)->unique())
            ->whereIn('role', $roles)
            ->get()
            ->each(fn (User $user) => $user->notify(
                new StudentActivityNotification($data)
            ));
    }
}
