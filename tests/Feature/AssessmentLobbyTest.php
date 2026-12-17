<?php

use App\Models\Grade;
use App\Models\SessionParticipant;
use App\Models\Submission;
use Tests\Support\AssessmentFixtures as F;

beforeEach(function () {
    $this->room = F::classroom('LB');
    $this->quiz = F::legacyMcq($this->room['section']);
    $this->id = F::enc($this->quiz->id);
});

function lobbyOpen($test, int $minutes = 20)
{
    return $test->actingAs($test->room['faculty'])
        ->postJson(route('assignments.lobby.store', $test->id), ['duration_minutes' => $minutes]);
}

function lobbyAttempt($test, $user)
{
    return $test->actingAs($user)
        ->postJson(route('assignments.start', $test->id), ['terms_accepted' => true]);
}

test('students wait until the teacher starts and everyone shares one end time', function () {
    lobbyOpen($this)->assertOk()->assertJsonPath('data.session.state', 'waiting');

    lobbyAttempt($this, $this->room['studentUser'])->assertStatus(422);
    expect(Submission::count())->toBe(0);

    $this->postJson(route('assignments.lobby.ping', $this->id))
        ->assertOk()->assertJsonPath('data.state', 'waiting')->assertJsonCount(1, 'data.players');
    $this->postJson(route('assignments.lobby.ping', $this->id))->assertOk();
    expect(SessionParticipant::count())->toBe(1);

    $endsAt = $this->actingAs($this->room['faculty'])
        ->postJson(route('assignments.lobby.start', $this->id))
        ->assertOk()->assertJsonPath('data.participants.0.status', 'waiting')
        ->json('data.session.ends_at');

    lobbyAttempt($this, $this->room['studentUser'])->assertOk();

    $late = F::enrollAnotherStudent($this->room['section'], 'late');
    $this->travel(10)->minutes();
    lobbyAttempt($this, $late['user'])->assertOk();

    // A second click on Start does not extend the session.
    $this->actingAs($this->room['faculty'])
        ->postJson(route('assignments.lobby.start', $this->id))
        ->assertOk()->assertJsonPath('data.session.ends_at', $endsAt);

    expect(Submission::pluck('expires_at')->map->toIso8601String()->unique()->values()->all())->toBe([$endsAt]);
});

test('no new attempt starts after the session ends', function () {
    lobbyOpen($this, 5)->assertOk();
    $this->postJson(route('assignments.lobby.start', $this->id))->assertOk();
    $this->travel(6)->minutes();

    lobbyAttempt($this, $this->room['studentUser'])->assertStatus(422);
});

test('only the owning teacher and enrolled students can use a lobby', function () {
    $other = F::classroom('OT');

    $this->actingAs($other['faculty'])
        ->postJson(route('assignments.lobby.store', $this->id), ['duration_minutes' => 10])
        ->assertForbidden();

    lobbyOpen($this)->assertOk();

    $this->actingAs($other['faculty'])->getJson(route('assignments.lobby.show', $this->id))->assertForbidden();
    $this->postJson(route('assignments.lobby.start', $this->id))->assertForbidden();
    $this->actingAs($other['studentUser'])->postJson(route('assignments.lobby.ping', $this->id))->assertForbidden();
    $this->actingAs($this->room['studentUser'])->postJson(route('assignments.lobby.start', $this->id))->assertForbidden();
});

test('a lobby cannot be opened twice or after students have started', function () {
    lobbyOpen($this)->assertOk();
    lobbyOpen($this)->assertStatus(422);
    $this->deleteJson(route('assignments.lobby.destroy', $this->id))->assertOk();

    Submission::create([
        'assignment_id' => $this->quiz->id, 'student_id' => $this->room['student']->id, 'status' => 'pending',
    ]);

    lobbyOpen($this)->assertStatus(422);
});

