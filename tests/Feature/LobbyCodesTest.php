<?php

use App\Models\AssessmentSession;
use App\Models\Grade;
use App\Models\SessionParticipant;
use App\Models\Student;
use App\Models\Submission;
use Illuminate\Support\Facades\DB;
use Tests\Support\AssessmentFixtures as F;

beforeEach(function () {
    $this->room = F::classroom('LC');
    $this->quiz = F::legacyMcq($this->room['section'], ['requires_lobby' => true]);
    $this->id = F::enc($this->quiz->id);
    $this->other = F::enrollAnotherStudent($this->room['section'], 'lc2');
});

function codesOpen($test, array $data = []): AssessmentSession
{
    $test->actingAs($test->room['faculty'])
        ->postJson(route('assignments.lobby.store', $test->id), ['duration_minutes' => 20, ...$data])->assertOk();

    return AssessmentSession::latest('id')->first();
}

function codesTeacher($test, string $action, AssessmentSession $lobby, array $data = [], string $method = 'post', ?SessionParticipant $participant = null)
{
    return $test->actingAs($test->room['faculty'])->{$method.'Json'}(route("assignments.lobby.{$action}", array_filter([
        $test->id, F::enc($lobby->id), $participant ? F::enc($participant->id) : null,
    ])), $data);
}

function codesEnter($test, $user, string $code)
{
    return $test->actingAs($user)->postJson(route('assignments.lobby.enter', $test->id), ['code' => $code]);
}

function codesStart($test, $user)
{
    return $test->actingAs($user)->postJson(route('assignments.start', $test->id), ['terms_accepted' => true]);
}

function codesAnswers($test): array
{
    return ['answers' => $test->quiz->questions->mapWithKeys(
        fn ($question) => [F::enc($question->id) => F::enc($question->choices->first()->id)]
    )->all()];
}

test('two lobbies run at once, each with its own end time', function () {
    $first = codesOpen($this, ['duration_minutes' => 20]);
    $second = codesOpen($this, ['duration_minutes' => 40]);
    expect([$first->number, $second->number])->toBe([1, 2])->and($first->code)->not->toBe($second->code);

    codesEnter($this, $this->room['studentUser'], strtolower($first->code))->assertOk();
    codesEnter($this, $this->other['user'], substr($second->code, 0, 3).' '.substr($second->code, 3))->assertOk();

    // Only the first lobby has started.
    codesTeacher($this, 'start', $first)->assertOk();
    codesStart($this, $this->room['studentUser'])->assertOk();
    codesStart($this, $this->other['user'])->assertStatus(422)->assertJsonPath('data.lobby', true);

    codesTeacher($this, 'start', $second)->assertOk();
    codesStart($this, $this->other['user'])->assertOk();

    foreach ([[$this->room['student'], $first], [$this->other['student'], $second]] as [$student, $lobby]) {
        $attempt = Submission::where('student_id', $student->id)->sole();
        expect($attempt->assessment_session_id)->toBe($lobby->id)
            ->and($attempt->expires_at->toIso8601String())->toBe($lobby->fresh()->ends_at->toIso8601String());
        codesTeacher($this, 'show', $lobby, method: 'get')
            ->assertJsonCount(1, 'data.participants')->assertJsonPath('data.participants.0.status', 'in_progress');
    }

    // Ending one leaves the other running.
    codesTeacher($this, 'end', $first)->assertOk()->assertJsonPath('data.session.state', 'ended');
    expect(Submission::where('student_id', $this->room['student']->id)->sole()->finalized_at)->not->toBeNull()
        ->and(Submission::where('student_id', $this->other['student']->id)->sole()->finalized_at)->toBeNull();
});

test('ending a lobby leaves a reopened attempt of an earlier lobby open', function () {
    $first = codesOpen($this);
    codesEnter($this, $this->room['studentUser'], $first->code)->assertOk();
    codesTeacher($this, 'start', $first)->assertOk();
    codesStart($this, $this->room['studentUser'])->assertOk();
    $this->postJson(route('assignments.submit.store', $this->id), codesAnswers($this))->assertOk();
    codesTeacher($this, 'end', $first)->assertOk();

    $second = codesOpen($this);
    codesTeacher($this, 'start', $second)->assertOk();
    codesTeacher($this, 'reopen', $first, participant: $first->participants()->sole())->assertOk();

    codesTeacher($this, 'end', $second)->assertOk();
    $attempt = Submission::sole();
    expect($attempt->finalized_at)->toBeNull();

    // They come back without a code, though their lobby has ended.
    $this->actingAs($this->room['studentUser'])->get(route('assignments.submit', $this->id))->assertOk();
    $this->postJson(route('assignments.submit.store', $this->id), codesAnswers($this))->assertOk();
});

