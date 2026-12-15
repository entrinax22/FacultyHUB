/**
 * Steps and client-side checks for the assignment form wizard.
 *
 * Kept free of Vue and app imports so the rules can be unit tested. The
 * checks mirror the server's rules (AssignmentController and
 * AssessmentQuestionService) and use the same error keys, so client and
 * server errors appear on the same fields. The server stays authoritative.
 */

export type WizardStepId = 'details' | 'schedule' | 'questions' | 'review';

export const WIZARD_STEP_IDS: WizardStepId[] = [
    'details',
    'schedule',
    'questions',
    'review',
];

export type WizardErrors = Record<string, string>;

type ChoiceLike = { choice_text: string; is_correct: boolean };

type QuestionLike = {
    type?: string;
    question: string;
    points: number | string;
    answer_config?: {
        accepted_answers?: string[];
        items?: { accepted_answers: string[] }[];
    } | null;
    choices: ChoiceLike[];
};

export type WizardState = {
    title: string;
    instructions: string;
    type: string;
    category: string;
    proctoring_enabled: boolean;
    duration_minutes: number | string;
    max_score: number | string;
    passing_score: number | string;
    due_date: string;
    questions: QuestionLike[];
    /** Students have started: questions and points cannot change. */
    structureLocked: boolean;
};

