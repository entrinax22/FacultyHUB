<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import {
    AlertTriangle,
    Check,
    ChevronLeft,
    ChevronRight,
    ClipboardList,
    Eye,
    Pencil,
} from 'lucide-vue-next';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import { toast } from 'vue-sonner';

import MixedQuestionBuilder from '@/components/assessment/builder/MixedQuestionBuilder.vue';
import QuestionInput from '@/components/assessment/player/QuestionInput.vue';
import AssignmentDraftImport from '@/components/assignments/AssignmentDraftImport.vue';
import AssignmentQuestionBuilder from '@/components/assignments/AssignmentQuestionBuilder.vue';
import FormField from '@/components/FormField.vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/PageHeader.vue';
import RichTextEditor from '@/components/RichTextEditor.vue';
import SectionBackLink from '@/components/SectionBackLink.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { confirmAction } from '@/composables/useConfirmDialog';
import { QUESTION_TYPE_LABELS, newQuestionKey } from '@/lib/assignmentTypes';
import type {
    AssignmentDraft,
    AssignmentQuestion,
    MixedAnswerValue,
    PlayerQuestion,
    QuestionType,
} from '@/lib/assignmentTypes';
import {
    WIZARD_STEP_IDS,
    errorsForStep,
    firstStepWithErrors,
    isTimed,
    normalizeServerErrors,
    validateAll,
    validateStep,
    warningsFor,
} from '@/lib/assignmentWizard';
import type { WizardErrors, WizardStepId } from '@/lib/assignmentWizard';
import { showApiError, showApiToast } from '@/lib/flashToast';

type Module = {
    id: string;
    title: string;
};

type GradingComponent = {
    id: string;
    name: string;
    period: string | null;
    weight_percentage: number;
};

type Section = {
    id: string;
    name: string;
    schedule?: string | null;
    subject: {
        id?: string;
        code: string;
        name: string;
    };
    semester: {
        id?: string;
        name: string;
        school_year: string;
    };
};

type Assignment = {
    id: string;
    title: string;
    instructions: string;
    type: string;
    period: string | null;
    category: string | null;
    component_id: string | null;
    due_date: string | null;
    max_score: number;
    passing_score: number | null;
    is_published: boolean;
    rubric: string | null;
    language: string | null;
    answer_release_at: string | null;
    module_id: string | null;
    duration_minutes: number | null;
    proctoring_enabled: boolean;
    allow_question_skipping: boolean;
    shuffle_questions: boolean;
    shuffle_choices: boolean;
    requires_lobby: boolean;
    submissions_count?: number;
    questions: AssignmentQuestion[];
};

type AssignmentForm = {
    title: string;
    instructions: string;
    type: string;
    period: string;
    category: string;
    component_id: string;
    due_date: string;
    max_score: number | string;
    passing_score: number | string;
    is_published: boolean;
    rubric: string;
    language: string;
    answer_release_at: string;
    module_id: string;
    duration_minutes: number | string;
    proctoring_enabled: boolean;
    allow_question_skipping: boolean;
    shuffle_questions: boolean;
    shuffle_choices: boolean;
    requires_lobby: boolean;
    questions: AssignmentQuestion[];
};

const props = defineProps<{
    section: Section;
    modules: Module[];
    components: GradingComponent[];
    assignment?: Assignment;
    /** Stable server-made key for the in-tab recovery copy. */
    form_key?: string;
}>();

const backToAssignments =
    new URLSearchParams(usePage().url.split('?')[1] ?? '').get('back') ===
    'assignments';
const backToAssignment = Boolean(props.assignment && !backToAssignments);
const formBackHref =
    props.assignment && backToAssignment
        ? `/assignments/${props.assignment.id}`
        : `/sections/${props.section.id}/assignments`;

function toLocalDateTimeInput(value: string | null | undefined): string {
    if (!value) {
        return '';
    }

    const date = new Date(value);

    if (Number.isNaN(date.getTime())) {
        return '';
    }

    return new Date(date.getTime() - date.getTimezoneOffset() * 60_000)
        .toISOString()
        .slice(0, 16);
}

function toUtcDateTime(value: string): string {
    return value ? new Date(value).toISOString() : '';
}

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Sections', href: '/sections' },
            { title: 'Assignments', href: '#' },
        ],
    },
});

const form = ref<AssignmentForm>({
    title: props.assignment?.title ?? '',
    instructions: props.assignment?.instructions ?? '',
    type: props.assignment?.type ?? 'essay',
    period: props.assignment?.period ?? 'none',
    category: props.assignment?.category ?? 'none',
    component_id: props.assignment?.component_id ?? 'none',
    due_date: toLocalDateTimeInput(props.assignment?.due_date),
    max_score: props.assignment?.max_score ?? 100,
    passing_score: props.assignment?.passing_score ?? '',
    is_published: props.assignment?.is_published ?? false,
    rubric: props.assignment?.rubric ?? '',
    language: props.assignment?.language ?? 'python',
    answer_release_at: toLocalDateTimeInput(
        props.assignment?.answer_release_at,
    ),
    module_id: props.assignment?.module_id ?? 'none',
    duration_minutes: props.assignment?.duration_minutes ?? '',
    proctoring_enabled: props.assignment?.proctoring_enabled ?? false,
    allow_question_skipping: props.assignment?.allow_question_skipping ?? false,
    shuffle_questions: props.assignment?.shuffle_questions ?? false,
    shuffle_choices: props.assignment?.shuffle_choices ?? false,
    requires_lobby: props.assignment?.requires_lobby ?? false,
    questions: [],
});

const errors = ref<WizardErrors>({});
const processing = ref(false);

function toEditableQuestion(question: AssignmentQuestion): AssignmentQuestion {
    const type = question.type ?? 'multiple_choice';
    const config = question.answer_config ?? {};

    return {
        id: question.id,
        key: question.key ?? newQuestionKey(),
        type,
        question: question.question,
        points: Number(question.points),
        // Every type gets the config keys its editor expects.
        answer_config:
            type === 'multiple_choice'
                ? { multiple_answers: Boolean(config.multiple_answers) }
                : type === 'identification'
                  ? {
                        accepted_answers: config.accepted_answers?.length
                            ? [...config.accepted_answers]
                            : [''],
                    }
                  : type === 'enumeration'
                    ? {
                          ordered: Boolean(config.ordered),
                          items: (config.items?.length
                              ? config.items
                              : [{ accepted_answers: [''] }]
                          ).map((item) => ({
                              accepted_answers: [...item.accepted_answers],
                          })),
                      }
                    : { guidelines: config.guidelines ?? '' },
        choices: question.choices.map((choice) => ({
            id: choice.id,
            choice_text: choice.choice_text,
            is_correct: choice.is_correct,
        })),
    };
}

const questions = ref<AssignmentQuestion[]>(
    props.assignment?.questions?.map(toEditableQuestion) ?? [],
);

const isQuestionType = computed(
    () => form.value.type === 'mcq' || form.value.type === 'mixed',
);

/** Students have started or submitted: questions and points are locked. */
const structureLocked = computed(
    () => (props.assignment?.submissions_count ?? 0) > 0,
);

const mixedTotal = computed(() =>
    questions.value.reduce(
        (sum, question) => sum + (Number(question.points) || 0),
        0,
    ),
);

const timed = computed(() => isTimed(form.value));

