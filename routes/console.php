<?php

use App\Models\Student;
use App\Services\ExamAttemptService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('assessments:finalize-expired', function (ExamAttemptService $attempts) {
    $count = $attempts->finalizeExpired();
    $this->info("Finalized {$count} expired exam attempt(s).");
})->purpose('Submit timed exam attempts whose time has run out (from their saved drafts, if any)');

Artisan::command('students:sync-from-users {--force : Write the changes instead of only listing them}', function () {
    $write = (bool) $this->option('force');
    $changed = 0;
    $skipped = 0;

    Student::query()->whereNotNull('user_id')->with('user')->chunkById(200, function ($students) use ($write, &$changed, &$skipped) {
        foreach ($students as $student) {
            $user = $student->user;

            if (! $user) {
                continue;
            }

            $updates = array_filter([
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'email' => $user->email,
            ], fn ($value, $field) => filled($value) && $student->{$field} !== $value, ARRAY_FILTER_USE_BOTH);

            if (isset($updates['email']) && Student::where('email', $updates['email'])->whereKeyNot($student->id)->exists()) {
                $this->warn("Student #{$student->id}: email {$updates['email']} belongs to another student record; email left unchanged.");
                unset($updates['email']);
                $skipped++;
            }

            if ($updates === []) {
                continue;
            }

            $this->line("Student #{$student->id}: ".implode(', ', array_map(
                fn ($field) => "{$field} \"{$student->{$field}}\" -> \"{$updates[$field]}\"",
                array_keys($updates),
            )));

            if ($write) {
                $student->update($updates);
            }

            $changed++;
        }
    });

    $this->info(($write ? 'Updated' : 'Would update')." {$changed} student record(s); {$skipped} email conflict(s) skipped.");

    if (! $write && $changed > 0) {
        $this->comment('Dry run only. Re-run with --force to apply.');
    }
})->purpose('Copy names and email from linked user accounts onto their student records');

// Runs through `php artisan schedule:work` (see docker/supervisord.conf).
// onOneServer() keeps a single run per minute if several instances share
// the cache store; the command itself is idempotent (row locks).
Schedule::command('assessments:finalize-expired')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->onOneServer();
