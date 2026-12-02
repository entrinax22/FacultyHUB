/**
 * Shared display vocabulary for assignments: labels, restrained status
 * tones and due-date wording. Presentation only; no business rules.
 */
import {
    AlignLeft,
    CircleDot,
    ListOrdered,
    TextCursorInput,
} from 'lucide-vue-next';
import type { Component } from 'vue';
import type { QuestionType } from '@/lib/assignmentTypes';

export type AssignmentType = 'essay' | 'mcq' | 'code' | 'mixed';
export type AssignmentCategory = 'quiz' | 'exam' | 'activity' | 'project';

export const ASSIGNMENT_TYPE_LABELS: Record<string, string> = {
    essay: 'Essay',
    mcq: 'Multiple choice',
    code: 'Programming',
    mixed: 'Mixed questions',
};

export const CATEGORY_LABELS: Record<string, string> = {
    quiz: 'Quiz',
    exam: 'Exam',
    activity: 'Activity',
    project: 'Project',
};

/** One muted accent per category: a dot plus tinted text, never a fill. */
export const CATEGORY_DOT: Record<string, string> = {
    quiz: 'bg-violet-500',
    exam: 'bg-rose-500',
    activity: 'bg-emerald-500',
    project: 'bg-amber-500',
};

export function assignmentTypeLabel(type: string | null | undefined): string {
    return type ? (ASSIGNMENT_TYPE_LABELS[type] ?? type) : '';
}

export function categoryLabel(category: string | null | undefined): string {
    return category ? (CATEGORY_LABELS[category] ?? category) : 'Assignment';
}

export type Tone = 'neutral' | 'info' | 'warning' | 'success' | 'danger';

/** Badge classes per tone; tuned for contrast in both themes. */
export const TONE_CLASSES: Record<Tone, string> = {
    neutral: 'border-border bg-muted/60 text-muted-foreground',
    info: 'border-sky-200 bg-sky-50 text-sky-800 dark:border-sky-500/30 dark:bg-sky-500/10 dark:text-sky-200',
    warning:
        'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200',
    success:
        'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-200',
    danger: 'border-red-200 bg-red-50 text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-200',
};

/** Faculty-facing submission states. */
export const SUBMISSION_STATUS: Record<string, { label: string; tone: Tone }> =
    {
        pending: { label: 'Needs review', tone: 'warning' },
        grading: { label: 'AI grading', tone: 'info' },
        graded: { label: 'Ready to approve', tone: 'info' },
        approved: { label: 'Approved', tone: 'success' },
    };

export function submissionStatus(status: string | null | undefined): {
    label: string;
    tone: Tone;
} {
    return (
        SUBMISSION_STATUS[status ?? ''] ?? {
            label: status ?? 'Unknown',
            tone: 'neutral',
        }
    );
}

/** Student-facing wording for a submitted piece of work. */
export function studentSubmissionStatus(
    status: string | null | undefined,
    gradeReleased: boolean,
): { label: string; tone: Tone } {
    switch (status) {
        case 'approved':
            return gradeReleased
                ? { label: 'Graded', tone: 'success' }
                : { label: 'Graded, not released', tone: 'neutral' };
        case 'grading':
            return { label: 'Being graded', tone: 'info' };
        case 'graded':
            return { label: 'Under review', tone: 'info' };
        default:
            return { label: 'Submitted', tone: 'info' };
    }
}

const DAY = 86_400_000;

/** Short absolute date, e.g. "Dec 4, 2026, 5:00 PM". */
export function formatDateTime(value: string | null | undefined): string {
    if (!value) {
        return '—';
    }

    return new Date(value).toLocaleString(undefined, {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
    });
}

export type DueInfo = {
    /** Relative wording, e.g. "Due tomorrow", "Overdue by 2 days". */
    label: string;
    /** Full date for titles and screen readers. */
    full: string;
    tone: Tone;
    pastDue: boolean;
};

export function dueInfo(
    value: string | null | undefined,
    now: Date = new Date(),
): DueInfo {
    if (!value) {
        return {
            label: 'No deadline',
            full: 'No deadline',
            tone: 'neutral',
            pastDue: false,
        };
    }

    const due = new Date(value);
    const diff = due.getTime() - now.getTime();
    const full = formatDateTime(value);

    if (diff < 0) {
        const days = Math.floor(-diff / DAY);

        return {
            label:
                days === 0
                    ? 'Closed today'
                    : `Closed ${days} day${days === 1 ? '' : 's'} ago`,
            full,
            tone: 'neutral',
            pastDue: true,
        };
    }

    const hours = diff / 3_600_000;

    if (hours < 24) {
        return {
            label:
                hours < 1
                    ? 'Due within the hour'
                    : `Due in ${Math.floor(hours)} hour${Math.floor(hours) === 1 ? '' : 's'}`,
            full,
            tone: 'danger',
            pastDue: false,
        };
    }

    const days = Math.ceil(diff / DAY);

    return {
        label: days === 1 ? 'Due tomorrow' : `Due in ${days} days`,
        full,
        tone: days <= 3 ? 'warning' : 'neutral',
        pastDue: false,
    };
}

/** Per question type: icon and a quiet left-edge accent. */
export const QUESTION_TYPE_META: Record<
    QuestionType,
    { icon: Component; accent: string; text: string }
> = {
    multiple_choice: {
        icon: CircleDot,
        accent: 'border-l-sky-500',
        text: 'text-sky-700 dark:text-sky-300',
    },
    identification: {
        icon: TextCursorInput,
        accent: 'border-l-violet-500',
        text: 'text-violet-700 dark:text-violet-300',
    },
    enumeration: {
        icon: ListOrdered,
        accent: 'border-l-amber-500',
        text: 'text-amber-700 dark:text-amber-300',
    },
    essay: {
        icon: AlignLeft,
        accent: 'border-l-emerald-500',
        text: 'text-emerald-700 dark:text-emerald-300',
    },
};