test('students are sent to the lobby and pick a unique nickname and character', function () {
    lobbyOpen($this)->assertOk();
    $this->actingAs($this->room['studentUser'])->get(route('assignments.submit', $this->id))->assertRedirect();
    $this->postJson(route('assignments.lobby.profile', $this->id), ['nickname' => 'Ace', 'avatar' => 'bolt'])->assertOk();

    $other = F::enrollAnotherStudent($this->room['section'], 'nick');
    $this->actingAs($other['user'])
        ->postJson(route('assignments.lobby.profile', $this->id), ['nickname' => 'ace', 'avatar' => 'cat'])
        ->assertStatus(422);
    $this->postJson(route('assignments.lobby.profile', $this->id), ['nickname' => '<b>', 'avatar' => 'cat'])
        ->assertStatus(422);

    // Classmates see nicknames, never real names.
    $players = $this->postJson(route('assignments.lobby.ping', $this->id))->assertOk()->json('data.players');
    expect(json_encode($players))->toContain('Ace')->not->toContain('Test Student');
});

function monitoredLobby($test, string $action): string
{
    $test->quiz->update(['proctoring_enabled' => true]);
    $test->actingAs($test->room['faculty'])->postJson(route('assignments.lobby.store', $test->id), [
        'duration_minutes' => 20, 'violation_limit' => 2, 'violation_action' => $action,
    ])->assertOk();
    $test->postJson(route('assignments.lobby.start', $test->id))->assertOk();
    lobbyAttempt($test, $test->room['studentUser'])->assertOk();

    return F::enc(Submission::firstOrFail()->id);
}

function leaveTab($test, string $submissionId): void
{
    $test->actingAs($test->room['studentUser'])
        ->postJson(route('submissions.proctoring-events', $submissionId), ['events' => [
            // Back from any earlier absence.
            ['event_type' => 'tab_visible'],
            // One action, two events: a single incident.
            ['event_type' => 'tab_hidden'], ['event_type' => 'fullscreen_exited'],
        ]])->assertSuccessful();
    $test->travel(10)->seconds();
}

test('only real incidents count toward the violation limit', function () {
    $submission = monitoredLobby($this, 'submit');
    $send = fn (string $type, array $metadata = []) => $this->actingAs($this->room['studentUser'])
        ->postJson(route('submissions.proctoring-events', $submission), ['events' => [['event_type' => $type, 'metadata' => $metadata]]])
        ->assertSuccessful();
    $count = fn () => app(App\Services\LobbyService::class)->violations(Submission::sole());

    // Fullscreen lost while the exam was opening.
    $send('fullscreen_exited', ['source' => 'monitoring_attached']);
    expect($count())->toBe(0);
    $this->travel(10)->seconds();

    // One absence: sent again after lost replies, fullscreen reported on return.
    foreach (range(1, 3) as $attempt) {
        $send('tab_hidden', ['event_id' => 'page-1'])->assertJsonPath('data.stored', $attempt === 1 ? 1 : 0);
        $this->travel(15)->seconds();
    }
    $send('tab_visible', ['event_id' => 'page-2']);
    $send('fullscreen_exited', ['event_id' => 'page-3']);
    expect($count())->toBe(1)->and(Submission::sole()->finalized_at)->toBeNull();

    // Leaving again is a second violation.
    $this->travel(10)->seconds();
    $send('tab_hidden', ['event_id' => 'page-4']);
    expect($count())->toBe(2)->and(Submission::sole()->closedReason())->toBe('violation_limit_reached');
});

