<?php

use App\Models\Submission;
use Tests\Support\AssessmentFixtures as F;

beforeEach(function () {
    $this->room = F::classroom('WF');
    $this->quiz = F::legacyMcq($this->room['section'], ['requires_lobby' => true]);
    $this->id = F::enc($this->quiz->id);
});

function start($test)
{
    return $test->actingAs($test->room['studentUser'])
        ->postJson(route('assignments.start', $test->id), ['terms_accepted' => true]);
}

function teacher($test, string $action, array $data = [], string $method = 'post')
{
    return $test->actingAs($test->room['faculty'])
        ->{$method.'Json'}(route("assignments.lobby.{$action}", ['id' => $test->id]), $data);
}

function openAndStart($test): void
{
    teacher($test, 'store', ['duration_minutes' => 30])->assertOk();
    teacher($test, 'start')->assertOk();
}

function answers($test, array $extra = []): array
{
    $question = $test->quiz->questions()->first();

    return ['answers' => [F::enc($question->id) => F::enc($question->choices()->first()->id)], ...$extra];
}

test('nothing can be started or submitted before the required lobby opens', function () {
    start($this)->assertStatus(422)->assertJsonPath('message', 'Your teacher has not opened the lobby yet.');

    $this->actingAs($this->room['studentUser'])
        ->postJson(route('assignments.submit.store', $this->id), answers($this))
        ->assertStatus(422);
    $this->get(route('assignments.submit', $this->id))->assertRedirect(route('assignments.lobby.join', $this->id));
    $this->get(route('assignments.lobby.join', $this->id))->assertOk();

    expect(Submission::count())->toBe(0);

    openAndStart($this);
    start($this)->assertOk();
});

test('a make-up session admits only the students the teacher picks', function () {
    $other = F::enrollAnotherStudent($this->room['section'], 'WF2');
    openAndStart($this);
    teacher($this, 'end')->assertOk();

    $board = teacher($this, 'show', method: 'get')->assertOk();
    expect($board->json('data.missed_students'))->toHaveCount(2);

    teacher($this, 'makeup', ['students' => [F::enc($other['student']->id)]])->assertOk();

    start($this)->assertStatus(422)->assertJsonPath('message', 'You are not on the list for this make-up session.');
    $this->actingAs($other['user'])
        ->postJson(route('assignments.start', $this->id), ['terms_accepted' => true])
        ->assertOk();
});

test('a student who cannot start waits in the lobby until a make-up admits them', function () {
    $student = fn () => $this->actingAs($this->room['studentUser']);
    $inLobby = function (string $reason) use ($student) {
        $student()->get(route('assignments.submit', $this->id))
            ->assertRedirect(route('assignments.lobby.join', $this->id));
        $this->get(route('assignments.lobby.join', $this->id))->assertOk();
        $this->postJson(route('assignments.lobby.ping', $this->id))->assertJsonPath('data.wait_reason', $reason);
        start($this)->assertStatus(422)->assertJsonPath('data.lobby', true);
    };
    $other = F::enrollAnotherStudent($this->room['section'], 'WF3');

    teacher($this, 'store', ['duration_minutes' => 30])->assertOk();
    $inLobby('waiting');
    teacher($this, 'start')->assertOk();
    teacher($this, 'end')->assertOk();
    $inLobby('ended');
    teacher($this, 'makeup', ['students' => [F::enc($other['student']->id)]])->assertOk();
    $inLobby('excluded');
    teacher($this, 'end')->assertOk();
    teacher($this, 'makeup', ['students' => [F::enc($this->room['student']->id)]])->assertOk();

    $student()->postJson(route('assignments.lobby.ping', $this->id))->assertJsonPath('data.wait_reason', null);
    $this->get(route('assignments.submit', $this->id))->assertOk();
    start($this)->assertOk();
});

test('a "time is up" submit is refused while the server still has time', function () {
    openAndStart($this);
    start($this)->assertOk();

    $this->postJson(route('assignments.submit.store', $this->id), answers($this, ['time_up' => true]))
        ->assertStatus(409);
    expect(Submission::sole()->finalized_at)->toBeNull();

    $this->travel(30)->minutes();

    $this->postJson(route('assignments.submit.store', $this->id), answers($this, ['time_up' => true]))
        ->assertOk();
    expect(Submission::sole()->closedReason())->toBe('time_expired');
});

