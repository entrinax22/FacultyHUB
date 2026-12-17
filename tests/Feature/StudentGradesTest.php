<?php

use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\GradingComponent;
use App\Models\GradingItem;
use App\Models\GradingItemScore;
use App\Models\Module;
use App\Models\ModuleFile;
use App\Models\Semester;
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

test('the final grade waits until every item is released', function () {
    $student = $this->room['student'];
    $component = GradingComponent::where('section_id', $this->section->id)->value('id');
    $scores = collect(['Quiz 1', 'Quiz 2'])->map(function ($name, $order) use ($component, $student) {
        $item = GradingItem::create([
            'section_id' => $this->section->id, 'component_id' => $component,
            'name' => $name, 'max_score' => 10, 'order' => $order, 'is_enabled' => true,
        ]);
        $score = GradingItemScore::create([
            'grading_item_id' => $item->id, 'student_id' => $student->id, 'section_id' => $this->section->id, 'score' => 8,
        ]);
        $score->forceFill(['is_released' => $order === 0])->save();

        return $score;
    });
    $shows = fn ($final) => $this->actingAs($this->room['studentUser'])
        ->get(route('student.grades', F::enc($this->section->id)))
        ->assertInertia(fn (Page $page) => $page
            ->where('weightedTotal', $final === null ? null : fn ($total) => $total !== null)
            ->where('transmutedGrade', $final));

    $shows(null);
    $scores[1]->forceFill(['is_released' => true])->save();
    $shows('2.50');
});

test('students can only find and join classes in the active semester', function () {
    $this->actingAs($this->room['studentUser']);
    Enrollment::query()->delete();
    $join = route('student.self-enroll', F::enc($this->section->id));
    $browse = fn (int $count) => $this->get(route('student.browse'))
        ->assertInertia(fn (Page $page) => $page->has('sections', $count));

    // No active semester: nothing is open.
    Semester::query()->update(['is_active' => false]);
    $browse(0);
    $this->postJson($join)->assertStatus(422);

    // Another semester is active.
    $other = Semester::create(['name' => 'Next', 'school_year' => '2027-2028', 'start_date' => '2027-01-01', 'end_date' => '2027-05-31', 'is_active' => true]);
    $browse(0);
    $this->postJson($join)->assertStatus(422);
    expect(Enrollment::count())->toBe(0);

    $other->update(['is_active' => false]);
    $this->section->semester->update(['is_active' => true]);
    $browse(1);
    $this->postJson($join)->assertCreated();
});

test('module files show their name and size, and home lists modules by week', function () {
    $this->actingAs($this->room['studentUser']);
    Module::query()->delete();

    foreach ([null, 2, 1] as $order => $week) {
        $module = Module::create([
            'section_id' => $this->section->id, 'title' => 'Week '.($week ?? 'none'),
            'week_number' => $week, 'order' => $order, 'is_published' => true,
        ]);
    }

    ModuleFile::create([
        'module_id' => $module->id, 'file_name' => 'Handout.pdf', 'file_path' => 'x.pdf',
        'file_type' => 'application/pdf', 'file_size' => 2048,
    ]);

    $this->get(route('student.module', [F::enc($this->section->id), F::enc($module->id)]))
        ->assertInertia(fn (Page $page) => $page
            ->where('module.files.0.file_name', 'Handout.pdf')
            ->where('module.files.0.file_type', 'application/pdf')
            ->where('module.files.0.size_formatted', '2 KB'));

    $this->get(route('student.dashboard'))->assertInertia(fn (Page $page) => $page
        ->where('newModules.0.title', 'Week 1')
        ->where('newModules.1.title', 'Week 2')
        ->where('newModules.2.title', 'Week none'));
});