/*
 * Switching a new assignment between question types keeps compatible
 * questions: MCQ questions become single-answer multiple choice; going
 * back to MCQ keeps only multiple-choice questions. Questions are kept in
 * memory when switching to essay or code, so switching back restores them.
 */
watch(
    () => form.value.type,
    (type, previous) => {
        if (type === 'mixed' && previous === 'mcq') {
            questions.value = questions.value.map((question) =>
                question.type
                    ? question
                    : toEditableQuestion({
                          ...question,
                          type: 'multiple_choice',
                      }),
            );
        } else if (type === 'mcq' && previous === 'mixed') {
            const kept = questions.value.filter(
                (question) =>
                    (question.type ?? 'multiple_choice') === 'multiple_choice',
            );
            const removed = questions.value.length - kept.length;
            questions.value = kept;

            if (removed > 0) {
                toast.info(
                    `${removed} question${removed === 1 ? '' : 's'} removed: multiple choice quizzes support only multiple-choice questions.`,
                );
            }
        }
    },
);

/*
|--------------------------------------------------------------------------
| Student Preview
|--------------------------------------------------------------------------
*/

const previewOpen = ref(false);
const previewAnswers = ref<Record<string, MixedAnswerValue | undefined>>({});

const previewQuestions = computed<PlayerQuestion[]>(() =>
    questions.value.map((question, index) => ({
        id: question.id ?? question.key ?? `preview-${index}`,
        question: question.question || 'Untitled question',
        points: question.points,
        type: question.type ?? 'multiple_choice',
        multiple_answers: Boolean(question.answer_config?.multiple_answers),
        expected_count: question.answer_config?.items?.length ?? null,
        ordered: question.answer_config?.ordered ?? null,
        choices: question.choices.map((choice, choiceIndex) => ({
            id: `${question.key ?? index}-c${choiceIndex}`,
            choice_text: choice.choice_text || `Choice ${choiceIndex + 1}`,
        })),
    })),
);

function openPreview() {
    previewAnswers.value = {};
    previewOpen.value = true;
}

const codeLanguages = [
    'python',
    'javascript',
    'java',
    'cpp',
    'csharp',
    'php',
    'ruby',
    'go',
];

/*
|--------------------------------------------------------------------------
| Grading component follows the period
|--------------------------------------------------------------------------
*/

watch(
    () => form.value.period,
    (value) => {
        if (!value || value === 'none') {
            form.value.component_id = 'none';

            return;
        }

        const matchingComponents = props.components.filter(
            (component) =>
                component.period === value || component.period === null,
        );

        if (matchingComponents.length === 1) {
            form.value.component_id = matchingComponents[0].id;
        } else if (
            !matchingComponents.some(
                (component) => component.id === form.value.component_id,
            )
        ) {
            form.value.component_id = 'none';
        }
    },
);

const filteredComponents = computed(() => {
    if (form.value.period === 'none' || !form.value.period) {
        return props.components;
    }

    return props.components.filter(
        (component) =>
            component.period === form.value.period || component.period === null,
    );
});

/*
|--------------------------------------------------------------------------
| Wizard steps
|--------------------------------------------------------------------------
*/

const stepMeta = computed<
    Record<WizardStepId, { title: string; short: string; description: string }>
>(() => ({
    details: {
        title: 'Details',
        short: 'Details',
        description:
            'Name the assignment, choose its type, and write the instructions students will follow.',
    },
    schedule: {
        title: 'Schedule and availability',
        short: 'Schedule',
        description: isQuestionType.value
            ? 'Set the due date, time limit, monitoring, and when students can see the answer key.'
            : 'Set the due date and, for exams, the time limit and monitoring.',
    },
    questions: {
        title: isQuestionType.value ? 'Questions and scoring' : 'Grading',
        short: isQuestionType.value ? 'Questions' : 'Grading',
        description:
            form.value.type === 'mixed'
                ? 'Combine multiple choice, identification, enumeration, and essay questions. The total score is the sum of question points.'
                : form.value.type === 'mcq'
                  ? 'Write the questions and mark the correct answer for each.'
                  : 'Describe how submissions are graded and set the scores.',
    },
    review: {
        title: 'Review and publish',
        short: 'Review',
        description:
            'Check the summary, then save it as a draft or publish it to students.',
    },
}));

const stepIndex = ref(0);
/** Furthest step reached; earlier steps show as done when they are valid. */
const furthest = ref(props.assignment ? WIZARD_STEP_IDS.length - 1 : 0);
const currentStep = computed(() => WIZARD_STEP_IDS[stepIndex.value]);
const isReview = computed(() => currentStep.value === 'review');
/** Steps whose errors are re-checked as the user types. */
const checkedSteps = ref(new Set<WizardStepId>());
const announcement = ref('');
const stepHeading = ref<HTMLElement | null>(null);
const stepPanel = ref<HTMLElement | null>(null);

function wizardState() {
    return {
        ...form.value,
        questions: questions.value,
        structureLocked: structureLocked.value,
    };
}

const liveIssues = computed(() => validateAll(wizardState()));
const warnings = computed(() => warningsFor(wizardState()));

function stepHasIssues(step: WizardStepId): boolean {
    return (
        Object.keys(errorsForStep(liveIssues.value, step)).length > 0 ||
        Object.keys(errorsForStep(errors.value, step)).length > 0
    );
}

function stepState(index: number): 'current' | 'done' | 'attention' | 'todo' {
    if (index === stepIndex.value) {
        return 'current';
    }

    const step = WIZARD_STEP_IDS[index];

    if (index > furthest.value || step === 'review') {
        return 'todo';
    }

    return stepHasIssues(step) ? 'attention' : 'done';
}

function replaceStepErrors(step: WizardStepId, next: WizardErrors) {
    const kept = Object.fromEntries(
        Object.entries(errors.value).filter(
            ([key]) => !Object.keys(errorsForStep({ [key]: '' }, step)).length,
        ),
    );
    errors.value = { ...kept, ...next };
}

// Once a step was checked, its messages update while the user fixes them.
watch(
    [form, questions],
    () => {
        for (const step of checkedSteps.value) {
            replaceStepErrors(step, validateStep(step, wizardState()));
        }
    },
    { deep: true },
);

async function showStep(index: number, focusError = false) {
    stepIndex.value = index;
    furthest.value = Math.max(furthest.value, index);

    const meta = stepMeta.value[currentStep.value];
    announcement.value = `Step ${index + 1} of ${WIZARD_STEP_IDS.length}: ${meta.title}`;

    await nextTick();

    const invalid = focusError
        ? stepPanel.value?.querySelector<HTMLElement>(
              '[aria-invalid="true"]:not([disabled])',
          )
        : null;

    if (invalid) {
        invalid.focus();
    } else {
        stepHeading.value?.focus();
    }

    window.scrollTo({ top: 0, behavior: 'smooth' });
}

/** Validates one step; shows its errors and reports whether it passed. */
function checkStep(step: WizardStepId): boolean {
    checkedSteps.value.add(step);
    const stepErrors = validateStep(step, wizardState());
    replaceStepErrors(step, stepErrors);

    return Object.keys(stepErrors).length === 0;
}

function announceProblems(step: WizardStepId) {
    const count = Object.keys(errorsForStep(errors.value, step)).length;
    announcement.value = `${count} ${count === 1 ? 'field needs' : 'fields need'} attention in ${stepMeta.value[step].title}.`;
}