test('a student asks for a retake, and the teacher declines or reopens', function () {
    openAndStart($this);
    start($this)->assertOk();
    $this->postJson(route('assignments.submit.store', $this->id), answers($this))->assertOk();

    $submission = Submission::sole();
    $id = F::enc($submission->id);
    $ask = fn () => $this->actingAs($this->room['studentUser'])
        ->postJson(route('submissions.retake-request', $id), ['reason' => 'My phone closed the page.']);

    $ask()->assertOk();
    $ask()->assertStatus(422);

    // Told once, not again by the refused repeat.
    $notices = $this->room['faculty']->notifications()->get()->where('data.title', 'Retake requested');
    expect($notices)->toHaveCount(1)
        ->and($notices->first()->data['url'])->toStartWith('/assignments/');

    $row = teacher($this, 'show', method: 'get')->json('data.participants.0');
    expect($row['retake_request'])->toBe('My phone closed the page.');

    $this->actingAs(F::classroom('WFX')['faculty'])
        ->postJson(route('submissions.retake-decline', $id))->assertForbidden();
    $this->actingAs($this->room['faculty'])->postJson(route('submissions.retake-decline', $id))->assertOk();
    expect($submission->refresh()->retakeStatus())->toBe('declined');
    $ask()->assertStatus(422);

    $this->actingAs($this->room['faculty'])->postJson(route('submissions.reopen', $id))->assertOk();
    expect($submission->refresh()->retakeStatus())->toBe('reopened');
});

test('an assessment cannot be unpublished while a student is taking it', function () {
    openAndStart($this);
    start($this)->assertOk();

    $this->actingAs($this->room['faculty'])
        ->postJson(route('assignments.toggle-publish', $this->id))
        ->assertStatus(422);
    expect($this->quiz->refresh()->is_published)->toBeTrue();
});

test('the backup fingerprint is the same before and after the questions are revealed', function () {
    openAndStart($this);
    $key = fn () => $this->actingAs($this->room['studentUser'])
        ->get(route('assignments.submit', $this->id))
        ->viewData('page')['props']['structure_key'];

    $before = $key();
    start($this)->assertOk();

    expect($key())->toBe($before);
});

test('lobby answers are checked automatically and the teacher can change any score', function () {
    $mixed = F::createMixed($this, $this->room, ['title' => 'Mixed in lobby']);
    $this->quiz = $mixed;
    $this->id = F::enc($mixed->id);
    openAndStart($this);
    start($this)->assertOk();

    $answers = F::mixedAnswers($mixed, [0 => ['2', '3'], 1 => 'Manilla', 3 => 'Plants turn light into food.']);
    $this->postJson(route('assignments.draft', $this->id), ['answers' => $answers])->assertOk();
    // The teacher ends the session: the saved answers are submitted and checked.
    teacher($this, 'end')->assertOk();

    $submission = Submission::sole();
    $score = fn (int $index) => $submission->questionResults()
        ->where('question_id', $mixed->questions[$index]->id)->sole()->effectiveScore();
    expect($score(0))->toBe(4.0)->and($score(1))->toBe(0.0);

    $grade = fn (?float $identification) => $this->actingAs($this->room['faculty'])
        ->postJson(route('submissions.approve', F::enc($submission->id)), ['question_scores' => [
            F::enc($mixed->questions[1]->id) => ['score' => $identification],
            F::enc($mixed->questions[3]->id) => ['score' => 5],
        ]])->assertOk();

    $grade(2);
    expect($score(1))->toBe(2.0)->and((float) $submission->grade()->sole()->raw_score)->toBe(11.0);

    // Blank goes back to the system's score.
    $grade(null);
    expect($score(1))->toBe(0.0)->and((float) $submission->grade()->sole()->raw_score)->toBe(9.0);
});

test('monitoring events are limited in size and number', function () {
    $this->quiz->update(['proctoring_enabled' => true]);
    openAndStart($this);
    start($this)->assertOk();
    $url = route('submissions.proctoring-events', F::enc(Submission::sole()->id));
    $send = fn (string $source) => $this->postJson($url, ['events' => [
        ['event_type' => 'tab_visible', 'metadata' => ['source' => $source]],
    ]]);

    $send(str_repeat('x', 1001))->assertStatus(422);

    foreach (range(1, 59) as $ignored) {
        $send('window_focus')->assertCreated();
    }

    $send('window_focus')->assertStatus(429);
});
