<?php

use App\Models\Grade;
use App\Models\GradingComponent;
use App\Models\GradingItem;
use App\Models\GradingItemScore;
use App\Models\Submission;
use App\Models\TransmutationScale;
use Inertia\Testing\AssertableInertia as Page;
use Tests\Support\AssessmentFixtures as F;

beforeEach(function () {
    $this->room = F::classroom('AF');
    $this->section = $this->room['section'];
});

test('decimal averages use the highest row they reach', function (float $score, string $grade) {
    expect(TransmutationScale::transmute($score, $this->section->id))->toBe($grade);
})->with([
    [100, '1.00'], [96.5, '1.25'], [90.5, '1.75'], [75, '3.00'], [75.5, '3.00'], [74.99, '5.00'], [0, '5.00'],
]);

test('a custom scale has no gaps between its rows either', function () {
    foreach ([[0, 49, 'F'], [50, 79, 'P'], [80, 100, 'H']] as [$min, $max, $grade]) {
        TransmutationScale::create(['section_id' => $this->section->id, 'min_score' => $min, 'max_score' => $max, 'grade' => $grade]);
    }

    expect(TransmutationScale::transmute(79.5, $this->section->id))->toBe('P')
        ->and(TransmutationScale::transmute(80, $this->section->id))->toBe('H')
        ->and(TransmutationScale::transmute(49.99, $this->section->id))->toBe('F');
});

test('my grades shows a released assessment score unless the teacher entered another', function () {
    $student = $this->room['student'];
    $quiz = F::legacyMcq($this->section);
    $item = GradingItem::create([
        'section_id' => $this->section->id, 'component_id' => GradingComponent::where('section_id', $this->section->id)->value('id'),
        'assignment_id' => $quiz->id, 'name' => 'Quiz', 'max_score' => 10, 'order' => 1, 'is_enabled' => true,
    ]);
    $submission = Submission::create(['assignment_id' => $quiz->id, 'student_id' => $student->id, 'status' => 'approved', 'submitted_at' => now()]);
    $grade = Grade::create([
        'submission_id' => $submission->id, 'student_id' => $student->id, 'section_id' => $this->section->id,
        'assignment_id' => $quiz->id, 'raw_score' => 9.05, 'max_score' => 10, 'is_released' => false,
    ]);
    $shows = fn ($score, $final) => $this->actingAs($this->room['studentUser'])
        ->get(route('student.grades', F::enc($this->section->id)))
        ->assertInertia(fn (Page $page) => $page
            ->where('components.0.items.0.score', $score)
            ->where('components.0.items.0.is_released', $score !== null)
            ->where('transmutedGrade', $final));

    $shows(null, null);
    $grade->update(['is_released' => true]);
    $shows(fn ($score) => (float) $score === 9.05, '1.75');

    $manual = GradingItemScore::create([
        'grading_item_id' => $item->id, 'student_id' => $student->id, 'section_id' => $this->section->id, 'score' => 8, 'is_released' => false,
    ]);
    $shows(null, null);
    $manual->forceFill(['is_released' => true])->save();
    $shows(fn ($score) => (float) $score === 8.0, '2.50');
});
