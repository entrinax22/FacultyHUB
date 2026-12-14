<?php

namespace App\Http\Controllers\Auth;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Http\Controllers\Controller;
use App\Models\Student;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Lets a student who mistyped their email at sign-up fix it from the
 * verification page.
 */
class CorrectEmailController extends Controller
{
    use PasswordValidationRules, ProfileValidationRules;

    public function __invoke(Request $request): RedirectResponse
    {
        $user = $request->user();

        abort_unless($user->isStudent() && ! $user->hasVerifiedEmail(), 403);

        $student = $user->student;

        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);

        $validated = $request->validate([
            'email' => [
                ...$this->emailRules($user->id),
                Rule::unique(Student::class, 'email')->ignore($student?->id),
            ],
            'current_password' => $this->currentPasswordRules(),
        ]);

        // A record with class history may have been added by a teacher; moving
        // it to another address is for the teacher or an admin to decide.
        if ($student?->enrollments()->exists()) {
            throw ValidationException::withMessages([
                'email' => __('Your account already has class records. Ask your teacher or an administrator to change the email.'),
            ]);
        }

        DB::transaction(function () use ($user, $student, $validated): void {
            $user->forceFill(['email' => $validated['email']])->save();
            $student?->linkToUser($user);
        });

        try {
            $user->sendEmailVerificationNotification();
        } catch (Throwable $e) {
            report($e);

            return back()->with('status', 'verification-link-failed');
        }

        return back()->with('status', 'verification-link-sent');
    }
}