async function goToStep(target: number) {
    if (processing.value || target === stepIndex.value) {
        return;
    }

    if (target < stepIndex.value) {
        await showStep(target);

        return;
    }

    // Moving forward: every step on the way must be complete.
    for (let index = stepIndex.value; index < target; index += 1) {
        const step = WIZARD_STEP_IDS[index];

        if (!checkStep(step)) {
            await showStep(index, true);
            announceProblems(step);

            return;
        }
    }

    await showStep(target);
}

function next() {
    void goToStep(stepIndex.value + 1);
}

function previous() {
    void goToStep(Math.max(0, stepIndex.value - 1));
}

/** Enter in a field continues; it never publishes by accident. */
function onFormSubmit() {
    if (!isReview.value) {
        next();
    }
}

/*
|--------------------------------------------------------------------------
| Review summary
|--------------------------------------------------------------------------
*/

const typeLabels: Record<string, string> = {
    essay: 'Essay',
    mcq: 'Multiple choice quiz',
    code: 'Code assignment',
    mixed: 'Mixed assessment',
};

const categoryLabels: Record<string, string> = {
    none: 'None',
    quiz: 'Quiz',
    exam: 'Exam',
    activity: 'Activity',
    project: 'Project',
};

const periodLabels: Record<string, string> = {
    none: 'No period',
    midterm: 'Midterm',
    finals: 'Finals',
};

function formatLocal(value: string): string {
    if (!value) {
        return '';
    }

    const date = new Date(value);

    return Number.isNaN(date.getTime())
        ? value
        : date.toLocaleString(undefined, {
              dateStyle: 'medium',
              timeStyle: 'short',
          });
}

const componentName = computed(
    () =>
        props.components.find(
            (component) => component.id === form.value.component_id,
        )?.name ?? 'None',
);

const moduleName = computed(
    () =>
        props.modules.find((module) => module.id === form.value.module_id)
            ?.title ?? 'None',
);

const totalScore = computed(() =>
    form.value.type === 'mixed' ? mixedTotal.value : form.value.max_score,
);

const questionBreakdown = computed(() => {
    const counts = new Map<QuestionType, { count: number; points: number }>();

    for (const question of questions.value) {
        const type = question.type ?? 'multiple_choice';
        const entry = counts.get(type) ?? { count: 0, points: 0 };
        entry.count += 1;
        entry.points += Number(question.points) || 0;
        counts.set(type, entry);
    }

    return [...counts.entries()].map(([type, entry]) => ({
        label: QUESTION_TYPE_LABELS[type],
        ...entry,
    }));
});

/** One line per finished step for the step list. */
const stepSummaries = computed<Record<WizardStepId, string>>(() => ({
    details: [
        typeLabels[form.value.type],
        form.value.category !== 'none'
            ? categoryLabels[form.value.category]
            : null,
    ]
        .filter(Boolean)
        .join(', '),
    schedule: [
        form.value.due_date
            ? `Due ${formatLocal(form.value.due_date)}`
            : 'No due date',
        timed.value && form.value.duration_minutes
            ? `${form.value.duration_minutes} min`
            : null,
    ]
        .filter(Boolean)
        .join(', '),
    questions: isQuestionType.value
        ? `${questions.value.length} question${questions.value.length === 1 ? '' : 's'}, ${totalScore.value} pts`
        : `${totalScore.value} pts`,
    review: '',
}));

const issueList = computed(() =>
    Object.entries(liveIssues.value).map(([key, message]) => ({
        key,
        message,
        step: firstStepWithErrors({ [key]: message }) ?? 'review',
    })),
);

/** MCQ builder messages it has no place for (whole-question problems). */
const mcqQuestionMessages = computed(() =>
    form.value.type === 'mcq'
        ? Object.entries(errors.value)
              .filter(([key]) => /^questions(\.\d+(\.choices)?)?$/.test(key))
              .map(([, message]) => message)
        : [],
);

/*
|--------------------------------------------------------------------------
| Refresh recovery (this browser tab only)
|--------------------------------------------------------------------------
*/

// Encrypted ids change on every load, so the key comes from the server.
const storageKey = props.form_key
    ? `fhub-assignment-form:${props.form_key}`
    : null;

function snapshot(): string {
    return JSON.stringify({ form: form.value, questions: questions.value });
}

const baseline = snapshot();
const dirty = computed(() => snapshot() !== baseline);

/*
 * What the server sent, without values that change on every load (encrypted
 * ids, builder keys). A recovery copy is restored only onto the same data.
 */
function serverFingerprint(state: string): string {
    const { form: values, questions: list } = JSON.parse(state) as {
        form: AssignmentForm;
        questions: AssignmentQuestion[];
    };

    return JSON.stringify({
        form: values,
        questions: list.map((question) => ({
            ...question,
            id: undefined,
            key: undefined,
            choices: question.choices.map((choice) => ({
                ...choice,
                id: undefined,
            })),
        })),
    });
}

const baselineFingerprint = serverFingerprint(baseline);
let saved = false;
let persistTimer: number | undefined;

function clearStoredDraft() {
    if (!storageKey) {
        return;
    }

    try {
        sessionStorage.removeItem(storageKey);
    } catch {
        // Storage unavailable.
    }
}

function persist() {
    if (!storageKey) {
        return;
    }

    window.clearTimeout(persistTimer);
    persistTimer = window.setTimeout(() => {
        try {
            if (dirty.value) {
                sessionStorage.setItem(
                    storageKey,
                    JSON.stringify({
                        baseline: baselineFingerprint,
                        state: snapshot(),
                        step: stepIndex.value,
                    }),
                );
            } else {
                sessionStorage.removeItem(storageKey);
            }
        } catch {
            // Storage full or unavailable: nothing is kept.
        }
    }, 400);
}

watch([form, questions, stepIndex], persist, { deep: true });

function discardRestored() {
    const original = JSON.parse(baseline);
    form.value = original.form;
    questions.value = original.questions;
    clearStoredDraft();
    void showStep(0);
}

function restoreStoredDraft() {
    if (!storageKey) {
        return;
    }

    try {
        const raw = sessionStorage.getItem(storageKey);
        const stored = raw ? JSON.parse(raw) : null;

        // Only restore onto the same server data it was made from.
        if (!stored || stored.baseline !== baselineFingerprint) {
            clearStoredDraft();

            return;
        }

        const state = JSON.parse(stored.state);
        form.value = state.form;
        questions.value = state.questions;
        stepIndex.value = Math.min(
            Number(stored.step) || 0,
            WIZARD_STEP_IDS.length - 1,
        );
        furthest.value = Math.max(furthest.value, stepIndex.value);

        toast.info('Your unsaved changes were restored.', {
            action: { label: 'Discard', onClick: discardRestored },
        });
    } catch {
        clearStoredDraft();
    }
}

function warnBeforeLeaving(event: BeforeUnloadEvent) {
    if (dirty.value && !saved) {
        event.preventDefault();
    }
}

onMounted(() => {
    restoreStoredDraft();
    window.addEventListener('beforeunload', warnBeforeLeaving);
});

onBeforeUnmount(() => {
    window.removeEventListener('beforeunload', warnBeforeLeaving);
    window.clearTimeout(persistTimer);
});