test('the violation limit locks the attempt until the teacher unlocks it', function () {
    $submission = monitoredLobby($this, 'lock');
    leaveTab($this, $submission);
    $this->postJson(route('assignments.lobby.ping', $this->id))->assertJsonPath('data.locked', false);
    leaveTab($this, $submission);
    $this->postJson(route('assignments.lobby.ping', $this->id))->assertJsonPath('data.locked', true);
    $this->postJson(route('assignments.draft', $this->id), ['answers' => []])->assertStatus(422);
    $this->postJson(route('assignments.submit.store', $this->id), ['answers' => []])->assertStatus(422);

    $participant = $this->actingAs($this->room['faculty'])
        ->getJson(route('assignments.lobby.show', $this->id))
        ->assertJsonPath('data.participants.0.violations', 2)
        ->json('data.participants.0.id');
    $this->postJson(route('assignments.lobby.warn', [$this->id, $participant]), ['message' => 'Stay here.'])->assertOk();
    $this->postJson(route('assignments.lobby.unlock', [$this->id, $participant]))
        ->assertOk()->assertJsonPath('data.participants.0.locked', false);

    $warning = $this->actingAs($this->room['studentUser'])
        ->postJson(route('assignments.lobby.ping', $this->id))
        ->assertJsonPath('data.locked', false)->assertJsonPath('data.warnings.0.body', 'Stay here.')
        ->json('data.warnings.0.id');
    $this->postJson(route('assignments.lobby.ping', $this->id), ['seen' => [$warning]])
        ->assertJsonCount(0, 'data.warnings');
});

test('the violation limit can submit the attempt automatically', function () {
    $submission = monitoredLobby($this, 'submit');
    leaveTab($this, $submission);
    expect(Submission::first()->finalized_at)->toBeNull();
    $this->postJson(route('assignments.lobby.ping', $this->id))
        ->assertJsonPath('data.warnings.0.body', App\Services\LobbyService::LAST_WARNING);
    leaveTab($this, $submission);
    expect(Submission::first()->finalized_at)->not->toBeNull();

    // The submissions table counts like the lobby board and says why it closed.
    Submission::first()->proctoringEvents()->create(['event_type' => 'window_resized']);
    $this->actingAs($this->room['faculty'])
        ->getJson(route('assignments.submissions.data', $this->id))->assertOk()
        ->assertJsonPath('data.0.proctoring_alerts_count', 2)
        ->assertJsonPath('data.0.closed_reason', 'violation_limit_reached');
});

test('saving answers keeps a student online when pings are lost', function () {
    monitoredLobby($this, 'warn');
    $online = fn () => $this->actingAs($this->room['faculty'])
        ->getJson(route('assignments.lobby.show', $this->id))->json('data.participants.0.online');

    $this->travel(2)->minutes();
    expect($online())->toBeFalse();

    $this->actingAs($this->room['studentUser'])
        ->postJson(route('assignments.draft', $this->id), ['answers' => []])->assertOk();
    expect($online())->toBeTrue();
});

test('another teacher cannot act on a participant', function () {
    lobbyOpen($this)->assertOk();
    $this->actingAs($this->room['studentUser'])->postJson(route('assignments.lobby.ping', $this->id))->assertOk();
    $participant = F::enc(SessionParticipant::firstOrFail()->id);

    $other = F::classroom('PX');
    $this->actingAs($other['faculty'])
        ->postJson(route('assignments.lobby.warn', [$this->id, $participant]), ['message' => 'x'])
        ->assertForbidden();

    // Nor through an assessment of their own.
    $theirs = F::legacyMcq($other['section']);
    $this->postJson(route('assignments.lobby.store', F::enc($theirs->id)), ['duration_minutes' => 5])->assertOk();
    $this->postJson(route('assignments.lobby.warn', [F::enc($theirs->id), $participant]), ['message' => 'x'])
        ->assertNotFound();
});

