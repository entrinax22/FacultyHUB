<?php

use App\Models\Assignment;
use App\Models\Student;
use App\Models\Submission;
use Database\Seeders\ExamDemoSeeder;
use Tests\Support\AssessmentFixtures as F;

test('the exam demo can be reset without touching other data', function () {
    $other = F::classroom('KEEP');
    F::legacyMcq($other['section']);

    $this->seed(ExamDemoSeeder::class);
    $this->seed(ExamDemoSeeder::class);

    $of = fn (string $email) => Submission::where('student_id', Student::where('email', $email)->sole()->id)->first();
    expect(Assignment::count())->toBe(4)
        ->and($other['student']->fresh())->not->toBeNull()
        ->and($of('ana@demo.test')->isInProgress())->toBeTrue()
        ->and($of('ben@demo.test')->closedReason())->toBe('time_expired_using_saved_draft')
        ->and($of('carla@demo.test')->retakeStatus())->toBe('pending')
        ->and($of('dan@demo.test'))->toBeNull();
});
