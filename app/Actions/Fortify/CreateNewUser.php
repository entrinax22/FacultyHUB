<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Validate and create a newly registered user.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        Validator::make($input, [
            ...$this->profileRules(),
            'student_no' => ['required', 'string', 'regex:/^\d{4}-\d{5}$/'],
            'password' => $this->passwordRules(),
        ], [
            'student_no.regex' => 'Student ID must be in the format YYYY-NNNNN (e.g. 2020-00015).',
        ])->validate();

        $record = $this->rosterRecord($input['student_no'], $input['email']);

        return DB::transaction(function () use ($input, $record): User {
            $user = User::create([
                'name' => trim($input['first_name'].' '.$input['last_name']),
                'first_name' => $input['first_name'],
                'last_name' => $input['last_name'],
                'email' => $input['email'],
                'password' => $input['password'],
                'role' => 'student',
            ]);

            if ($record) {
                $record->linkToUser($user);

                return $user;
            }

            Student::create([
                'user_id'    => $user->id,
                'student_no' => $input['student_no'],
                'first_name' => $input['first_name'],
                'last_name'  => $input['last_name'],
                'email'      => $user->email,
                'course'     => $input['course'],
                'year_level' => $input['year_level'] ?? 1,
            ]);

            return $user;
        });
    }

    /**
     * The teacher-added record this sign-up may claim: its student ID and
     * email must both match. A partial match is refused.
     */
    private function rosterRecord(string $studentNo, string $email): ?Student
    {
        $byNumber = Student::where('student_no', $studentNo)->first();
        $byEmail = Student::whereRaw('lower(email) = ?', [mb_strtolower($email)])->first();

        if (! $byNumber && ! $byEmail) {
            return null;
        }

        if ($byNumber && $byEmail && $byNumber->is($byEmail) && ! $byNumber->user_id) {
            return $byNumber;
        }

        throw ValidationException::withMessages([
            'student_no' => $byNumber?->user_id
                ? 'This student ID is already registered.'
                : 'This student ID and email do not match our class records. Check both, or ask your teacher.',
        ]);
    }
}
