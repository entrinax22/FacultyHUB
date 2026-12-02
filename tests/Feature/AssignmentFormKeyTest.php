<?php

use Tests\Support\AssessmentFixtures as F;

/*
 * The assignment form keeps an in-tab recovery copy under a server-made key.
 * Encrypted ids change on every load, so the key must not.
 */

function formKeyFor($test, string $url): string
{
    return $test->get($url)->assertOk()->viewData('page')['props']['form_key'];
}

test('the form key is stable across loads and differs per assignment, section, and user', function () {
    $room = F::classroom('FK');
    $quiz = F::legacyMcq($room['section']);
    $this->actingAs($room['faculty']);

    $create = route('sections.assignments.create', F::enc($room['section']->id));
    $edit = route('assignments.edit', F::enc($quiz->id));

    $createKey = formKeyFor($this, $create);
    $editKey = formKeyFor($this, $edit);

    expect(formKeyFor($this, route('sections.assignments.create', F::enc($room['section']->id))))->toBe($createKey)
        ->and(formKeyFor($this, route('assignments.edit', F::enc($quiz->id))))->toBe($editKey)
        ->and($editKey)->not->toBe($createKey)
        ->and($editKey)->toMatch('/^[a-f0-9]{32}$/');

    $other = F::classroom('FK2');
    $this->actingAs($other['faculty']);
    expect(formKeyFor($this, route('sections.assignments.create', F::enc($other['section']->id))))->not->toBe($createKey);
});
