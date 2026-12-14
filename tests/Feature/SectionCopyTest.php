<?php

use App\Models\Assignment;
use App\Models\Section;
use App\Models\Semester;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;

function copyFaculty(): User
{
    return User::factory()->create(['role' => 'faculty']);
}

function copySection(User $faculty, string $name): Section
{
    $semester = Semester::firstOrCreate(
        ['name' => '1st Semester'],
        ['school_year' => '2026-2027', 'start_date' => '2026-08-01', 'end_date' => '2026-12-31', 'is_active' => true],
    );
    $subject = Subject::firstOrCreate(['code' => 'IT101'], ['name' => 'Computing', 'units' => 3]);

    return Section::create([
        'name' => $name,
        'semester_id' => $semester->id,
        'subject_id' => $subject->id,
        'faculty_id' => $faculty->id,
    ]);
}

function addComponent(Section $section, string $name, float $weight, ?string $period = 'midterm'): void
{
    $section->gradingComponents()->create([
        'name' => $name,
        'weight_percentage' => $weight,
        'max_score' => 100,
        'period' => $period,
        'order' => 1,
    ]);
}

function sectionKey(Section $section): string
{
    return Crypt::encryptString((string) $section->id);
}

test('copying a grading setup only adds what is missing and stays within 100%', function () {
    $faculty = copyFaculty();
    $source = copySection($faculty, 'A');
    $target = copySection($faculty, 'B');

    addComponent($source, 'Quizzes', 30);
    addComponent($source, 'Exam', 50);
    addComponent($source, 'Project', 20);
    addComponent($target, 'quizzes ', 10);
    addComponent($target, 'Recitation', 40);

    $this->actingAs($faculty)
        ->postJson(route('sections.components.copy', sectionKey($source)), ['section_ids' => [sectionKey($target)]])
        ->assertOk()
        ->assertJsonPath('data.0.existing', ['Quizzes (midterm)'])
        ->assertJsonPath('data.0.added', ['Exam (midterm)'])
        ->assertJsonPath('data.0.over_limit', ['Project (midterm)']);

    expect($target->gradingComponents()->count())->toBe(3)
        ->and((float) $target->gradingComponents()->where('name', 'quizzes ')->value('weight_percentage'))->toBe(10.0);
});

test('a teacher cannot copy into or out of another teacher section', function () {
    $faculty = copyFaculty();
    $mine = copySection($faculty, 'A');
    $theirs = copySection(copyFaculty(), 'B');
    addComponent($mine, 'Quizzes', 30);
    addComponent($theirs, 'Exam', 30);

    $this->actingAs($faculty);

    $this->postJson(route('sections.components.copy', sectionKey($mine)), ['section_ids' => [sectionKey($theirs)]])
        ->assertForbidden();
    $this->postJson(route('sections.components.copy', sectionKey($theirs)), ['section_ids' => [sectionKey($mine)]])
        ->assertForbidden();

    expect($theirs->gradingComponents()->count())->toBe(1)
        ->and($mine->gradingComponents()->count())->toBe(1);
});

function quizWithQuestion(Section $section): Assignment
{
    addComponent($section, 'Quizzes', 30);
    $section->modules()->create(['title' => 'Week 1', 'order' => 1]);

    $assignment = $section->assignments()->create([
        'component_id' => $section->gradingComponents()->value('id'),
        'module_id' => $section->modules()->value('id'),
        'title' => 'Quiz 1',
        'period' => 'midterm',
        'category' => 'quiz',
        'instructions' => '<p>Answer all.</p>',
        'type' => 'mcq',
        'max_score' => 5,
        'due_date' => now()->addWeek(),
        'is_published' => true,
    ]);
    $question = $assignment->questions()->create(['question' => '2+2?', 'type' => 'multiple_choice', 'order' => 1, 'points' => 5]);
    $question->choices()->create(['choice_text' => '4', 'is_correct' => true, 'order' => 1]);
    $question->choices()->create(['choice_text' => '5', 'is_correct' => false, 'order' => 2]);
    $assignment->syncGradingItem();

    return $assignment;
}

function copyQuiz(Assignment $assignment, Section $target, array $overrides = [])
{
    return test()->postJson(route('assignments.copy', Crypt::encryptString((string) $assignment->id)), [
        'section_ids' => [sectionKey($target)],
        'create_component' => true,
        ...$overrides,
    ]);
}

test('an assignment is copied as a draft with its questions and class record column', function () {
    $faculty = copyFaculty();
    $source = copySection($faculty, 'A');
    $target = copySection($faculty, 'B');
    $assignment = quizWithQuestion($source);
    $target->modules()->create(['title' => 'Week 1', 'order' => 1]);
    $this->actingAs($faculty);

    copyQuiz($assignment, $target, ['due_date' => '2027-01-15 17:00'])
        ->assertOk()
        ->assertJsonPath('data.0.status', 'copied')
        ->assertJsonPath('data.0.component', 'added');

    $copy = $target->assignments()->with('questions.choices')->firstOrFail();

    expect($copy->is_published)->toBeFalse()
        ->and($copy->due_date->format('Y-m-d H:i'))->toBe('2027-01-15 17:00')
        ->and($copy->module_id)->toBe($target->modules()->value('id'))
        ->and($copy->gradingItem->section_id)->toBe($target->id)
        ->and($copy->gradingItem->component_id)->toBe($target->gradingComponents()->value('id'))
        ->and($copy->questions)->toHaveCount(1)
        ->and($copy->questions[0]->choices->pluck('is_correct', 'choice_text')->all())->toBe(['4' => true, '5' => false])
        ->and($copy->submissions()->count())->toBe(0)
        ->and($assignment->questions()->first()->choices()->count())->toBe(2);

    copyQuiz($assignment, $target)->assertJsonPath('data.0.status', 'skipped');

    expect($target->assignments()->count())->toBe(1);
});

test('without a matching component the copy has no class record column', function () {
    $faculty = copyFaculty();
    $source = copySection($faculty, 'A');
    $target = copySection($faculty, 'B');
    $this->actingAs($faculty);

    copyQuiz(quizWithQuestion($source), $target, ['create_component' => false])
        ->assertJsonPath('data.0.component', 'missing');

    $copy = $target->assignments()->firstOrFail();

    expect($copy->component_id)->toBeNull()
        ->and($copy->gradingItem)->toBeNull()
        ->and($target->gradingComponents()->count())->toBe(0);
});

test('a teacher cannot copy an assignment into or out of another teacher section', function () {
    $faculty = copyFaculty();
    $mine = copySection($faculty, 'A');
    $theirs = copySection(copyFaculty(), 'B');
    $own = quizWithQuestion($mine);
    $other = quizWithQuestion($theirs);
    $this->actingAs($faculty);

    copyQuiz($own, $theirs)->assertForbidden();
    copyQuiz($other, $mine)->assertForbidden();

    expect($theirs->assignments()->count())->toBe(1)
        ->and($mine->assignments()->count())->toBe(1);
});

test('copy targets list only the teacher own other sections', function () {
    $faculty = copyFaculty();
    $source = copySection($faculty, 'A');
    copySection($faculty, 'B');
    copySection(copyFaculty(), 'C');

    $this->actingAs($faculty)
        ->getJson(route('sections.copy-targets', sectionKey($source)))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'B');
});