test('the leaderboard appears after release and speed only breaks ties', function () {
    lobbyOpen($this)->assertOk();
    $this->postJson(route('assignments.lobby.start', $this->id))->assertOk();

    $quick = F::enrollAnotherStudent($this->room['section'], 'quick');
    $slow = F::enrollAnotherStudent($this->room['section'], 'slow');
    $answers = fn (bool $right) => ['answers' => $this->quiz->questions->mapWithKeys(fn ($question) => [
        F::enc($question->id) => F::enc($question->choices->firstWhere('is_correct', $right)->id),
    ])->all()];

    // Fastest but wrong, then two perfect scores a minute apart.
    foreach ([[$this->room['studentUser'], false], [$quick['user'], true], [$slow['user'], true]] as [$user, $right]) {
        $this->travel(1)->minutes();
        lobbyAttempt($this, $user)->assertOk();
        $this->postJson(route('assignments.submit.store', $this->id), $answers($right))->assertOk();
    }

    $mine = F::enc(Submission::where('student_id', $slow['student']->id)->value('id'));
    $this->get(route('submissions.show', $mine))->assertInertia(fn ($page) => $page->has('leaderboard', 0));

    // The teacher sees it before release, with real names.
    $this->actingAs($this->room['faculty'])->getJson(route('assignments.lobby.show', $this->id))
        ->assertJsonCount(3, 'data.leaderboard')
        ->assertJsonPath('data.leaderboard.0.name', 'Other Student quick')
        ->assertJsonPath('data.leaderboard.2.score', 0);

    Grade::query()->update(['is_released' => true]);

    $this->actingAs($slow['user'])->get(route('submissions.show', $mine))->assertInertia(fn ($page) => $page
        ->has('leaderboard', 3)
        ->where('leaderboard.0.rank', 1)
        ->where('leaderboard.1.you', true)
        ->missing('leaderboard.0.name')
        ->missing('leaderboard.0.student_id'));
});

test('released results earn badges and add up in the section standings', function () {
    $answers = fn ($quiz, int $correct) => ['answers' => $quiz->questions->values()->mapWithKeys(fn ($question, $index) => [
        F::enc($question->id) => F::enc($question->choices->firstWhere('is_correct', $index < $correct)->id),
    ])->all()];
    $other = F::enrollAnotherStudent($this->room['section'], 'rank');
    $second = F::legacyMcq($this->room['section']);

    foreach ([$this->quiz, $second] as $quiz) {
        $id = F::enc($quiz->id);
        $this->actingAs($this->room['faculty'])
            ->postJson(route('assignments.lobby.store', $id), ['duration_minutes' => 20])->assertOk();
        $this->postJson(route('assignments.lobby.start', $id))->assertOk();

        foreach ([[$this->room['studentUser'], 2], [$other['user'], 1]] as [$user, $correct]) {
            $this->travel(1)->minutes();
            $this->actingAs($user)->postJson(route('assignments.start', $id), ['terms_accepted' => true])->assertOk();
            $this->postJson(route('assignments.submit.store', $id), $answers($quiz, $correct))->assertOk();
        }
    }

    $page = route('student.submissions', F::enc($this->room['section']->id));
    $this->get($page)->assertInertia(fn ($view) => $view->has('standings', 0));

    Grade::query()->update(['is_released' => true]);

    $this->get($page)->assertInertia(fn ($view) => $view
        ->has('standings', 2)
        ->where('standings.0.points', 200)
        ->where('standings.0.badges.perfect', 2)
        ->where('standings.0.badges.fastest', 2)
        ->where('standings.1.points', 100)
        ->where('standings.1.badges', [])
        ->where('standings.1.you', true)
        ->missing('standings.0.name'));

    $this->actingAs($this->room['faculty'])
        ->get(route('sections.assignments.index', F::enc($this->room['section']->id)))
        ->assertInertia(fn ($view) => $view->where('standings.0.name', 'Test Student LB'));
});

test('the teacher can end a running session early', function () {
    lobbyOpen($this)->assertOk();
    $this->postJson(route('assignments.lobby.end', $this->id))->assertStatus(422);
    $this->postJson(route('assignments.lobby.start', $this->id))->assertOk();
    lobbyAttempt($this, $this->room['studentUser'])->assertOk();

    $other = F::classroom('EN');
    $this->actingAs($other['faculty'])->postJson(route('assignments.lobby.end', $this->id))->assertForbidden();

    $this->actingAs($this->room['faculty'])->postJson(route('assignments.lobby.end', $this->id))
        ->assertOk()->assertJsonPath('data.session.state', 'ended');
    expect(Submission::first()->finalized_at)->not->toBeNull();

    $late = F::enrollAnotherStudent($this->room['section'], 'after');
    lobbyAttempt($this, $late['user'])->assertStatus(422);
});

