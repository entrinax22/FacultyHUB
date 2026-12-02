<?php

namespace Tests\Support;

use App\Models\Assignment;
use App\Models\AssignmentQuestion;
use App\Models\Enrollment;
use App\Models\GradingComponent;
use App\Models\Section;
use App\Models\Semester;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

/**
 * Shared, self-contained fixtures for assessment feature tests.
 */
class AssessmentFixtures
{
    public static function enc(int|string $id): string
    {
        return Crypt::encryptString((string) $id);
    }

    /**
     * Faculty-owned section with a grading component and one enrolled student.
     *
     * @return array{faculty: User, section: Section, studentUser: User, student: Student, semester: Semester}
     */
    public static function classroom(string $suffix = 'A'): array
    {
        $faculty = User::factory()->create(['role' => 'faculty']);
        $studentUser = User::factory()->create(['role' => 'student']);
        $student = Student::create([
            'user_id' => $studentUser->id,
            'student_no' => 'MX-'.$suffix.'-'.$studentUser->id,
            'first_name' => 'Test',
            'last_name' => 'Student '.$suffix,
            'email' => $studentUser->email,
            'course' => 'Computer Science',
            'year_level' => 1,
        ]);
        $semester = Semester::create([
            'name' => 'Term '.$suffix, 'school_year' => '2026-2027',
            'start_date' => '2026-08-01', 'end_date' => '2026-12-31', 'is_active' => true,
        ]);
        $subject = Subject::create(['code' => 'MX'.$suffix.$faculty->id, 'name' => 'Mixed '.$suffix]);
        $section = Section::create([
            'name' => 'Section '.$suffix, 'semester_id' => $semester->id,
            'subject_id' => $subject->id, 'faculty_id' => $faculty->id,
        ]);
        GradingComponent::create([
            'section_id' => $section->id, 'name' => 'Assessments',
            'weight_percentage' => 100, 'max_score' => 100, 'order' => 1,
        ]);
        Enrollment::create([
            'student_id' => $student->id, 'section_id' => $section->id,
            'semester_id' => $semester->id, 'status' => 'active',
        ]);

        return compact('faculty', 'section', 'studentUser', 'student', 'semester');
    }

    public static function enrollAnotherStudent(Section $section, string $suffix): array
    {
        $user = User::factory()->create(['role' => 'student']);
        $student = Student::create([
            'user_id' => $user->id,
            'student_no' => 'MX-'.$suffix.'-'.$user->id,
            'first_name' => 'Other',
            'last_name' => 'Student '.$suffix,
            'email' => $user->email,
            'course' => 'Computer Science',
            'year_level' => 1,
        ]);
        Enrollment::create([
            'student_id' => $student->id, 'section_id' => $section->id,
            'semester_id' => $section->semester_id, 'status' => 'active',
        ]);

        return ['user' => $user, 'student' => $student];
    }

    /** Legacy MCQ assignment with two single-answer questions. */
    public static function legacyMcq(Section $section, array $overrides = []): Assignment
    {
        $assignment = Assignment::create(array_merge([
            'section_id' => $section->id,
            'title' => 'Legacy quiz', 'instructions' => 'Answer all.', 'type' => 'mcq',
            'category' => 'quiz', 'max_score' => 10, 'is_published' => true,
        ], $overrides));

        foreach ([['Capital of France?', 'Paris', 'Rome'], ['2 + 2?', '4', '5']] as $order => [$text, $right, $wrong]) {
            $question = $assignment->questions()->create(['question' => $text, 'order' => $order, 'points' => 1]);
            $question->choices()->create(['choice_text' => $right, 'is_correct' => true, 'order' => 0]);
            $question->choices()->create(['choice_text' => $wrong, 'is_correct' => false, 'order' => 1]);
        }

        return $assignment->fresh('questions.choices');
    }

    /** Raw builder payload for a mixed assessment covering all four types. */
    public static function mixedPayload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Mixed quiz',
            'instructions' => 'Answer every question.',
            'type' => 'mixed',
            'category' => 'quiz',
            'is_published' => true,
            'proctoring_enabled' => false,
            'questions' => [
                [
                    'type' => 'multiple_choice',
                    'question' => 'Pick the prime numbers.',
                    'points' => 4,
                    'answer_config' => ['multiple_answers' => true],
                    'choices' => [
                        ['choice_text' => '2', 'is_correct' => true],
                        ['choice_text' => '3', 'is_correct' => true],
                        ['choice_text' => '4', 'is_correct' => false],
                    ],
                ],
                [
                    'type' => 'identification',
                    'question' => 'Capital of the Philippines?',
                    'points' => 2,
                    'answer_config' => ['accepted_answers' => ['Manila', 'City of Manila']],
                ],
                [
                    'type' => 'enumeration',
                    'question' => 'Name three primary colors.',
                    'points' => 3,
                    'answer_config' => [
                        'ordered' => false,
                        'items' => [
                            ['accepted_answers' => ['red']],
                            ['accepted_answers' => ['blue']],
                            ['accepted_answers' => ['yellow']],
                        ],
                    ],
                ],
                [
                    'type' => 'essay',
                    'question' => 'Explain photosynthesis.',
                    'points' => 5,
                    'answer_config' => ['guidelines' => 'Mention light, water, and carbon dioxide.'],
                ],
            ],
        ], $overrides);
    }

    /** A mixed assessment created through the faculty endpoint. */
    public static function createMixed(TestCase $test, array $room, array $overrides = []): Assignment
    {
        $test->actingAs($room['faculty'])
            ->postJson(route('sections.assignments.store', self::enc($room['section']->id)), self::mixedPayload($overrides))
            ->assertCreated();

        return Assignment::where('type', 'mixed')->latest('id')->firstOrFail()->load('questions.choices');
    }

    /** Student answers in the client format (encrypted ids), by question index. */
    public static function mixedAnswers(Assignment $mixed, array $byIndex): array
    {
        $answers = [];

        foreach ($byIndex as $index => $value) {
            $question = $mixed->questions[$index];
            $answers[self::enc($question->id)] = $question->questionType() === 'multiple_choice'
                ? array_map(fn (string $text) => self::enc($question->choices->firstWhere('choice_text', $text)->id), $value)
                : $value;
        }

        return $answers;
    }

    /** Builder payload re-created from a stored assignment (what the edit form sends back). */
    public static function payloadFromStored(Assignment $assignment, array $overrides = []): array
    {
        $assignment->load('questions.choices');

        return array_merge([
            'title' => $assignment->title,
            'instructions' => $assignment->instructions,
            'type' => $assignment->type,
            'category' => $assignment->category,
            'max_score' => $assignment->max_score,
            'is_published' => (bool) $assignment->is_published,
            'proctoring_enabled' => (bool) $assignment->proctoring_enabled,
            'duration_minutes' => $assignment->duration_minutes,
            'questions' => $assignment->questions->map(fn (AssignmentQuestion $question) => [
                'id' => self::enc($question->id),
                'type' => $question->questionType(),
                'question' => $question->question,
                'points' => (float) $question->points,
                'answer_config' => $question->answer_config,
                'choices' => $question->choices->map(fn ($choice) => [
                    'id' => self::enc($choice->id),
                    'choice_text' => $choice->choice_text,
                    'is_correct' => (bool) $choice->is_correct,
                ])->all(),
            ])->all(),
        ], $overrides);
    }
}