const MAX_QUESTION_POINTS = 1000;
const MAX_QUESTIONS = 200;

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/** Readable text of rich-text HTML (tags and entities removed). */
export function plainText(html: string): string {
    return html
        .replace(/<[^>]*>/g, ' ')
        .replace(/&nbsp;|&#160;/gi, ' ')
        .replace(/&[a-z]+;|&#\d+;/gi, 'x')
        .trim();
}

function isBlank(value: unknown): boolean {
    return value === null || value === undefined || String(value).trim() === '';
}

function numberOrNull(value: unknown): number | null {
    if (isBlank(value)) {
        return null;
    }

    const parsed = Number(value);

    return Number.isFinite(parsed) ? parsed : null;
}

export function isQuestionBased(type: string): boolean {
    return type === 'mcq' || type === 'mixed';
}

/** Exams and monitored quizzes need a time limit (server rule). */
export function isTimed(
    state: Pick<WizardState, 'type' | 'category' | 'proctoring_enabled'>,
): boolean {
    return (
        state.category === 'exam' ||
        (isQuestionBased(state.type) && Boolean(state.proctoring_enabled))
    );
}

/*
|--------------------------------------------------------------------------
| Step checks
|--------------------------------------------------------------------------
*/

export function validateDetails(state: WizardState): WizardErrors {
    const errors: WizardErrors = {};

    if (isBlank(state.title)) {
        errors.title = 'Enter a title.';
    } else if (state.title.trim().length > 255) {
        errors.title = 'The title must not exceed 255 characters.';
    }

    if (!['essay', 'mcq', 'code', 'mixed'].includes(state.type)) {
        errors.type = 'Choose an assignment type.';
    }

    if (plainText(state.instructions ?? '') === '') {
        errors.instructions = 'Write the instructions students will follow.';
    }

    return errors;
}

export function validateSchedule(state: WizardState): WizardErrors {
    const errors: WizardErrors = {};

    // Locked once students have attempts: the server keeps the stored time
    // limit (a legacy Exam may have none) and refuses any change.
    if (isTimed(state) && !state.structureLocked) {
        const minutes = numberOrNull(state.duration_minutes);

        if (
            minutes === null ||
            !Number.isInteger(minutes) ||
            minutes < 1 ||
            minutes > 600
        ) {
            errors.duration_minutes =
                'Set a time limit between 1 and 600 whole minutes.';
        }
    }

    return errors;
}

function validateChoiceQuestion(
    question: QuestionLike,
    key: string,
    label: string,
    errors: WizardErrors,
    legacy: boolean,
): void {
    const filled = question.choices.filter(
        (choice) => !isBlank(choice.choice_text),
    );

    if (legacy) {
        question.choices.forEach((choice, index) => {
            if (isBlank(choice.choice_text)) {
                errors[`${key}.choices.${index}.choice_text`] =
                    'Enter the choice text.';
            }
        });
    }

    if (filled.length < 2) {
        errors[`${key}.choices`] = `${label}: add at least two choices.`;
    } else if (!question.choices.some((choice) => choice.is_correct)) {
        errors[`${key}.choices`] =
            `${label}: mark at least one correct answer.`;
    }
}

export function validateQuestions(state: WizardState): WizardErrors {
    const errors: WizardErrors = {};

    if (!isQuestionBased(state.type)) {
        const max = numberOrNull(state.max_score);

        if (!state.structureLocked && (max === null || max < 1)) {
            errors.max_score = 'Set a maximum score of at least 1.';
        }
    }

    const passing = numberOrNull(state.passing_score);

    if (!isBlank(state.passing_score) && (passing === null || passing < 0)) {
        errors.passing_score = 'The passing score cannot be negative.';
    }

    if (!isQuestionBased(state.type) || state.structureLocked) {
        return errors;
    }

    if (state.type === 'mcq') {
        const max = numberOrNull(state.max_score);

        if (max === null || max < 1) {
            errors.max_score = 'Set a maximum score of at least 1.';
        }
    }

    if (state.questions.length === 0) {
        errors.questions = 'Add at least one question.';

        return errors;
    }

    if (state.questions.length > MAX_QUESTIONS) {
        errors.questions = `An assessment can have at most ${MAX_QUESTIONS} questions.`;
    }

    state.questions.forEach((question, index) => {
        const key = `questions.${index}`;
        const label = `Question ${index + 1}`;
        const type = question.type ?? 'multiple_choice';

        if (isBlank(question.question)) {
            errors[`${key}.question`] = `${label}: enter the question.`;
        }

        const points = numberOrNull(question.points);

        if (state.type === 'mixed') {
            if (
                points === null ||
                points < 0.5 ||
                points > MAX_QUESTION_POINTS
            ) {
                errors[`${key}.points`] =
                    `${label}: points must be between 0.5 and ${MAX_QUESTION_POINTS}.`;
            }
        } else if (
            !isBlank(question.points) &&
            (points === null || points < 0.5)
        ) {
            errors[`${key}.points`] = `${label}: points must be at least 0.5.`;
        }

        if (state.type === 'mcq' || type === 'multiple_choice') {
            validateChoiceQuestion(
                question,
                key,
                label,
                errors,
                state.type === 'mcq',
            );
        } else if (type === 'identification') {
            const answers = question.answer_config?.accepted_answers ?? [];

            if (!answers.some((answer) => !isBlank(answer))) {
                errors[`${key}.answer_config.accepted_answers`] =
                    `${label}: add at least one accepted answer.`;
            }
        } else if (type === 'enumeration') {
            const items = question.answer_config?.items ?? [];

            if (
                items.length === 0 ||
                items.some(
                    (item) =>
                        !item.accepted_answers.some(
                            (answer) => !isBlank(answer),
                        ),
                )
            ) {
                errors[`${key}.answer_config.items`] =
                    `${label}: give every item at least one accepted answer.`;
            }
        }
    });

    return errors;
}

export function validateStep(
    step: WizardStepId,
    state: WizardState,
): WizardErrors {
    switch (step) {
        case 'details':
            return validateDetails(state);
        case 'schedule':
            return validateSchedule(state);
        case 'questions':
            return validateQuestions(state);
        default:
            return {};
    }
}

/** Every problem that blocks saving, across all steps. */
export function validateAll(state: WizardState): WizardErrors {
    return {
        ...validateDetails(state),
        ...validateSchedule(state),
        ...validateQuestions(state),
    };
}

/** Points worth a second look that do not block saving. */
export function warningsFor(
    state: WizardState,
    now: Date = new Date(),
): string[] {
    const warnings: string[] = [];
    const due = state.due_date ? new Date(state.due_date) : null;

    if (due && !Number.isNaN(due.getTime()) && due.getTime() < now.getTime()) {
        warnings.push(
            'The due date is in the past, so students cannot submit.',
        );
    }

    const passing = numberOrNull(state.passing_score);
    const max =
        state.type === 'mixed'
            ? state.questions.reduce(
                  (sum, question) => sum + (Number(question.points) || 0),
                  0,
              )
            : numberOrNull(state.max_score);

    if (passing !== null && max !== null && passing > max) {
        warnings.push(
            `The passing score (${passing}) is higher than the maximum score (${max}).`,
        );
    }

    return warnings;
}

/*
|--------------------------------------------------------------------------
| Errors -> steps
|--------------------------------------------------------------------------
*/

const DETAIL_FIELDS = [
    'title',
    'instructions',
    'type',
    'category',
    'period',
    'component_id',
    'module_id',
    'language',
];

const SCHEDULE_FIELDS = [
    'due_date',
    'answer_release_at',
    'duration_minutes',
    'proctoring_enabled',
    'allow_question_skipping',
    'shuffle_questions',
    'shuffle_choices',
    'requires_lobby',
];

const QUESTION_FIELDS = ['rubric', 'max_score', 'passing_score'];

/** The step that shows a field (server or client error key). */
export function stepForField(key: string): WizardStepId {
    const root = key.split('.')[0];

    if (DETAIL_FIELDS.includes(root)) {
        return 'details';
    }

    if (SCHEDULE_FIELDS.includes(root)) {
        return 'schedule';
    }

    if (root === 'questions' || QUESTION_FIELDS.includes(root)) {
        return 'questions';
    }

    return 'review';
}

/** The earliest step that has at least one of the given errors. */
export function firstStepWithErrors(errors: WizardErrors): WizardStepId | null {
    const steps = new Set(Object.keys(errors).map(stepForField));

    return WIZARD_STEP_IDS.find((step) => steps.has(step)) ?? null;
}

/** Errors that belong to one step. */
export function errorsForStep(
    errors: WizardErrors,
    step: WizardStepId,
): WizardErrors {
    return Object.fromEntries(
        Object.entries(errors).filter(([key]) => stepForField(key) === step),
    );
}

/** Laravel returns arrays of messages; keep the first one per field. */
export function normalizeServerErrors(
    errors: Record<string, string | string[] | undefined> | null | undefined,
): WizardErrors {
    const result: WizardErrors = {};

    for (const [key, value] of Object.entries(errors ?? {})) {
        const message = Array.isArray(value) ? value[0] : value;

        if (message) {
            result[key] = message;
        }
    }

    return result;
}