test('a make-up session admits only students who never started', function () {
    lobbyOpen($this, 5)->assertOk();
    $this->postJson(route('assignments.lobby.start', $this->id))->assertOk();
    $this->postJson(route('assignments.lobby.makeup', $this->id))->assertStatus(422);

    lobbyAttempt($this, $this->room['studentUser'])->assertOk();
    $this->postJson(route('assignments.submit.store', $this->id), ['answers' => $this->quiz->questions->mapWithKeys(
        fn ($question) => [F::enc($question->id) => F::enc($question->choices->first()->id)]
    )->all()])->assertOk();
    $first = Submission::firstOrFail();

    $this->travel(1)->hours();
    $this->actingAs($this->room['faculty'])
        ->postJson(route('assignments.lobby.makeup', $this->id))->assertStatus(422);

    $late = F::enrollAnotherStudent($this->room['section'], 'makeup');
    $other = F::classroom('MK');
    $this->actingAs($other['faculty'])->postJson(route('assignments.lobby.makeup', $this->id))->assertForbidden();

    $this->actingAs($this->room['faculty'])->postJson(route('assignments.lobby.makeup', $this->id))
        ->assertOk()->assertJsonPath('data.session.state', 'running')->assertJsonPath('data.session.makeup', true);

    lobbyAttempt($this, $late['user'])->assertOk();
    $this->travel(1)->minutes();
    $this->postJson(route('assignments.submit.store', $this->id), ['answers' => $this->quiz->questions->mapWithKeys(
        fn ($question) => [F::enc($question->id) => F::enc($question->choices->first()->id)]
    )->all()])->assertOk();

    // The first round's attempt is closed and unchanged.
    $this->actingAs($this->room['studentUser'])
        ->postJson(route('assignments.submit.store', $this->id), ['answers' => []])->assertStatus(422);
    expect($first->fresh()->expires_at->toIso8601String())->toBe($first->expires_at->toIso8601String());

    // Speed is counted from the make-up start, not the original one.
    $rows = collect($this->actingAs($this->room['faculty'])
        ->getJson(route('assignments.lobby.show', $this->id))->json('data.leaderboard'));
    expect($rows->firstWhere('makeup', true)['seconds'])->toBe(60)
        ->and($rows->where('makeup', false))->toHaveCount(1);
});

test('a timed heartbeat is acknowledged without being stored', function () {
    $submission = monitoredLobby($this, 'warn');
    $stored = fn () => Submission::firstOrFail()->proctoringEvents()->where('event_type', 'heartbeat')->count();
    $send = fn (array $metadata) => $this->actingAs($this->room['studentUser'])
        ->postJson(route('submissions.proctoring-events', $submission), ['events' => [
            ['event_type' => 'heartbeat', 'metadata' => $metadata],
        ]])->assertCreated();

    $send(['visible' => true])->assertJsonPath('data.stored', 0);
    expect($stored())->toBe(0);

    $send(['source' => 'monitoring_attached'])->assertJsonPath('data.stored', 1);
    expect($stored())->toBe(1);
});

test('ending a session submits every open attempt as of the end time', function () {
    lobbyOpen($this)->assertOk();
    $this->postJson(route('assignments.lobby.start', $this->id))->assertOk();
    $late = F::enrollAnotherStudent($this->room['section'], 'end');
    lobbyAttempt($this, $this->room['studentUser'])->assertOk();
    lobbyAttempt($this, $late['user'])->assertOk();
    $this->travel(2)->minutes();
    $this->freezeSecond();

    $this->actingAs($this->room['faculty'])
        ->postJson(route('assignments.lobby.end', $this->id))->assertOk();

    $attempts = Submission::all();
    expect($attempts)->toHaveCount(2)
        ->and($attempts->whereNull('finalized_at'))->toHaveCount(0)
        ->and($attempts->pluck('submitted_at')->map->toIso8601String()->unique()->all())->toBe([now()->toIso8601String()])
        ->and($attempts->pluck('expires_at')->map->toIso8601String()->unique()->all())->toBe([now()->toIso8601String()]);
});