test('a lobby holds 30 students', function () {
    $lobby = codesOpen($this);

    foreach (range(1, AssessmentSession::CAPACITY) as $number) {
        $student = Student::create([
            'student_no' => "FULL-{$number}", 'first_name' => 'Full', 'last_name' => "S{$number}",
            'email' => "full{$number}@example.test", 'course' => 'BSIT', 'year_level' => 1,
        ]);
        $lobby->participants()->create(['student_id' => $student->id, 'joined_at' => now(), 'last_seen_at' => now()]);
    }

    codesEnter($this, $this->room['studentUser'], $lobby->code)
        ->assertStatus(422)->assertJsonPath('message', 'This lobby is full. Ask your teacher for another code.');

    codesTeacher($this, 'remove', $lobby, method: 'delete', participant: $lobby->participants()->first())->assertOk();
    codesEnter($this, $this->room['studentUser'], $lobby->code)->assertOk();
    // Entering the code again is harmless, even in a full lobby.
    codesEnter($this, $this->room['studentUser'], $lobby->code)->assertOk();
    expect($lobby->participants()->count())->toBe(AssessmentSession::CAPACITY);
});

test('a student is in one open lobby at a time and stays put once started', function () {
    $first = codesOpen($this);
    $second = codesOpen($this);

    codesEnter($this, $this->room['studentUser'], 'WRONG1')->assertStatus(422);
    codesEnter($this, $this->room['studentUser'], $first->code)->assertOk();
    codesEnter($this, $this->room['studentUser'], $second->code)->assertOk();
    expect($first->participants()->count())->toBe(0)->and($second->participants()->count())->toBe(1);

    codesTeacher($this, 'start', $second)->assertOk();
    codesStart($this, $this->room['studentUser'])->assertOk();
    codesEnter($this, $this->room['studentUser'], $first->code)->assertStatus(422);
    codesTeacher($this, 'remove', $second, method: 'delete', participant: $second->participants()->sole())->assertStatus(422);
    expect($second->participants()->count())->toBe(1);
});

test('only enrolled students can use a code, and only for its own assessment', function () {
    $lobby = codesOpen($this);
    $outsider = F::classroom('LCX');
    codesEnter($this, $outsider['studentUser'], $lobby->code)->assertForbidden();

    $another = F::legacyMcq($this->room['section'], ['requires_lobby' => true]);
    $this->actingAs($this->room['studentUser'])
        ->postJson(route('assignments.lobby.enter', F::enc($another->id)), ['code' => $lobby->code])->assertStatus(422);

    // A teacher cannot reach a lobby through a different assessment.
    $this->actingAs($this->room['faculty'])
        ->getJson(route('assignments.lobby.show', [F::enc($another->id), F::enc($lobby->id)]))->assertNotFound();
    expect(SessionParticipant::count())->toBe(0);
});

test('a waiting lobby can be changed or deleted, a started one cannot', function () {
    $lobby = codesOpen($this);
    $old = $lobby->code;

    codesTeacher($this, 'update', $lobby, ['duration_minutes' => 45], 'put')
        ->assertOk()->assertJsonPath('data.session.duration_minutes', 45);
    codesTeacher($this, 'code', $lobby)->assertOk();
    codesEnter($this, $this->room['studentUser'], $old)->assertStatus(422);
    codesEnter($this, $this->room['studentUser'], $lobby->fresh()->code)->assertOk();

    codesTeacher($this, 'start', $lobby)->assertOk();
    codesTeacher($this, 'update', $lobby, ['duration_minutes' => 5], 'put')->assertStatus(422);
    codesTeacher($this, 'code', $lobby)->assertStatus(422);
    codesTeacher($this, 'destroy', $lobby, method: 'delete')->assertStatus(422);

    $extra = codesOpen($this);
    codesTeacher($this, 'destroy', $extra, method: 'delete')->assertOk();
    expect(AssessmentSession::pluck('id')->all())->toBe([$lobby->id]);
});

