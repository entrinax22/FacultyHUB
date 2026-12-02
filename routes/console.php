<?php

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

// Runs through `php artisan schedule:work` (see docker/supervisord.conf).
// onOneServer() keeps a single run per minute if several instances share
// the cache store; the command itself is idempotent (row locks).
Schedule::command('assessments:finalize-expired')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->onOneServer();