async function cancel() {
    if (processing.value) {
        return;
    }

    if (
        dirty.value &&
        !(await confirmAction({
            title: 'Discard changes?',
            message: 'Your changes to this assignment have not been saved.',
            confirmText: 'Discard changes',
            cancelText: 'Keep editing',
            destructive: true,
        }))
    ) {
        return;
    }

    clearStoredDraft();
    saved = true;
    router.visit(formBackHref);
}

/*
|--------------------------------------------------------------------------
| Save
|--------------------------------------------------------------------------
*/

function preparePayload(publish: boolean): AssignmentForm {
    return {
        ...form.value,

        is_published: publish,

        due_date: toUtcDateTime(form.value.due_date),

        answer_release_at: toUtcDateTime(form.value.answer_release_at),

        period: form.value.period === 'none' ? '' : form.value.period,

        category: form.value.category === 'none' ? '' : form.value.category,

        component_id:
            form.value.component_id === 'none' ? '' : form.value.component_id,

        module_id: form.value.module_id === 'none' ? '' : form.value.module_id,

        proctoring_enabled: Boolean(form.value.proctoring_enabled),
        allow_question_skipping: Boolean(form.value.allow_question_skipping),
        shuffle_questions: Boolean(form.value.shuffle_questions),
        shuffle_choices: Boolean(form.value.shuffle_choices),
        requires_lobby: Boolean(form.value.requires_lobby),

        // Mixed totals always come from question points.
        max_score:
            form.value.type === 'mixed'
                ? mixedTotal.value
                : form.value.max_score,

        questions: questions.value.map((question) => {
            const payload = { ...question };
            delete payload.key;

            return payload;
        }),
    };
}

/** Shows server validation errors on their step; true when handled. */
async function handleValidationError(error: unknown): Promise<boolean> {
    if (!axios.isAxiosError(error) || error.response?.status !== 422) {
        return false;
    }

    const data = error.response.data ?? {};
    const serverErrors = normalizeServerErrors(data.errors);

    // Some question rules answer with a message only.
    if (Object.keys(serverErrors).length === 0) {
        serverErrors.questions =
            data.message ?? 'Check the questions and try again.';
    }

    errors.value = serverErrors;
    const step = firstStepWithErrors(serverErrors) ?? 'review';
    await showStep(WIZARD_STEP_IDS.indexOf(step), true);
    announceProblems(step);
    toast.error('Some details need attention before saving.');

    return true;
}

async function save(publish: boolean) {
    if (processing.value) {
        return;
    }

    // Check every step; open the first one with a problem.
    WIZARD_STEP_IDS.forEach((step) => checkStep(step));
    const step = firstStepWithErrors(errors.value);

    if (step) {
        await showStep(WIZARD_STEP_IDS.indexOf(step), true);
        announceProblems(step);

        return;
    }

    processing.value = true;

    const payload = preparePayload(publish);

    try {
        const response = props.assignment
            ? await axios.put(`/assignments/${props.assignment.id}`, payload)
            : await axios.post(
                  `/sections/${props.section.id}/assignments`,
                  payload,
              );

        saved = true;
        clearStoredDraft();
        showApiToast(response);

        const assignmentId = props.assignment?.id ?? response.data?.data?.id;

        router.visit(
            assignmentId
                ? `/assignments/${assignmentId}`
                : `/sections/${props.section.id}/assignments`,
        );
    } catch (error) {
        if (!(await handleValidationError(error))) {
            console.error('Assignment submission error:', error);

            showApiError(error);
        }
    } finally {
        processing.value = false;
    }
}

const savingAs = ref<'draft' | 'publish' | null>(null);

async function saveAs(mode: 'draft' | 'publish') {
    savingAs.value = mode;
    await save(mode === 'publish');
    savingAs.value = null;
}

const wasPublished = Boolean(props.assignment?.is_published);
const draftLabel = wasPublished ? 'Unpublish and save' : 'Save as draft';
const publishLabel = wasPublished
    ? 'Save changes'
    : props.assignment
      ? 'Save and publish'
      : 'Publish';

function applyPdfDraft(draft: AssignmentDraft) {
    form.value.title = draft.title;

    // The source document determines the assignment type for both new and
    // existing assignments so the matching question builder is displayed.
    form.value.type = draft.type;

    form.value.category = draft.category ?? 'none';
    form.value.instructions = draft.instructions;
    form.value.rubric = draft.rubric;

    if (draft.language) {
        form.value.language = draft.language;
    }

    // Imported drafts contain multiple-choice questions; they work for both
    // MCQ quizzes and mixed assessments.
    questions.value = draft.questions.map((question) =>
        toEditableQuestion({ ...question, id: undefined }),
    );

    toast.success('Draft applied. You can continue editing before saving.');

    return true;
}
</script>

