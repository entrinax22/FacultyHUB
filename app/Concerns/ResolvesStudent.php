<?php

namespace App\Concerns;

use App\Models\Student;
use Illuminate\Http\Request;

trait ResolvesStudent
{
    protected function resolveStudent(Request $request): Student
    {
        $user = $request->user();

        if (! $user) {
            abort(403);
        }

        if ($user->student) {
            return $user->student;
        }

        // Auto-link: a teacher may have added the record before the account had one.
        $student = Student::forUser($user);

        if (! $student) {
            abort(403, 'No student profile is linked to this account.');
        }

        $student->linkToUser($user);

        return $student->fresh();
    }
}
