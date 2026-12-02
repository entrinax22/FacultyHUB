import assert from 'node:assert/strict';
import test from 'node:test';

import {
    errorsForStep,
    firstStepWithErrors,
    isTimed,
    normalizeServerErrors,
    plainText,
    stepForField,
    validateAll,
    validateDetails,
    validateQuestions,
    validateSchedule,
    warningsFor,
} from '../../resources/js/lib/assignmentWizard.ts';

const base = {
    title: 'Quiz 1',
    instructions: '<p>Answer all.</p>',
    type: 'essay',
    category: 'none',
    proctoring_enabled: false,
    duration_minutes: '',
    max_score: 100,
    passing_score: '',
    due_date: '',
    questions: [],
    structureLocked: false,
};

const mc = (overrides = {}) => ({
    type: 'multiple_choice',
    question: 'Pick one',
    points: 1,
    answer_config: { multiple_answers: false },
    choices: [
        { choice_text: 'A', is_correct: true },
        { choice_text: 'B', is_correct: false },
    ],
    ...overrides,
});

test('details need a title, a type, and readable instructions', () => {
    assert.deepEqual(validateDetails(base), {});

    const errors = validateDetails({
        ...base,
        title: '  ',
        instructions: '<p>&nbsp;</p>',
    });
    assert.deepEqual(Object.keys(errors).sort(), ['instructions', 'title']);
    assert.equal(plainText('<p><br></p>'), '');
});

test('exams and monitored quizzes need a whole-minute time limit', () => {
    assert.equal(isTimed({ ...base, category: 'exam' }), true);
    assert.equal(
        isTimed({ ...base, type: 'mcq', proctoring_enabled: true }),
        true,
    );
    // Monitoring alone does not time an essay (server rule).
    assert.equal(isTimed({ ...base, proctoring_enabled: true }), false);

    const exam = { ...base, category: 'exam' };
    assert.ok(validateSchedule(exam).duration_minutes);
    assert.ok(
        validateSchedule({ ...exam, duration_minutes: 601 }).duration_minutes,
    );
    assert.ok(
        validateSchedule({ ...exam, duration_minutes: 1.5 }).duration_minutes,
    );
    assert.deepEqual(validateSchedule({ ...exam, duration_minutes: '45' }), {});
    assert.deepEqual(validateSchedule(base), {});
});

test('essay and code need a max score; MCQ needs valid questions', () => {
    assert.ok(validateQuestions({ ...base, max_score: 0 }).max_score);

    const mcq = { ...base, type: 'mcq' };
    assert.equal(
        validateQuestions(mcq).questions,
        'Add at least one question.',
    );

    const errors = validateQuestions({
        ...mcq,
        questions: [
            mc({
                choices: [
                    { choice_text: 'A', is_correct: false },
                    { choice_text: '', is_correct: false },
                ],
            }),
        ],
    });
    assert.ok(errors['questions.0.choices']);
    assert.ok(errors['questions.0.choices.1.choice_text']);

    const noCorrect = validateQuestions({
        ...mcq,
        questions: [
            mc({
                choices: [
                    { choice_text: 'A', is_correct: false },
                    { choice_text: 'B', is_correct: false },
                ],
            }),
        ],
    });
    assert.match(noCorrect['questions.0.choices'], /correct answer/);

    assert.deepEqual(validateQuestions({ ...mcq, questions: [mc()] }), {});
});

test('mixed questions are checked per type', () => {
    const mixed = {
        ...base,
        type: 'mixed',
        questions: [
            mc({ points: 0 }),
            {
                type: 'identification',
                question: 'Capital?',
                points: 2,
                answer_config: { accepted_answers: [' '] },
                choices: [],
            },
            {
                type: 'enumeration',
                question: 'Colors',
                points: 3,
                answer_config: {
                    items: [
                        { accepted_answers: ['red'] },
                        { accepted_answers: [''] },
                    ],
                },
                choices: [],
            },
            {
                type: 'essay',
                question: 'Explain.',
                points: 5,
                answer_config: { guidelines: '' },
                choices: [],
            },
        ],
    };
    const errors = validateQuestions(mixed);

    assert.deepEqual(Object.keys(errors).sort(), [
        'questions.0.points',
        'questions.1.answer_config.accepted_answers',
        'questions.2.answer_config.items',
    ]);
});

test('locked structures skip question checks', () => {
    assert.deepEqual(
        validateQuestions({ ...base, type: 'mixed', structureLocked: true }),
        {},
    );
});

test('server error keys map to the step that shows them', () => {
    assert.equal(stepForField('title'), 'details');
    assert.equal(stepForField('component_id'), 'details');
    assert.equal(stepForField('duration_minutes'), 'schedule');
    assert.equal(stepForField('questions.3.answer_config.items'), 'questions');
    assert.equal(stepForField('max_score'), 'questions');
    assert.equal(stepForField('something_else'), 'review');

    assert.equal(
        firstStepWithErrors({ max_score: 'x', due_date: 'y' }),
        'schedule',
    );
    assert.equal(firstStepWithErrors({}), null);
    assert.deepEqual(errorsForStep({ title: 'a', max_score: 'b' }, 'details'), {
        title: 'a',
    });
    assert.deepEqual(normalizeServerErrors({ title: ['First', 'Second'] }), {
        title: 'First',
    });
});

test('validateAll collects every step and warnings do not block', () => {
    const errors = validateAll({
        ...base,
        title: '',
        category: 'exam',
        max_score: '',
    });
    assert.deepEqual(Object.keys(errors).sort(), [
        'duration_minutes',
        'max_score',
        'title',
    ]);

    const warnings = warningsFor(
        { ...base, due_date: '2020-01-01T10:00', passing_score: 150 },
        new Date('2026-12-02T00:00:00Z'),
    );
    assert.equal(warnings.length, 2);
});
