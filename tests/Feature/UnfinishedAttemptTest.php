<?php

use App\Models\Submission;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Page;
use Tests\Support\AssessmentFixtures as F;

beforeEach(function () {
    $this->room = F::classroom('UA');
    $this->quiz = F::legacyMcq($this->room['section'], ['category' => 'exam', 'duration_minutes' => 30]);
    $this->id = F::enc($this->quiz->id);
    $this->actingAs($this->room['studentUser'])
        ->postJson(route('assignments.start', $this->id), ['terms_accepted' => true])->assertOk();
});

test('a student who leaves a running exam can go back to it', function () {
    $this->get(route('student.submissions', F::enc($this->room['section']->id)))->assertOk()
        ->assertInertia(fn (Page $page) => $page
            ->where('assignments.0.my_submission.submitted_at', null));

    $this->get(route('submissions.show', F::enc(Submission::sole()->id)))
        ->assertRedirectContains('/submit');
    expect(Submission::sole()->finalized_at)->toBeNull();
});

test('the teacher does not see a running exam as submitted', function () {
    $this->actingAs($this->room['faculty'])
        ->getJson(route('assignments.submissions.data', $this->id))->assertOk()
        ->assertJsonPath('data.0.submitted_at', null)
        ->assertJsonPath('data.0.in_progress', true);
});

test('an expired page is an error for background requests, never a success', function () {
    Route::post('/_expired', fn () => abort(419))->middleware('web');

    $this->postJson('/_expired')->assertStatus(419)->assertJsonPath('success', false);
    $this->post('/_expired')->assertRedirect();
});