<template>
    <Head :title="assignment ? 'Edit Assignment' : 'New Assignment'" />

    <div class="flex flex-1 flex-col gap-6 p-3 sm:p-4 lg:p-6">
        <SectionBackLink
            class="-mb-3"
            :href="formBackHref"
            :label="
                backToAssignment ? 'Back to Assignment' : 'Back to Assignments'
            "
        />
        <PageHeader
            :title="assignment ? 'Edit Assignment' : 'New Assignment'"
            :description="section.subject.code + ' · ' + section.name"
            :icon="ClipboardList"
        />

        <p class="sr-only" aria-live="polite" aria-atomic="true">
            {{ announcement }}
        </p>

        <div
            class="grid w-full max-w-6xl gap-4 lg:grid-cols-[15rem_minmax(0,1fr)] lg:gap-6"
        >
            <!-- Step list: a row on small screens, a rail on large ones -->
            <nav
                aria-label="Assignment steps"
                class="lg:sticky lg:top-4 lg:self-start"
            >
                <ol class="grid grid-cols-4 gap-1 lg:grid-cols-1 lg:gap-0">
                    <li
                        v-for="(step, index) in WIZARD_STEP_IDS"
                        :key="step"
                        class="relative lg:pb-5 lg:last:pb-0"
                    >
                        <span
                            v-if="index < WIZARD_STEP_IDS.length - 1"
                            aria-hidden="true"
                            class="absolute top-8 bottom-0 left-[0.9375rem] hidden w-px bg-border lg:block"
                        />
                        <button
                            type="button"
                            class="group relative flex w-full flex-col items-center gap-1.5 rounded-lg p-1.5 text-center focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none lg:flex-row lg:items-start lg:gap-3 lg:p-0 lg:text-left"
                            :aria-current="
                                stepIndex === index ? 'step' : undefined
                            "
                            :disabled="processing"
                            @click="goToStep(index)"
                        >
                            <span
                                class="flex size-8 shrink-0 items-center justify-center rounded-full border text-sm font-semibold transition-colors"
                                :class="{
                                    'border-primary bg-primary text-primary-foreground':
                                        stepState(index) === 'current',
                                    'border-primary/40 bg-primary/10 text-primary':
                                        stepState(index) === 'done',
                                    'border-destructive/50 bg-destructive/10 text-destructive':
                                        stepState(index) === 'attention',
                                    'bg-background text-muted-foreground group-hover:border-foreground/40':
                                        stepState(index) === 'todo',
                                }"
                            >
                                <Check
                                    v-if="stepState(index) === 'done'"
                                    class="size-4"
                                    aria-hidden="true"
                                />
                                <AlertTriangle
                                    v-else-if="stepState(index) === 'attention'"
                                    class="size-4"
                                    aria-hidden="true"
                                />
                                <span v-else aria-hidden="true">{{
                                    index + 1
                                }}</span>
                            </span>
                            <span class="min-w-0 lg:pt-1">
                                <span
                                    class="block text-xs font-medium sm:text-sm"
                                    :class="
                                        stepIndex === index
                                            ? 'text-foreground'
                                            : 'text-muted-foreground'
                                    "
                                >
                                    <span class="lg:hidden">{{
                                        stepMeta[step].short
                                    }}</span>
                                    <span class="hidden lg:inline">{{
                                        stepMeta[step].title
                                    }}</span>
                                </span>
                                <span
                                    v-if="
                                        stepState(index) === 'done' &&
                                        stepSummaries[step]
                                    "
                                    class="mt-0.5 hidden truncate text-xs text-muted-foreground lg:block"
                                >
                                    {{ stepSummaries[step] }}
                                </span>
                                <span class="sr-only">
                                    {{
                                        {
                                            current: '(current step)',
                                            done: '(complete)',
                                            attention: '(needs attention)',
                                            todo: '',
                                        }[stepState(index)]
                                    }}
                                </span>
                            </span>
                        </button>
                    </li>
                </ol>
            </nav>

            <form
                novalidate
                class="min-w-0 rounded-xl border border-border/70 bg-card shadow-sm"
                @submit.prevent="onFormSubmit"
            >
                <header class="border-b border-border/70 px-4 py-4 sm:px-6">
                    <p class="text-xs text-muted-foreground">
                        Step {{ stepIndex + 1 }} of
                        {{ WIZARD_STEP_IDS.length }}
                    </p>
                    <h2
                        ref="stepHeading"
                        tabindex="-1"
                        class="mt-0.5 text-lg font-semibold tracking-tight focus:outline-none"
                    >
                        {{ stepMeta[currentStep].title }}
                    </h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        {{ stepMeta[currentStep].description }}
                    </p>
                </header>

                <div ref="stepPanel" class="space-y-6 px-4 py-5 sm:px-6">
                    <!-- ============================================== -->
                    <!-- 1. Details -->
                    <!-- ============================================== -->
                    <div v-show="currentStep === 'details'" class="space-y-6">
                        <FormField
                            id="title"
                            label="Assignment title"
                            :error="errors.title"
                            required
                            v-slot="{ id, describedBy }"
                        >
                            <Input
                                :id="id"
                                v-model="form.title"
                                placeholder="e.g. Midterm Essay"
                                maxlength="255"
                                :aria-describedby="describedBy"
                                :aria-invalid="Boolean(errors.title)"
                            />
                        </FormField>

                        <div class="grid gap-5 md:grid-cols-3">
                            <FormField
                                id="type"
                                label="Type"
                                :hint="
                                    assignment
                                        ? 'The type cannot change after creation.'
                                        : undefined
                                "
                                :error="errors.type"
                                required
                                v-slot="{ id, describedBy }"
                            >
                                <Select
                                    v-model="form.type"
                                    :disabled="!!assignment"
                                >
                                    <SelectTrigger
                                        :id="id"
                                        :aria-describedby="describedBy"
                                        :aria-invalid="Boolean(errors.type)"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="essay"
                                            >Essay</SelectItem
                                        >
                                        <SelectItem value="mcq"
                                            >Multiple Choice</SelectItem
                                        >
                                        <SelectItem value="code"
                                            >Code Assignment</SelectItem
                                        >
                                        <SelectItem value="mixed"
                                            >Mixed Assessment</SelectItem
                                        >
                                    </SelectContent>
                                </Select>
                            </FormField>

                            <FormField
                                id="category"
                                label="Category"
                                hint="Optional. Exams are timed."
                                :error="errors.category"
                                v-slot="{ id, describedBy }"
                            >
                                <Select v-model="form.category">
                                    <SelectTrigger
                                        :id="id"
                                        :aria-describedby="describedBy"
                                        :aria-invalid="Boolean(errors.category)"
                                    >
                                        <SelectValue placeholder="None" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="none"
                                            >None</SelectItem
                                        >
                                        <SelectItem value="quiz"
                                            >Quiz</SelectItem
                                        >
                                        <SelectItem value="exam"
                                            >Exam</SelectItem
                                        >
                                        <SelectItem value="activity"
                                            >Activity</SelectItem
                                        >
                                        <SelectItem value="project"
                                            >Project</SelectItem
                                        >
                                    </SelectContent>
                                </Select>
                            </FormField>

                            <FormField
                                id="period"
                                label="Period"
                                hint="Optional"
                                :error="errors.period"
                                v-slot="{ id, describedBy }"
                            >
                                <Select v-model="form.period">
                                    <SelectTrigger
                                        :id="id"
                                        :aria-describedby="describedBy"
                                        :aria-invalid="Boolean(errors.period)"
                                    >
                                        <SelectValue placeholder="No period" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="none"
                                            >No period</SelectItem
                                        >
                                        <SelectItem value="midterm"
                                            >Midterm</SelectItem
                                        >
                                        <SelectItem value="finals"
                                            >Finals</SelectItem
                                        >
                                    </SelectContent>
                                </Select>
                            </FormField>
                        </div>

                        <FormField
                            id="instructions"
                            :label="
                                isQuestionType
                                    ? 'Quiz instructions'
                                    : 'Problem description and instructions'
                            "
                            :error="errors.instructions"
                            required
                            v-slot="{ id, describedBy }"
                        >
                            <RichTextEditor
                                :id="id"
                                v-model="form.instructions"
                                placeholder="Describe the assignment clearly..."
                                :aria-describedby="describedBy"
                                :aria-invalid="Boolean(errors.instructions)"
                            />
                        </FormField>

                        <div
                            v-if="
                                components.length ||
                                modules.length ||
                                form.type === 'code'
                            "
                            class="grid gap-5 border-t border-border/70 pt-5 md:grid-cols-2"
                        >
                            <!-- Grading Component -->
                            <div
                                v-if="components.length"
                                class="grid min-w-0 gap-1.5"
                            >
                                <Label for="component_id">
                                    Grading component
                                    <span
                                        class="font-normal text-muted-foreground"
                                    >
                                        (adds a class record item)
                                    </span>
                                </Label>

                                <Select v-model="form.component_id">
                                    <SelectTrigger id="component_id">
                                        <SelectValue
                                            placeholder="Select component…"
                                        />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="none"
                                            >None</SelectItem
                                        >
                                        <SelectItem
                                            v-for="component in filteredComponents"
                                            :key="component.id"
                                            :value="component.id"
                                        >
                                            {{ component.name }}
                                            <span
                                                class="ml-1 text-xs text-muted-foreground capitalize"
                                            >
                                                ({{
                                                    component.period ??
                                                    'general'
                                                }}
                                                ·
                                                {{
                                                    component.weight_percentage
                                                }}%)
                                            </span>
                                        </SelectItem>
                                    </SelectContent>
                                </Select>

                                <p
                                    v-if="form.component_id !== 'none'"
                                    class="text-xs text-muted-foreground"
                                >
                                    An item named "{{
                                        form.title || 'this assignment'
                                    }}" will be added under this component.
                                </p>

                                <InputError :message="errors.component_id" />
                            </div>

                            <!-- Linked Module -->
                            <div
                                v-if="modules.length"
                                class="grid min-w-0 gap-1.5"
                            >
                                <Label for="module_id">
                                    Linked module
                                    <span
                                        class="font-normal text-muted-foreground"
                                    >
                                        (optional)
                                    </span>
                                </Label>

                                <Select v-model="form.module_id">
                                    <SelectTrigger id="module_id">
                                        <SelectValue placeholder="None" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="none"
                                            >None</SelectItem
                                        >
                                        <SelectItem
                                            v-for="module in modules"
                                            :key="module.id"
                                            :value="module.id"
                                        >
                                            {{ module.title }}
                                        </SelectItem>
                                    </SelectContent>
                                </Select>

                                <InputError :message="errors.module_id" />
                            </div>

                            <!-- Code Language -->
                            <div
                                v-if="form.type === 'code'"
                                class="grid min-w-0 gap-1.5"
                            >
                                <Label for="language"
                                    >Programming language</Label
                                >

                                <Select v-model="form.language">
                                    <SelectTrigger id="language">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem
                                            v-for="language in codeLanguages"
                                            :key="language"
                                            :value="language"
                                        >
                                            {{ language }}
                                        </SelectItem>
                                    </SelectContent>
                                </Select>

                                <InputError :message="errors.language" />
                            </div>
                        </div>
                    </div>

                    <!-- ============================================== -->
                    <!-- 2. Schedule and availability -->
                    <!-- ============================================== -->
                    <div v-show="currentStep === 'schedule'" class="space-y-6">
                        <div class="grid gap-5 sm:grid-cols-2">
                            <FormField
                                id="due_date"
                                label="Due date"
                                hint="Optional. Students cannot submit after it."
                                :error="errors.due_date"
                                v-slot="{ id, describedBy }"
                            >
                                <Input
                                    :id="id"
                                    v-model="form.due_date"
                                    type="datetime-local"
                                    :aria-describedby="describedBy"
                                    :aria-invalid="Boolean(errors.due_date)"
                                />
                            </FormField>

                            <FormField
                                v-if="isQuestionType"
                                id="answer_release_at"
                                label="Release answer key after"
                                hint="Optional. Students see answers only after their grade is released and this date passes."
                                :error="errors.answer_release_at"
                                v-slot="{ id, describedBy }"
                            >
                                <Input
                                    :id="id"
                                    v-model="form.answer_release_at"
                                    type="datetime-local"
                                    :aria-describedby="describedBy"
                                    :aria-invalid="
                                        Boolean(errors.answer_release_at)
                                    "
                                />
                            </FormField>
                        </div>

                        <fieldset
                            v-if="isQuestionType || form.category === 'exam'"
                            :disabled="structureLocked"
                            class="space-y-3 border-t border-border/70 pt-5"
                        >
                            <legend class="mb-3 text-sm font-medium">
                                Exam settings
                            </legend>
                            <p
                                v-if="structureLocked"
                                class="text-sm text-muted-foreground"
                                role="status"
                            >
                                Students have already started or submitted, so
                                the time limit, monitoring, question skipping,
                                shuffling, and the lobby requirement are locked.
                                You can still change the due date.
                            </p>

                            <label
                                class="flex items-start gap-3 rounded-lg border p-3"
                            >
                                <input
                                    id="proctoring_enabled"
                                    v-model="form.proctoring_enabled"
                                    name="proctoring_enabled"
                                    type="checkbox"
                                    class="mt-0.5 size-4 accent-primary"
                                />
                                <span>
                                    <span class="block text-sm font-medium">
                                        Enable exam monitoring
                                    </span>
                                    <span
                                        class="block text-xs text-muted-foreground"
                                    >
                                        Records tab changes and window resizing
                                        during the attempt. Monitored quizzes
                                        are timed.
                                    </span>
                                </span>
                            </label>

                            <label
                                v-if="isQuestionType && form.proctoring_enabled"
                                class="flex items-start gap-3 rounded-lg border p-3"
                            >
                                <input
                                    id="allow_question_skipping"
                                    v-model="form.allow_question_skipping"
                                    name="allow_question_skipping"
                                    type="checkbox"
                                    class="mt-0.5 size-4 accent-primary"
                                />
                                <span>
                                    <span class="block text-sm font-medium">
                                        Allow students to skip questions
                                    </span>
                                    <span
                                        class="block text-xs text-muted-foreground"
                                    >
                                        When off, students answer the current
                                        question before moving forward.
                                    </span>
                                </span>
                            </label>

                            <template v-if="isQuestionType">
                                <label
                                    class="flex items-start gap-3 rounded-lg border p-3"
                                >
                                    <input
                                        id="requires_lobby"
                                        v-model="form.requires_lobby"
                                        name="requires_lobby"
                                        type="checkbox"
                                        class="mt-0.5 size-4 accent-primary"
                                    />
                                    <span>
                                        <span class="block text-sm font-medium">
                                            Require a lobby
                                        </span>
                                        <span
                                            class="block text-xs text-muted-foreground"
                                        >
                                            Students join a lobby with its code
                                            and start when you press Start.
                                        </span>
                                    </span>
                                </label>

                                <label
                                    class="flex items-start gap-3 rounded-lg border p-3"
                                >
                                    <input
                                        id="shuffle_questions"
                                        v-model="form.shuffle_questions"
                                        name="shuffle_questions"
                                        type="checkbox"
                                        class="mt-0.5 size-4 accent-primary"
                                    />
                                    <span>
                                        <span class="block text-sm font-medium">
                                            Shuffle questions
                                        </span>
                                        <span
                                            class="block text-xs text-muted-foreground"
                                        >
                                            Each student gets their own order.
                                            Questions that share code or a
                                            passage stay in place.
                                        </span>
                                    </span>
                                </label>

                                <label
                                    class="flex items-start gap-3 rounded-lg border p-3"
                                >
                                    <input
                                        id="shuffle_choices"
                                        v-model="form.shuffle_choices"
                                        name="shuffle_choices"
                                        type="checkbox"
                                        class="mt-0.5 size-4 accent-primary"
                                    />
                                    <span>
                                        <span class="block text-sm font-medium">
                                            Shuffle answer choices
                                        </span>
                                        <span
                                            class="block text-xs text-muted-foreground"
                                        >
                                            "All of the above" stays last, and
                                            choices such as "A and B" keep their
                                            order.
                                        </span>
                                    </span>
                                </label>
                            </template>

                            <FormField
                                v-if="timed"
                                id="duration_minutes"
                                label="Time limit (minutes)"
                                hint="The timer starts when the student accepts the exam terms. It never runs past the due date."
                                :error="errors.duration_minutes"
                                required
                                class="max-w-xs"
                                v-slot="{ id, describedBy }"
                            >
                                <Input
                                    :id="id"
                                    v-model="form.duration_minutes"
                                    type="number"
                                    min="1"
                                    max="600"
                                    step="1"
                                    inputmode="numeric"
                                    :aria-describedby="describedBy"
                                    :aria-invalid="
                                        Boolean(errors.duration_minutes)
                                    "
                                />
                            </FormField>
                        </fieldset>

                        <p
                            v-else
                            class="rounded-lg bg-muted/50 px-4 py-3 text-sm text-muted-foreground"
                        >
                            {{ typeLabels[form.type] }} assignments are not
                            timed. Choose the Exam category in Details to add a
                            time limit and monitoring.
                        </p>
                    </div>

                    <!-- ============================================== -->
                    <!-- 3. Questions / grading -->
                    <!-- ============================================== -->
                    <div v-show="currentStep === 'questions'" class="space-y-6">
                        <AssignmentDraftImport
                            :section-id="section.id"
                            :apply="applyPdfDraft"
                        />

                        <p
                            v-if="structureLocked && form.type === 'mcq'"
                            class="rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200"
                            role="status"
                        >
                            Students have already started or submitted this
                            assessment, so its questions, answer keys, and
                            points are locked.
                        </p>

                        <!-- Scores -->
                        <div class="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
                            <div
                                v-if="form.type === 'mixed'"
                                class="grid content-start gap-1.5"
                            >
                                <p class="text-sm font-medium">Max score</p>
                                <p
                                    class="flex h-9 items-center rounded-md border bg-muted/40 px-3 text-sm tabular-nums"
                                    aria-live="polite"
                                >
                                    {{ mixedTotal }}
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    Total of all question points.
                                </p>
                            </div>
                            <FormField
                                v-else
                                id="max_score"
                                label="Max score"
                                :error="errors.max_score"
                                required
                                v-slot="{ id, describedBy }"
                            >
                                <Input
                                    :id="id"
                                    v-model="form.max_score"
                                    type="number"
                                    min="1"
                                    :disabled="structureLocked"
                                    :aria-describedby="describedBy"
                                    :aria-invalid="Boolean(errors.max_score)"
                                />
                            </FormField>

                            <FormField
                                id="passing_score"
                                label="Passing score"
                                hint="Optional"
                                :error="errors.passing_score"
                                v-slot="{ id, describedBy }"
                            >
                                <Input
                                    :id="id"
                                    v-model="form.passing_score"
                                    type="number"
                                    min="0"
                                    :aria-describedby="describedBy"
                                    :aria-invalid="
                                        Boolean(errors.passing_score)
                                    "
                                />
                            </FormField>
                        </div>

                        <!-- Rubric (essay / code) -->
                        <FormField
                            v-if="!isQuestionType"
                            id="rubric"
                            label="Rubric and grading criteria"
                            hint="Optional. Also guides the AI grader."
                            :error="errors.rubric"
                            v-slot="{ id, describedBy }"
                        >
                            <RichTextEditor
                                :id="id"
                                v-model="form.rubric"
                                placeholder="e.g. Content (40%), Organization (30%), Grammar (30%)"
                                :aria-describedby="describedBy"
                                :aria-invalid="Boolean(errors.rubric)"
                            />
                        </FormField>

                        <!-- MCQ questions -->
                        <template v-if="form.type === 'mcq'">
                            <ul
                                v-if="mcqQuestionMessages.length"
                                class="space-y-1 rounded-lg border border-destructive/40 bg-destructive/5 px-4 py-3 text-sm text-destructive"
                                role="alert"
                            >
                                <li
                                    v-for="message in mcqQuestionMessages"
                                    :key="message"
                                >
                                    {{ message }}
                                </li>
                            </ul>
                            <fieldset
                                :disabled="structureLocked"
                                class="min-w-0"
                            >
                                <legend class="sr-only">Questions</legend>
                                <AssignmentQuestionBuilder
                                    v-model="questions"
                                    :errors="errors"
                                />
                            </fieldset>
                            <Button
                                v-if="questions.length"
                                type="button"
                                variant="outline"
                                size="sm"
                                @click="openPreview"
                            >
                                <Eye class="size-4" aria-hidden="true" />
                                Preview as student
                            </Button>
                        </template>

                        <!-- Mixed questions -->
                        <MixedQuestionBuilder
                            v-if="form.type === 'mixed'"
                            v-model="questions"
                            :errors="errors"
                            :locked="structureLocked"
                            @preview="openPreview"
                        />
                    </div>

                    <!-- ============================================== -->
                    <!-- 4. Review -->
                    <!-- ============================================== -->
                    <div v-if="isReview" class="space-y-6">
                        <div
                            v-if="issueList.length"
                            class="rounded-lg border border-destructive/40 bg-destructive/5 p-4"
                            role="alert"
                        >
                            <p
                                class="flex items-center gap-2 text-sm font-medium text-destructive"
                            >
                                <AlertTriangle
                                    class="size-4"
                                    aria-hidden="true"
                                />
                                Fix {{ issueList.length }}
                                {{
                                    issueList.length === 1 ? 'issue' : 'issues'
                                }}
                                before saving
                            </p>
                            <ul class="mt-2 space-y-1.5 text-sm">
                                <li
                                    v-for="issue in issueList"
                                    :key="issue.key"
                                    class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1"
                                >
                                    <span>{{ issue.message }}</span>
                                    <button
                                        type="button"
                                        class="text-sm font-medium text-primary underline-offset-4 hover:underline focus-visible:underline focus-visible:outline-none"
                                        @click="
                                            goToStep(
                                                WIZARD_STEP_IDS.indexOf(
                                                    issue.step,
                                                ),
                                            )
                                        "
                                    >
                                        Go to {{ stepMeta[issue.step].short }}
                                    </button>
                                </li>
                            </ul>
                        </div>

                        <ul
                            v-if="warnings.length"
                            class="space-y-1 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200"
                        >
                            <li v-for="warning in warnings" :key="warning">
                                {{ warning }}
                            </li>
                        </ul>

                        <!-- Summary -->
                        <div
                            class="divide-y divide-border/70 rounded-lg border border-border/70"
                        >
                            <section class="p-4">
                                <div
                                    class="flex items-center justify-between gap-3"
                                >
                                    <h3 class="text-sm font-semibold">
                                        Details
                                    </h3>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        aria-label="Edit details"
                                        @click="goToStep(0)"
                                    >
                                        <Pencil
                                            class="size-3.5"
                                            aria-hidden="true"
                                        />
                                        Edit
                                    </Button>
                                </div>
                                <dl
                                    class="mt-2 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-[9rem_minmax(0,1fr)]"
                                >
                                    <dt class="text-muted-foreground">Title</dt>
                                    <dd class="font-medium break-words">
                                        {{ form.title || '—' }}
                                    </dd>
                                    <dt class="text-muted-foreground">Type</dt>
                                    <dd>{{ typeLabels[form.type] }}</dd>
                                    <dt class="text-muted-foreground">
                                        Category and period
                                    </dt>
                                    <dd>
                                        {{ categoryLabels[form.category] }},
                                        {{ periodLabels[form.period] }}
                                    </dd>
                                    <template v-if="components.length">
                                        <dt class="text-muted-foreground">
                                            Grading component
                                        </dt>
                                        <dd>{{ componentName }}</dd>
                                    </template>
                                    <template v-if="modules.length">
                                        <dt class="text-muted-foreground">
                                            Linked module
                                        </dt>
                                        <dd>{{ moduleName }}</dd>
                                    </template>
                                    <template v-if="form.type === 'code'">
                                        <dt class="text-muted-foreground">
                                            Language
                                        </dt>
                                        <dd>{{ form.language }}</dd>
                                    </template>
                                </dl>
                            </section>

                            <section class="p-4">
                                <div
                                    class="flex items-center justify-between gap-3"
                                >
                                    <h3 class="text-sm font-semibold">
                                        Schedule and availability
                                    </h3>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        aria-label="Edit schedule and availability"
                                        @click="goToStep(1)"
                                    >
                                        <Pencil
                                            class="size-3.5"
                                            aria-hidden="true"
                                        />
                                        Edit
                                    </Button>
                                </div>
                                <dl
                                    class="mt-2 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-[9rem_minmax(0,1fr)]"
                                >
                                    <dt class="text-muted-foreground">Due</dt>
                                    <dd>
                                        {{
                                            form.due_date
                                                ? formatLocal(form.due_date)
                                                : 'No due date'
                                        }}
                                    </dd>
                                    <dt class="text-muted-foreground">
                                        Time limit
                                    </dt>
                                    <dd>
                                        {{
                                            timed
                                                ? `${form.duration_minutes || '—'} minutes`
                                                : 'Not timed'
                                        }}
                                    </dd>
                                    <template
                                        v-if="
                                            isQuestionType ||
                                            form.category === 'exam'
                                        "
                                    >
                                        <dt class="text-muted-foreground">
                                            Monitoring
                                        </dt>
                                        <dd>
                                            {{
                                                form.proctoring_enabled
                                                    ? 'On'
                                                    : 'Off'
                                            }}<template
                                                v-if="
                                                    isQuestionType &&
                                                    form.proctoring_enabled
                                                "
                                                >, question skipping
                                                {{
                                                    form.allow_question_skipping
                                                        ? 'allowed'
                                                        : 'not allowed'
                                                }}</template
                                            >
                                        </dd>
                                    </template>
                                    <template v-if="isQuestionType">
                                        <dt class="text-muted-foreground">
                                            Lobby
                                        </dt>
                                        <dd>
                                            {{
                                                form.requires_lobby
                                                    ? 'Required'
                                                    : 'Optional'
                                            }}
                                        </dd>
                                        <dt class="text-muted-foreground">
                                            Shuffle
                                        </dt>
                                        <dd>
                                            Questions
                                            {{
                                                form.shuffle_questions
                                                    ? 'on'
                                                    : 'off'
                                            }}, choices
                                            {{
                                                form.shuffle_choices
                                                    ? 'on'
                                                    : 'off'
                                            }}
                                        </dd>
                                        <dt class="text-muted-foreground">
                                            Answer key
                                        </dt>
                                        <dd>
                                            {{
                                                form.answer_release_at
                                                    ? `After ${formatLocal(form.answer_release_at)} and grade release`
                                                    : 'When the grade is released'
                                            }}
                                        </dd>
                                    </template>
                                </dl>
                            </section>

                            <section class="p-4">
                                <div
                                    class="flex items-center justify-between gap-3"
                                >
                                    <h3 class="text-sm font-semibold">
                                        {{ stepMeta.questions.title }}
                                    </h3>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        :aria-label="`Edit ${stepMeta.questions.title.toLowerCase()}`"
                                        @click="goToStep(2)"
                                    >
                                        <Pencil
                                            class="size-3.5"
                                            aria-hidden="true"
                                        />
                                        Edit
                                    </Button>
                                </div>
                                <dl
                                    class="mt-2 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-[9rem_minmax(0,1fr)]"
                                >
                                    <template v-if="isQuestionType">
                                        <dt class="text-muted-foreground">
                                            Questions
                                        </dt>
                                        <dd>
                                            <span v-if="!questions.length"
                                                >None yet</span
                                            >
                                            <ul v-else class="space-y-0.5">
                                                <li
                                                    v-for="row in questionBreakdown"
                                                    :key="row.label"
                                                    class="tabular-nums"
                                                >
                                                    {{ row.count }}
                                                    {{
                                                        row.label.toLowerCase()
                                                    }}, {{ row.points }} pts
                                                </li>
                                            </ul>
                                        </dd>
                                    </template>
                                    <template v-else>
                                        <dt class="text-muted-foreground">
                                            Rubric
                                        </dt>
                                        <dd>
                                            {{
                                                form.rubric.trim()
                                                    ? 'Provided'
                                                    : 'None'
                                            }}
                                        </dd>
                                    </template>
                                    <dt class="text-muted-foreground">
                                        Total score
                                    </dt>
                                    <dd class="font-medium tabular-nums">
                                        {{ totalScore }} points
                                    </dd>
                                    <dt class="text-muted-foreground">
                                        Passing score
                                    </dt>
                                    <dd class="tabular-nums">
                                        {{
                                            form.passing_score === ''
                                                ? 'Not set'
                                                : form.passing_score
                                        }}
                                    </dd>
                                </dl>
                                <Button
                                    v-if="isQuestionType && questions.length"
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    class="mt-4"
                                    @click="openPreview"
                                >
                                    <Eye class="size-4" aria-hidden="true" />
                                    Preview as student
                                </Button>
                            </section>
                        </div>

                        <p class="text-sm text-muted-foreground">
                            <template v-if="wasPublished">
                                This assignment is published. Saving keeps it
                                visible to students; unpublishing hides it.
                            </template>
                            <template v-else>
                                Drafts are hidden from students. Publish when
                                the assignment is ready.
                            </template>
                        </p>
                    </div>
                </div>

                <!-- Navigation -->
                <footer
                    class="flex flex-col-reverse gap-2 border-t border-border/70 px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6"
                >
                    <div class="flex flex-col-reverse gap-2 sm:flex-row">
                        <Button
                            type="button"
                            variant="ghost"
                            :disabled="processing"
                            @click="cancel"
                        >
                            Cancel
                        </Button>
                        <Button
                            v-if="stepIndex > 0"
                            type="button"
                            variant="outline"
                            :disabled="processing"
                            @click="previous"
                        >
                            <ChevronLeft class="size-4" aria-hidden="true" />
                            Previous
                        </Button>
                    </div>

                    <div class="flex flex-col-reverse gap-2 sm:flex-row">
                        <template v-if="isReview">
                            <Button
                                type="button"
                                variant="outline"
                                :disabled="processing || issueList.length > 0"
                                :aria-busy="savingAs === 'draft'"
                                @click="saveAs('draft')"
                            >
                                <Spinner
                                    v-if="savingAs === 'draft'"
                                    aria-hidden="true"
                                />
                                {{
                                    savingAs === 'draft'
                                        ? 'Saving...'
                                        : draftLabel
                                }}
                            </Button>
                            <Button
                                type="button"
                                :disabled="processing || issueList.length > 0"
                                :aria-busy="savingAs === 'publish'"
                                @click="saveAs('publish')"
                            >
                                <Spinner
                                    v-if="savingAs === 'publish'"
                                    aria-hidden="true"
                                />
                                {{
                                    savingAs === 'publish'
                                        ? 'Saving...'
                                        : publishLabel
                                }}
                            </Button>
                        </template>
                        <Button v-else type="submit" :disabled="processing">
                            Continue
                            <ChevronRight class="size-4" aria-hidden="true" />
                        </Button>
                    </div>
                </footer>
            </form>
        </div>

        <Dialog v-model:open="previewOpen">
            <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>Student preview</DialogTitle>
                    <DialogDescription>
                        This is what students see. Correct answers are hidden,
                        and nothing you enter here is saved.
                    </DialogDescription>
                </DialogHeader>
                <ol class="space-y-6">
                    <li
                        v-for="(question, index) in previewQuestions"
                        :key="question.id"
                        class="rounded-xl border p-4"
                    >
                        <QuestionInput
                            v-model="previewAnswers[question.id]"
                            :question="question"
                            :number="index + 1"
                        />
                    </li>
                </ol>
            </DialogContent>
        </Dialog>
    </div>
</template>