test('the teacher lists, searches and filters the lobbies', function () {
    $first = codesOpen($this);
    codesEnter($this, $this->room['studentUser'], $first->code)->assertOk();
    codesTeacher($this, 'start', $first)->assertOk();
    codesStart($this, $this->room['studentUser'])->assertOk();
    $second = codesOpen($this);
    $list = fn (array $query = []) => $this->actingAs($this->room['faculty'])
        ->getJson(route('assignments.lobby.data', [$this->id, ...$query]))->assertOk();

    $list()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.number', 2)
        ->assertJsonPath('data.1.students', 1)
        ->assertJsonPath('data.1.opened_by', $this->room['faculty']->name)
        ->assertJsonPath('summary.enrolled', 2)
        ->assertJsonPath('summary.not_started', 1);
    $list(['status' => 'running'])->assertJsonCount(1, 'data')->assertJsonPath('data.0.number', 1);
    $list(['status' => 'ended'])->assertJsonCount(0, 'data');
    $list(['search' => strtolower($second->code)])->assertJsonCount(1, 'data')->assertJsonPath('data.0.number', 2);
    $list(['search' => 'Lobby 1'])->assertJsonPath('data.0.number', 1);
    $list(['search' => $this->room['faculty']->name])->assertJsonCount(2, 'data');

    $this->get(route('assignments.lobby.index', $this->id))->assertOk();
    $this->get(route('assignments.lobby.room', [$this->id, F::enc($first->id)]))->assertOk();

    $outsider = F::classroom('LCY')['faculty'];
    $this->actingAs($outsider)->getJson(route('assignments.lobby.data', $this->id))->assertForbidden();
});

test('lobbies share one leaderboard and count once in the standings', function () {
    foreach ([$this->room['studentUser'], $this->other['user']] as $user) {
        $lobby = codesOpen($this);
        codesEnter($this, $user, $lobby->code)->assertOk();
        codesTeacher($this, 'start', $lobby)->assertOk();
        codesStart($this, $user)->assertOk();
        $this->travel(1)->minutes();
        $this->postJson(route('assignments.submit.store', $this->id), codesAnswers($this))->assertOk();
        codesTeacher($this, 'end', $lobby)->assertOk();
        $this->travel(1)->hours();
    }

    // Time is counted from each student's own lobby.
    $rows = collect($this->getJson(route('assignments.lobby.data', $this->id))->json('summary.leaderboard'));
    expect($rows->pluck('seconds')->all())->toBe([60, 60])
        ->and($rows->pluck('lobby')->sort()->values()->all())->toBe([1, 2]);

    Grade::query()->update(['is_released' => true]);
    $this->actingAs($this->room['studentUser'])
        ->get(route('student.submissions', F::enc($this->room['section']->id)))
        ->assertInertia(fn ($page) => $page->has('standings', 2)->where('standings.0.played', 1)->where('standings.1.played', 1));
});

test('an assessment cannot be unpublished while a lobby is in use', function () {
    $toggle = fn () => $this->actingAs($this->room['faculty'])->postJson(route('assignments.toggle-publish', $this->id));
    $lobby = codesOpen($this);

    // An empty lobby strands nobody.
    $toggle()->assertOk();
    $toggle()->assertOk();

    codesEnter($this, $this->room['studentUser'], $lobby->code)->assertOk();
    $toggle()->assertStatus(422)->assertJsonValidationErrors('is_published');
    $this->putJson(route('assignments.update', $this->id), F::payloadFromStored($this->quiz, ['is_published' => false]))
        ->assertStatus(422)->assertJsonValidationErrors('is_published');

    // Running, though nobody has begun answering.
    codesTeacher($this, 'start', $lobby)->assertOk();
    $toggle()->assertStatus(422);
    expect($this->quiz->fresh()->is_published)->toBeTrue();

    codesTeacher($this, 'end', $lobby)->assertOk();
    $toggle()->assertOk();
});

test('an earlier due date shortens running lobbies and gives no time back', function () {
    $this->freezeSecond();
    $lobby = codesOpen($this, ['duration_minutes' => 40]);
    $short = codesOpen($this, ['duration_minutes' => 5]);
    $waiting = codesOpen($this);
    codesEnter($this, $this->room['studentUser'], $lobby->code)->assertOk();
    codesTeacher($this, 'start', $lobby)->assertOk();
    codesTeacher($this, 'start', $short)->assertOk();
    codesStart($this, $this->room['studentUser'])->assertOk();
    $shortEnd = $short->fresh()->ends_at;

    $due = now()->addMinutes(10);
    $save = fn ($date) => $this->actingAs($this->room['faculty'])->putJson(
        route('assignments.update', $this->id),
        F::payloadFromStored($this->quiz->fresh(), ['due_date' => $date?->toIso8601String()])
    )->assertOk();

    foreach ([$due, now()->addDay(), null] as $date) {
        $save($date);
        expect($lobby->fresh()->ends_at->equalTo($due))->toBeTrue()
            ->and(Submission::sole()->expires_at->equalTo($due))->toBeTrue()
            ->and($short->fresh()->ends_at->equalTo($shortEnd))->toBeTrue()
            ->and($waiting->fresh()->ends_at)->toBeNull();
    }

    $save(now()->subMinute());
    expect($lobby->fresh()->state())->toBe('ended');
});

