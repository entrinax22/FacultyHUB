<?php

namespace Database\Seeders;

use App\Models\AssessmentSession;
use App\Models\Assignment;
use App\Models\Enrollment;
use App\Models\GradingComponent;
use App\Models\Section;
use App\Models\Semester;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Submission;
use App\Models\User;
use App\Services\ExamAttemptService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Local sample data for trying the exam lobby by hand. Running it again
 * removes the earlier demo accounts, class and exams and starts over:
 *
 *   php artisan db:seed --class=ExamDemoSeeder
 */
class ExamDemoSeeder extends Seeder
{
    private const SUBJECT = 'DEMO101';

    private const TEACHER = 'teacher@demo.test';

    private const STUDENTS = ['ana' => 'Ana', 'ben' => 'Ben', 'carla' => 'Carla', 'dan' => 'Dan'];

    private const QUESTIONS = [
        ['What is the capital of the Philippines?', ['Manila', 'Cebu', 'Davao', 'Baguio']],
        ['What is 7 x 8?', ['56', '54', '63', '48']],
        ['Which planet is closest to the Sun?', ['Mercury', 'Venus', 'Earth', 'Mars']],
        ['What does CPU stand for?', ['Central Processing Unit', 'Computer Personal Unit', 'Central Program Utility', 'Control Process Unit']],
        ['Which one is a programming language?', ['Python', 'HTTP', 'JPEG', 'USB']],
    ];

    public function run(ExamAttemptService $attempts): void
    {
        // Known passwords: never on a real site.
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('ExamDemoSeeder runs only in the local environment.');
        }

        DB::transaction(function () use ($attempts) {
            $this->clear();

            $teacher = $this->user(self::TEACHER, 'Demo Teacher', 'faculty');
            $semester = Semester::where('is_active', true)->first() ?? Semester::create([
                'name' => 'Demo Term', 'school_year' => now()->year.'-'.(now()->year + 1),
                'start_date' => now()->subMonth(), 'end_date' => now()->addMonths(4), 'is_active' => true,
            ]);
            $section = Section::create([
                'name' => 'Demo Section',
                'semester_id' => $semester->id,
                'subject_id' => Subject::create(['code' => self::SUBJECT, 'name' => 'Exam Demo'])->id,
                'faculty_id' => $teacher->id,
            ]);
            GradingComponent::create([
                'section_id' => $section->id, 'name' => 'Exams',
                'weight_percentage' => 100, 'max_score' => 100, 'order' => 1,
            ]);

            $students = [];
            foreach (array_keys(self::STUDENTS) as $number => $key) {
                $students[$key] = $this->student($key, $number + 1, $section);
            }

            $this->exam($section, '1. Lobby exam (open the lobby yourself)', 30, ['requires_lobby' => true]);
            $this->exam($section, '2. Short exam, 6 minutes (time warnings)', 6, ['proctoring_enabled' => false]);
            $running = $this->exam($section, '3. Exam already running', 120, ['requires_lobby' => true]);
            $this->runningSession($running, $teacher, $students, $attempts);
        });

        $this->command?->info('Exam demo data is ready. Sign in as teacher@demo.test or ana / ben / carla / dan@demo.test (password: password).');
    }

    private function clear(): void
    {
        $emails = [self::TEACHER, ...array_map(fn ($key) => "{$key}@demo.test", array_keys(self::STUDENTS))];

        // The class and its exams and submissions are removed with the subject.
        Subject::where('code', self::SUBJECT)->get()->each->delete();
        Student::whereIn('email', $emails)->get()->each->delete();
        User::whereIn('email', $emails)->get()->each->delete();
    }

    private function user(string $email, string $name, string $role): User
    {
        $user = new User;
        $user->forceFill([
            'name' => $name, 'email' => $email, 'role' => $role,
            'password' => Hash::make('password'), 'email_verified_at' => now(),
        ])->save();

        return $user;
    }

    private function student(string $key, int $number, Section $section): Student
    {
        $email = "{$key}@demo.test";
        $student = Student::create([
            'user_id' => $this->user($email, self::STUDENTS[$key].' Demo', 'student')->id,
            'student_no' => "DEMO-{$number}",
            'first_name' => self::STUDENTS[$key],
            'last_name' => 'Demo',
            'email' => $email,
            'course' => 'BSIT',
            'year_level' => 1,
        ]);
        Enrollment::create([
            'student_id' => $student->id, 'section_id' => $section->id,
            'semester_id' => $section->semester_id, 'status' => 'active',
        ]);

        return $student;
    }

    private function exam(Section $section, string $title, int $minutes, array $extra): Assignment
    {
        $exam = Assignment::create([
            'section_id' => $section->id,
            'title' => $title,
            'instructions' => 'Choose the best answer.',
            'type' => 'mcq',
            'category' => 'exam',
            'max_score' => count(self::QUESTIONS),
            'duration_minutes' => $minutes,
            'proctoring_enabled' => true,
            'allow_question_skipping' => true,
            'is_published' => true,
            ...$extra,
        ]);

        foreach (self::QUESTIONS as $order => [$text, $choices]) {
            $question = $exam->questions()->create(['question' => $text, 'order' => $order, 'points' => 1]);

            foreach ($choices as $position => $choice) {
                // The right answer moves around instead of always being first.
                $question->choices()->create([
                    'choice_text' => $choice, 'is_correct' => $position === 0, 'order' => ($position + $order) % count($choices),
                ]);
            }
        }

        return $exam->fresh('questions.choices');
    }

    /** Ana left mid-exam, Ben ran out of time, Carla asks for a retake, Dan never started. */
    private function runningSession(Assignment $exam, User $teacher, array $students, ExamAttemptService $attempts): void
    {
        $startedAt = now()->subMinutes(10);
        $session = AssessmentSession::create([
            'assignment_id' => $exam->id, 'created_by' => $teacher->id, 'duration_minutes' => 120,
            'number' => 1, 'code' => AssessmentSession::newCode(),
            'started_at' => $startedAt, 'ends_at' => $startedAt->copy()->addMinutes(120),
            'violation_limit' => 3, 'violation_action' => 'warn',
        ]);
        $answers = $exam->questions->take(2)
            ->mapWithKeys(fn ($question) => [$question->id => $question->choices->firstWhere('is_correct', true)->id])
            ->all();

        foreach (['ana', 'ben', 'carla'] as $key) {
            $session->participants()->create([
                'student_id' => $students[$key]->id, 'joined_at' => $startedAt, 'last_seen_at' => now()->subMinutes(2),
            ]);
            $submission = new Submission;
            $submission->forceFill([
                'assignment_id' => $exam->id, 'student_id' => $students[$key]->id, 'status' => 'pending',
                'assessment_session_id' => $session->id,
                'started_at' => $startedAt, 'terms_accepted_at' => $startedAt,
                'expires_at' => $key === 'ana' ? $session->ends_at : now()->subMinute(),
                'draft' => ['answers' => $answers], 'draft_saved_at' => now()->subMinutes(2),
            ])->save();

            $attempts->finalizeIfExpired($submission);

            if ($key === 'carla') {
                $attempts->requestRetake($submission, 'My exam showed Submitted and I could not go back.');
            }
        }
    }
}
