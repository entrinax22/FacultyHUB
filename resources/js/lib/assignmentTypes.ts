export type AssignmentChoice = {
    id?: string;
    choice_text: string;
    is_correct: boolean;
};

export type QuestionType =
    | 'multiple_choice'
    | 'identification'
    | 'enumeration'
    | 'essay';

export type EnumerationItem = {
    accepted_answers: string[];
};

/**
 * Per-type answer configuration. Only the keys for the question's type are
 * used: multiple_answers (multiple choice), accepted_answers
 * (identification), items + ordered (enumeration), guidelines (essay).
 */
export type AnswerConfig = {
    multiple_answers?: boolean;
    accepted_answers?: string[];
    items?: EnumerationItem[];
    ordered?: boolean;
    guidelines?: string | null;
};

export type AssignmentQuestion = {
    id?: string;
    /** Builder-only stable key for new questions (not sent meaningfully). */
    key?: string;
    type?: QuestionType;
    question: string;
    points: number;
    answer_config?: AnswerConfig | null;
    choices: AssignmentChoice[];
};

export type AssignmentDraft = {
    title: string;
    type: 'essay' | 'mcq' | 'code' | 'mixed';
    category: 'quiz' | 'exam' | 'activity' | 'project' | null;
    language: string | null;
    instructions: string;
    rubric: string;
    questions: AssignmentQuestion[];
};

export const QUESTION_TYPE_LABELS: Record<QuestionType, string> = {
    multiple_choice: 'Multiple choice',
    identification: 'Identification',
    enumeration: 'Enumeration',
    essay: 'Essay',
};

/**
 * Student answer value per question type, keyed by encrypted question id:
 * multiple choice -> encrypted choice ids, identification/essay -> text,
 * enumeration -> one text per expected item.
 */
export type MixedAnswerValue = string | string[];
export type MixedAnswers = Record<string, MixedAnswerValue>;

/** Question as the student player receives it (no answer key). */
export type PlayerQuestion = {
    id: string;
    question: string;
    points: number | string;
    type?: QuestionType;
    multiple_answers?: boolean;
    expected_count?: number | null;
    ordered?: boolean | null;
    choices: { id: string; choice_text: string }[];
};

let keySequence = 0;

export function newQuestionKey(): string {
    keySequence += 1;

    return `q-${Date.now().toString(36)}-${keySequence}`;
}

export function blankQuestion(type: QuestionType): AssignmentQuestion {
    const base = { key: newQuestionKey(), type, question: '', points: 1 };

    switch (type) {
        case 'multiple_choice':
            return {
                ...base,
                answer_config: { multiple_answers: false },
                choices: [
                    { choice_text: '', is_correct: true },
                    { choice_text: '', is_correct: false },
                ],
            };
        case 'identification':
            return {
                ...base,
                answer_config: { accepted_answers: [''] },
                choices: [],
            };
        case 'enumeration':
            return {
                ...base,
                points: 3,
                answer_config: {
                    ordered: false,
                    items: [
                        { accepted_answers: [''] },
                        { accepted_answers: [''] },
                        { accepted_answers: [''] },
                    ],
                },
                choices: [],
            };
        case 'essay':
            return {
                ...base,
                points: 5,
                answer_config: { guidelines: '' },
                choices: [],
            };
    }
}

/** Whether an answer value counts as answered. */
export function isAnswered(value: MixedAnswerValue | undefined): boolean {
    if (value === undefined) {
        return false;
    }

    if (Array.isArray(value)) {
        return value.some((item) => item.trim() !== '');
    }

    return value.trim() !== '';
}