test('the due date of an assessment without lobbies leaves its attempts alone', function () {
    $quiz = F::legacyMcq($this->room['section'], ['category' => 'exam', 'duration_minutes' => 30]);
    $this->actingAs($this->room['studentUser'])
        ->postJson(route('assignments.start', F::enc($quiz->id)), ['terms_accepted' => true])->assertOk();
    $expires = Submission::sole()->expires_at;

    $this->actingAs($this->room['faculty'])->putJson(
        route('assignments.update', F::enc($quiz->id)),
        F::payloadFromStored($quiz, ['due_date' => now()->addMinutes(10)->toIso8601String()])
    )->assertOk();
    expect(Submission::sole()->expires_at->equalTo($expires))->toBeTrue();
});

test('the leaderboard leaves out the wait before a reopened attempt', function () {
    $lobby = codesOpen($this);
    codesEnter($this, $this->room['studentUser'], $lobby->code)->assertOk();
    codesTeacher($this, 'start', $lobby)->assertOk();
    codesStart($this, $this->room['studentUser'])->assertOk();
    $submit = function (int $minutes) {
        $this->travel($minutes)->minutes();
        $this->actingAs($this->room['studentUser'])
            ->postJson(route('assignments.submit.store', $this->id), codesAnswers($this))->assertOk();
    };
    $seconds = fn () => $this->actingAs($this->room['faculty'])
        ->getJson(route('assignments.lobby.data', $this->id))->json('summary.leaderboard.0.seconds');

    $submit(4);
    expect($seconds())->toBe(240);

    foreach ([[3, 420], [2, 540]] as [$minutes, $total]) {
        $this->travel(1)->hours();
        codesTeacher($this, 'reopen', $lobby, participant: $lobby->participants()->sole())->assertOk();
        $this->travel(1)->hours();
        $this->actingAs($this->room['studentUser'])->get(route('assignments.submit', $this->id))->assertOk();
        $submit($minutes);
        expect($seconds())->toBe($total);
    }
});

test('old make-up sessions become lobbies of their own', function () {
    $migration = require database_path('migrations/2026_12_17_000001_allow_many_lobbies_per_assessment.php');
    $migration->down();

    $at = fn (string $time) => "2026-12-10 {$time}:00";
    $sessionId = DB::table('assessment_sessions')->insertGetId([
        'assignment_id' => $this->quiz->id, 'duration_minutes' => 30, 'violation_action' => 'lock', 'violation_limit' => 3,
        'started_at' => $at('08:00'), 'makeup_started_at' => $at('10:00'), 'ends_at' => $at('10:30'),
    ]);
    $absent = F::enrollAnotherStudent($this->room['section'], 'lc3');

    foreach ([[$this->room['student'], null], [$this->other['student'], $at('09:00')], [$absent['student'], $at('10:00')]] as [$student, $round]) {
        DB::table('session_participants')->insert([
            'assessment_session_id' => $sessionId, 'student_id' => $student->id, 'makeup_started_at' => $round,
            'joined_at' => $at('08:00'), 'last_seen_at' => $at('08:00'),
        ]);
        // The last one was picked but never came.
        if ($student->isNot($absent['student'])) {
            DB::table('submissions')->insert([
                'assignment_id' => $this->quiz->id, 'student_id' => $student->id, 'status' => 'pending',
                'started_at' => $round ?? $at('08:00'),
            ]);
        }
    }

    $migration->up();

    $lobbies = AssessmentSession::orderBy('number')->get();
    expect($lobbies->pluck('number')->all())->toBe([1, 2, 3])
        ->and($lobbies[0]->id)->toBe($sessionId)
        ->and($lobbies->pluck('ends_at')->map(fn ($end) => $end?->format('H:i'))->all())->toBe([null, null, '10:30'])
        ->and($lobbies->map->state()->unique()->all())->toBe(['ended'])
        ->and($lobbies->pluck('code')->filter()->unique())->toHaveCount(3)
        ->and($lobbies->pluck('violation_action')->unique()->all())->toBe(['lock'])
        ->and($lobbies->map(fn ($lobby) => $lobby->participants()->pluck('student_id')->all())->all())
        ->toBe([[$this->room['student']->id], [$this->other['student']->id], [$absent['student']->id]])
        ->and(Submission::orderBy('id')->pluck('assessment_session_id')->all())->toBe([$lobbies[0]->id, $lobbies[1]->id]);

    // Several lobbies do not fit the old tables.
    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
});
