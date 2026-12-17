<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { useNow } from '@vueuse/core';
import axios from 'axios';
import {
    ArrowLeft,
    BookOpen,
    CheckCircle2,
    ChevronDown,
    Clock,
    ShieldCheck,
    Timer,
} from 'lucide-vue-next';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';

import { toast } from 'vue-sonner';

import AutosaveStatus from '@/components/assessment/player/AutosaveStatus.vue';
import QuestionInput from '@/components/assessment/player/QuestionInput.vue';
import SubmitReviewDialog from '@/components/assessment/player/SubmitReviewDialog.vue';
import LobbyWatch from '@/components/student/LobbyWatch.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { confirmAction } from '@/composables/useConfirmDialog';
import { useExamDraft } from '@/composables/useExamDraft';
import { useFocusMode } from '@/composables/useFocusMode';
import { assignmentTypeLabel, formatDateTime } from '@/lib/assignmentDisplay';
import { isAnswered } from '@/lib/assignmentTypes';
import type {
    MixedAnswers,
    MixedAnswerValue,
    PlayerQuestion,
} from '@/lib/assignmentTypes';
import { closedReasonText } from '@/lib/closedReason';
import {
    hasEnforcedEndTime,
    isAttemptStarted,
    isMonitored,
} from '@/lib/examAttempt';
import {
    backupKey,
    fromPositions,
    shouldRestoreBackup,
    toPositions,
} from '@/lib/examBackup';
import { showApiError, showApiToast } from '@/lib/flashToast';
import type { LobbySnapshot } from '@/lib/lobby';
import { sanitizeRichText } from '@/lib/richText';

/*
|--------------------------------------------------------------------------
| Types
|--------------------------------------------------------------------------
*/

type Choice = {
    id: string;
    choice_text: string;
};

type Question = PlayerQuestion & {
    points: number;
    choices: Choice[];
};

type StoredAnswers = Record<string, MixedAnswerValue | null>;

type Existing = {
    id: string;
    content: string | null;
    answers: StoredAnswers | null;
    draft: { content: string | null; answers: StoredAnswers } | null;
    draft_saved_at: string | null;
    finalized_at: string | null;
    status: string;
    closed_reason?: string | null;
};

type Assignment = {
    id: string;
    title: string;
    type: string;
    instructions: string;
    max_score: number;
    due_date: string | null;
    language: string | null;
    section: {
        id: string;
        name: string;
        subject: {
            code: string;
        };
    };
    questions: Question[];
};

type Exam = {
    duration_minutes: number | null;
    started_at: string | null;
    expires_at: string | null;
    terms_accepted_at: string | null;
    proctoring_enabled: boolean;
    allow_question_skipping: boolean;
    server_now?: string;
    draft_saved_at?: string | null;
    grace_seconds?: number;
    lobby?: LobbySnapshot | null;
};

type MonitorEvent =
    | 'heartbeat'
    | 'tab_hidden'
    | 'tab_visible'
    | 'window_resized'
    | 'fullscreen_entered'
    | 'fullscreen_exited'
    | 'fullscreen_denied'
    | 'fullscreen_recovered'
    | 'copy_detected'
    | 'paste_detected'
    | 'cut_detected'
    | 'context_menu_used'
    | 'print_screen_suspected'
    | 'camera_permission_denied';

type PendingEvent = {
    event_type: MonitorEvent;
    metadata: Record<string, number | string | boolean>;
};

/*
|--------------------------------------------------------------------------
| Props
|--------------------------------------------------------------------------
*/

const props = defineProps<{
    assignment: Assignment;
    existing: Existing | null;
    exam: Exam | null;
    draft_key?: string | null;
    structure_key?: string;
}>();

// Set when the teacher runs this assessment from a lobby.
const lobby = ref<LobbySnapshot | null>(props.exam?.lobby ?? null);

// Questions are withheld until a timed exam is started. The start response
// supplies them without reloading the document, so fullscreen can remain
// active.
const assignment = ref<Assignment>(props.assignment);

/** Per-user namespace for device backups (null when not signed in). */
const backupOwner =
    (usePage().props.auth as { backup_owner?: string | null } | undefined)
        ?.backup_owner ?? null;

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'My classes',
                href: '/my-sections',
            },
            {
                title: 'Submit assignment',
                href: '#',
            },
        ],
    },
});

/*
|--------------------------------------------------------------------------
| Submission State
|--------------------------------------------------------------------------
*/

const isMixed = assignment.value.type === 'mixed';
const isQuestionBased = assignment.value.type === 'mcq' || isMixed;

/*
 * Unsubmitted answers the server saved during this attempt take priority
 * over the last final submission.
 */
const restoredDraft = props.existing?.draft ?? null;

const essayContent = ref(
    restoredDraft?.content ?? props.existing?.content ?? '',
);

function compactAnswers(source: StoredAnswers | null | undefined) {
    return Object.fromEntries(
        Object.entries(source ?? {}).filter(
            (entry): entry is [string, MixedAnswerValue] => entry[1] !== null,
        ),
    );
}

/** Legacy MCQ: question id -> selected choice id. */
const mcqAnswers = ref<Record<string, string>>(
    assignment.value.type === 'mcq'
        ? (compactAnswers(
              restoredDraft?.answers ?? props.existing?.answers,
          ) as Record<string, string>)
        : {},
);

/** Mixed: question id -> answer value (see MixedAnswerValue). */
const mixedAnswers = ref<MixedAnswers>(
    isMixed
        ? compactAnswers(restoredDraft?.answers ?? props.existing?.answers)
        : {},
);

/*
 * The student can no longer change this submission: it was graded, or it
 * was finalized for an assessment that accepts one submission (mixed
 * assessments and monitored exams). The server enforces the same rule.
 */
const alreadySubmitted = computed(
    () =>
        props.existing?.status === 'graded' ||
        (Boolean(props.existing?.finalized_at) &&
            (isMixed || Boolean(props.exam))),
);

/** Nothing left to do here: no timer, monitoring or fullscreen prompt. */
const closed = computed(
    () => alreadySubmitted.value || props.existing?.status === 'approved',
);

/** One answer accessor for both formats, used by the shared player UI. */
function answerFor(questionId: string): MixedAnswerValue | undefined {
    if (isMixed) {
        return mixedAnswers.value[questionId];
    }

    const choiceId = mcqAnswers.value[questionId];

    return choiceId ? [choiceId] : undefined;
}

function setAnswer(questionId: string, value: MixedAnswerValue | undefined) {
    if (isMixed) {
        if (value === undefined) {
            delete mixedAnswers.value[questionId];
        } else {
            mixedAnswers.value[questionId] = value;
        }

        return;
    }

    const choiceId = Array.isArray(value) ? value[0] : value;

    if (choiceId) {
        mcqAnswers.value[questionId] = choiceId;
    } else {
        delete mcqAnswers.value[questionId];
    }
}

function submissionPayload(): Record<string, unknown> {
    if (!isQuestionBased) {
        return { content: essayContent.value };
    }

    return {
        answers: isMixed ? { ...mixedAnswers.value } : { ...mcqAnswers.value },
    };
}

function isChoiceQuestion(question: Question): boolean {
    return !isMixed || question.type === 'multiple_choice';
}

/*
 * Browser backups outlive the page, but encrypted ids change on every load,
 * so answers are stored by question and choice position instead, together
 * with the structure fingerprint (see lib/examBackup).
 */
const positionalQuestions = computed(() =>
    assignment.value.questions.map((question) => ({
        id: question.id,
        choiceBased: isChoiceQuestion(question),
        choices: question.choices,
    })),
);

function portableAnswers(): Record<number, unknown> {
    return toPositions(positionalQuestions.value, answerFor);
}

function restorePortableAnswers(saved: Record<string, unknown>) {
    if (isMixed) {
        mixedAnswers.value = {};
    } else {
        mcqAnswers.value = {};
    }

    for (const [questionId, value] of Object.entries(
        fromPositions(positionalQuestions.value, saved),
    )) {
        setAnswer(questionId, value as MixedAnswerValue);
    }
}

const reviewOpen = ref(false);
const timeExpired = ref(false);
// Browsers such as iPhone Safari cannot enter fullscreen. Those students may
// still take a monitored exam, and the attempt is flagged for faculty.
const fullscreenSupported = Boolean(document.fullscreenEnabled);
const fullscreenLost = ref(
    Boolean(
        fullscreenSupported &&
        props.exam?.proctoring_enabled &&
        props.exam.started_at &&
        !document.fullscreenElement,
    ),
);

watch(fullscreenLost, (lost) => {
    if (lost) {
        reviewOpen.value = false;
    }
});

const submitting = ref(false);
const lockedByTeacher = ref(false);
const blocked = computed(() => fullscreenLost.value || lockedByTeacher.value);

function setLocked(locked: boolean) {
    lockedByTeacher.value = locked;

    // Save what was typed just before the lock.
    if (!locked) {
        draft.touch();
    }
}

// The teacher or the violation limit submitted the attempt. A full reload is
// fine here: there is nothing left to answer.
async function closedByServer() {
    if (submitting.value) {
        return;
    }

    await draft.halt();
    detachMonitoring();
    window.location.reload();
}
const startingExam = ref(false);

/*
|--------------------------------------------------------------------------
| Exam State
|--------------------------------------------------------------------------
*/

const examStartedAt = ref(props.exam?.started_at ?? null);

const examExpiresAt = ref(props.exam?.expires_at ?? null);

const termsAcceptedAt = ref(props.exam?.terms_accepted_at ?? null);

const termsAccepted = ref(Boolean(termsAcceptedAt.value));

const remainingSeconds = ref(0);
/** A new stage redraws the clock, which makes it pulse once. */
const timerStage = computed(() =>
    remainingSeconds.value < 60
        ? 'last-minute'
        : remainingSeconds.value < 300
          ? 'soon'
          : 'calm',
);

// Started from the attempt itself: legacy Exams without a time limit have
// no end time but are still started.
const examStarted = computed(() => isAttemptStarted(examStartedAt.value));

// Countdown only for an end time the server enforces.
const hasTimer = computed(
    () =>
        !closed.value &&
        hasEnforcedEndTime(examStartedAt.value, examExpiresAt.value),
);

/*
|--------------------------------------------------------------------------
| Submission ID
|--------------------------------------------------------------------------
*/

const submissionId = ref<string | null>(props.existing?.id ?? null);

/*
|--------------------------------------------------------------------------
| MCQ Navigation
|--------------------------------------------------------------------------
*/

const currentQuestionIndex = ref(0);

const currentQuestion = computed(
    () => assignment.value.questions[currentQuestionIndex.value],
);

const isLastQuestion = computed(
    () => currentQuestionIndex.value === assignment.value.questions.length - 1,
);

const questionSkippingRestricted = computed(
    () =>
        isQuestionBased &&
        Boolean(props.exam?.proctoring_enabled) &&
        !props.exam?.allow_question_skipping,
);

const navigationError = ref<string | null>(null);

const answeredFlags = computed(() =>
    assignment.value.questions.map((question) =>
        isAnswered(answerFor(question.id)),
    ),
);

const answeredCount = computed(
    () => answeredFlags.value.filter(Boolean).length,
);

const allAnswered = computed(() => answeredFlags.value.every(Boolean));

/** With skipping restricted, the furthest question the student reached. */
const furthestReached = ref(0);

/** The next question comes in from the right, an earlier one from the left. */
const slide = ref('');
watch(currentQuestionIndex, (index, before) => {
    slide.value = index > before ? 'animate-next' : 'animate-previous';
});

watch(currentQuestionIndex, (index) => {
    furthestReached.value = Math.max(furthestReached.value, index);
    // Each question starts at the top, even after a long one.
    window.scrollTo(0, 0);
});

watch(
    () =>
        currentQuestion.value &&
        isAnswered(answerFor(currentQuestion.value.id)),
    (answered) => {
        if (answered) {
            navigationError.value = null;
        }
    },
);

function goToQuestion(index: number) {
    if (questionSkippingRestricted.value && index > furthestReached.value) {
        return;
    }

    navigationError.value = null;
    currentQuestionIndex.value = index;

    window.requestAnimationFrame(() => {
        document.getElementById('question-panel')?.focus();
    });
}

/*
|--------------------------------------------------------------------------
| Due Date
|--------------------------------------------------------------------------
*/

const isPastDue = computed(() =>
    Boolean(
        assignment.value.due_date &&
        new Date(assignment.value.due_date) < new Date(),
    ),
);

/** The server refuses new work; a started exam follows its own deadline. */
const deadlinePassed = computed(
    () =>
        isPastDue.value && !closed.value && (!props.existing || !props.exam),
);

/*
 * Answering questions takes over the screen: no portal header or tabs, the
 * progress stays on top and the navigation stays at the bottom.
 */
const answering = computed(
    () =>
        isQuestionBased &&
        (!props.exam || examStarted.value) &&
        !deadlinePassed.value &&
        props.existing?.status !== 'approved' &&
        !alreadySubmitted.value,
);

/** The terms step sits between the lobby and the questions, so it looks the same. */
const acceptingTerms = computed(
    () =>
        isQuestionBased &&
        Boolean(props.exam) &&
        !examStarted.value &&
        !isPastDue.value &&
        !closed.value,
);

const onStage = computed(() => answering.value || acceptingTerms.value);

/** A running essay or code exam: no portal links to leave by accident. */
const writingExam = computed(
    () =>
        !isQuestionBased &&
        Boolean(props.exam) &&
        examStarted.value &&
        !closed.value,
);

useFocusMode(computed(() => onStage.value || writingExam.value));

/*
|--------------------------------------------------------------------------
| Timer
|--------------------------------------------------------------------------
*/

let timer: number | undefined;

/*
 * The server decides when time is up. Offset the countdown by the
 * difference between the server clock and this device's clock so a wrong
 * device clock neither shortens nor extends the attempt on screen.
 */
let serverClockOffset = props.exam?.server_now
    ? new Date(props.exam.server_now).getTime() - Date.now()
    : 0;

function serverNow() {
    return Date.now() + serverClockOffset;
}

/** Minutes a student gets if they start now; a lobby ends for all at once. */
const now = useNow({ interval: 1000 });
const minutesIfStarted = computed(() => {
    const current = now.value.getTime() + serverClockOffset;
    const ends = [
        lobby.value?.ends_at
            ? new Date(lobby.value.ends_at).getTime()
            : props.exam?.duration_minutes
              ? current + props.exam.duration_minutes * 60000
              : Infinity,
        assignment.value.due_date
            ? new Date(assignment.value.due_date).getTime()
            : Infinity,
    ];
    const left = Math.min(...ends) - current;

    return Number.isFinite(left) ? Math.max(0, Math.floor(left / 60000)) : null;
});

/** Says so once when 5 minutes, and then 1 minute, are left. */
function warnTimeLeft(before: number, left: number) {
    const minutes = [1, 5].find(
        (mark) => before > mark * 60 && left <= mark * 60 && left > 0,
    );

    if (minutes) {
        toast.warning(
            `${minutes} minute${minutes === 1 ? '' : 's'} left. Your answers are submitted automatically when time runs out.`,
            { duration: 10000 },
        );
    }
}

/** Leaving does not stop the clock, and a tap on Back is easily an accident. */
async function leaveExam() {
    if (
        props.exam &&
        !(await confirmAction({
            title: 'Leave the exam?',
            message:
                'Your exam is not submitted and the timer keeps running. To continue, open the exam again and tap Resume before time runs out.',
            confirmText: 'Leave',
            cancelText: 'Keep working',
            initialFocus: 'cancel',
        }))
    ) {
        return;
    }

    if (props.exam) {
        await draft.save();
    }

    router.visit(`/my-sections/${assignment.value.section.id}/assignments`);
}

function updateRemainingTime() {
    if (!examExpiresAt.value) {
        remainingSeconds.value = 0;

        return;
    }

    const before = remainingSeconds.value;

    remainingSeconds.value = Math.max(
        0,
        Math.floor(
            (new Date(examExpiresAt.value).getTime() - serverNow()) / 1000,
        ),
    );

    warnTimeLeft(before, remainingSeconds.value);

    if (remainingSeconds.value === 0 && examStarted.value) {
        void handleTimeUp();
    }
}

function startTimer() {
    if (timer) {
        return;
    }

    updateRemainingTime();

    timer = window.setInterval(updateRemainingTime, 1000);
}

function stopTimer() {
    if (!timer) {
        return;
    }

    window.clearInterval(timer);
    timer = undefined;
}

function formatRemainingTime() {
    const minutes = Math.floor(remainingSeconds.value / 60);

    const seconds = remainingSeconds.value % 60;

    return `${String(minutes).padStart(
        2,
        '0',
    )}:${String(seconds).padStart(2, '0')}`;
}

/*
|--------------------------------------------------------------------------
| Assignment Submission
|--------------------------------------------------------------------------
*/

async function submitEssayCode() {
    if (submitting.value || blocked.value) {
        return;
    }

    const confirmed = await confirmAction({
        title: 'Submit your answer?',
        message: props.exam
            ? 'You can submit only once. Check your work before continuing.'
            : 'Your instructor will receive this version.',
        confirmText: 'Submit',
        initialFocus: 'cancel',
    });

    // Time may have run out, or the attempt been locked, while asking.
    if (!confirmed || submitting.value || blocked.value || timeExpired.value) {
        return;
    }

    submitting.value = true;

    // No autosave may reach the server after the final submission.
    await draft.halt();

    try {
        const response = await axios.post(
            `/assignments/${assignment.value.id}/submit`,
            {
                content: essayContent.value,
            },
            {
                headers: {
                    Accept: 'application/json',
                },
            },
        );

        draft.finish();
        showApiToast(response);

        const encryptedSubmissionId =
            response.data?.data?.submission_id ?? response.data?.submission_id;

        if (encryptedSubmissionId) {
            window.location.href = `/submissions/${encryptedSubmissionId}`;

            return;
        }

        window.location.reload();
    } catch (error) {
        showApiError(error);
        draft.resume();
    } finally {
        submitting.value = false;
    }
}

/** Legacy MCQ without skipping keeps its every-question rule. */
const requireAllAnswers = computed(
    () => assignment.value.type === 'mcq' && questionSkippingRestricted.value,
);

function openReview() {
    if (blocked.value) {
        return;
    }

    navigationError.value = null;
    reviewOpen.value = true;
}

async function submitMcq() {
    if (
        submitting.value ||
        blocked.value ||
        (requireAllAnswers.value && !allAnswered.value)
    ) {
        return;
    }

    if (!isMixed && Object.keys(mcqAnswers.value).length === 0) {
        reviewOpen.value = false;
        navigationError.value =
            'Answer at least one question before submitting.';

        return;
    }

    submitting.value = true;

    // No autosave may reach the server after the final submission.
    await draft.halt();

    try {
        const response = await axios.post(
            `/assignments/${assignment.value.id}/submit`,
            submissionPayload(),
            {
                headers: {
                    Accept: 'application/json',
                },
            },
        );

        draft.finish();
        showApiToast(response);

        const encryptedSubmissionId =
            response.data?.data?.submission_id ?? response.data?.submission_id;

        if (encryptedSubmissionId) {
            window.location.href = `/submissions/${encryptedSubmissionId}`;

            return;
        }

        window.location.reload();
    } catch (error) {
        // Answers stay on screen and in the device backup.
        showApiError(error);
        draft.resume();
    } finally {
        submitting.value = false;
    }
}

/*
|--------------------------------------------------------------------------
| Autosave + Time Up
|--------------------------------------------------------------------------
*/

const draft = useExamDraft({
    url: `/assignments/${assignment.value.id}/draft`,
    serverEnabled: computed(
        () => Boolean(props.exam) && examStarted.value && !timeExpired.value,
    ),
    storageKey:
        backupOwner && props.draft_key
            ? backupKey(backupOwner, props.draft_key)
            : null,
    structureKey: props.structure_key ?? '',
    serverSavedAt: props.existing?.draft_saved_at ?? null,
    payload: submissionPayload,
    backupPayload: () =>
        isQuestionBased
            ? { positions: portableAnswers() }
            : submissionPayload(),
    onClosed: (reason, message) => {
        if (reason === 'finalized') {
            // Submitted elsewhere (another tab or device): show the
            // submitted state instead of an editor that can no longer save.
            toast.warning(
                message ??
                    'This attempt was already submitted. Showing the submitted version.',
            );
            window.setTimeout(() => window.location.reload(), 1500);

            return;
        }

        timeExpired.value = true;
    },
});

// Restore a device backup (e.g. answers made offline) once, but only if it
// matches the current questions and nothing newer was saved on the server.
(() => {
    const backup = draft.readBackup();
    const closed =
        props.existing?.status === 'approved' || alreadySubmitted.value;

    if (
        !shouldRestoreBackup(backup, {
            structure: props.structure_key ?? '',
            serverSavedAt: props.existing?.draft_saved_at,
            closed,
        })
    ) {
        if (backup && closed) {
            draft.clearBackup();
        }

        return;
    }

    const saved = backup!.payload as {
        content?: string;
        positions?: Record<string, unknown>;
    };

    if (typeof saved.content === 'string' && !isQuestionBased) {
        essayContent.value = saved.content;
    } else if (saved.positions && isQuestionBased) {
        restorePortableAnswers(saved.positions);
    }
})();

watch(
    [essayContent, mcqAnswers, mixedAnswers],
    () => {
        if (!timeExpired.value) {
            draft.touch();
        }
    },
    { deep: true },
);

let timeUpHandled = false;

/*
 * Time is up: save the latest answers, then submit them. If this device is
 * offline, the server submits the last answers it received.
 */
async function handleTimeUp() {
    if (
        timeUpHandled ||
        !props.exam ||
        props.existing?.status === 'approved' ||
        alreadySubmitted.value
    ) {
        return;
    }

    timeUpHandled = true;
    reviewOpen.value = false;
    stopTimer();

    await draft.save();
    await draft.halt();
    timeExpired.value = true;

    try {
        const response = await axios.post(
            `/assignments/${assignment.value.id}/submit`,
            { ...submissionPayload(), time_up: true },
            { headers: { Accept: 'application/json' } },
        );

        draft.finish();
        showApiToast(response);

        const id = response.data?.data?.submission_id;
        window.location.href = id ? `/submissions/${id}` : window.location.href;
    } catch (error) {
        // This device's clock was wrong: continue with the server's time.
        const left = axios.isAxiosError(error)
            ? error.response?.status === 409 && error.response.data?.data
            : null;

        if (left) {
            serverClockOffset =
                new Date(left.server_now).getTime() - Date.now();
            examExpiresAt.value = left.expires_at;
            timeExpired.value = false;
            timeUpHandled = false;
            draft.resume();
            startTimer();

            return;
        }

        showApiError(error);
    }
}

/*
|--------------------------------------------------------------------------
| Start Exam
|--------------------------------------------------------------------------
*/

async function startExam() {
    if (!termsAccepted.value || startingExam.value) {
        return;
    }

    startingExam.value = true;

    const monitored = isMonitored(props.exam);
    const fullscreenRequest =
        monitored && fullscreenSupported
            ? requestFullscreen()
            : Promise.resolve(true);

    // Fullscreen is required for monitored exams. This must happen from the
    // Start button gesture, before any network request or page transition.
    if (!(await fullscreenRequest)) {
        recordOrQueueEvent('fullscreen_denied', {
            source: 'start_button',
        });
        toast.error(
            'Fullscreen is required for this proctored exam. Allow fullscreen and try again.',
        );
        startingExam.value = false;

        return;
    }

    try {
        const response = await axios.post(
            `/assignments/${assignment.value.id}/start`,
            {
                terms_accepted: true,
            },
            {
                headers: {
                    Accept: 'application/json',
                },
            },
        );

        showApiToast(response);

        const data = response.data?.data ?? {};

        lobby.value = data.lobby ?? lobby.value;

        if (data.server_now) {
            serverClockOffset =
                new Date(data.server_now).getTime() - Date.now();
        }

        assignment.value = {
            ...assignment.value,
            questions: data.questions ?? assignment.value.questions,
        };
        examStartedAt.value = data.started_at ?? examStartedAt.value;
        examExpiresAt.value = data.expires_at ?? examExpiresAt.value;
        termsAcceptedAt.value = data.terms_accepted_at ?? termsAcceptedAt.value;
        termsAccepted.value = true;
        submissionId.value = data.submission_id ?? submissionId.value;
        pendingEvents.value.push(...pendingStartEvents.splice(0));

        await nextTick();

        if (props.exam?.proctoring_enabled) {
            attachMonitoring();

            if (document.fullscreenElement) {
                reportEvent('fullscreen_entered', {
                    source: 'exam_started',
                });
            }
        }
    } catch (error) {
        showApiError(error);

        // Opened before the lobby was: wait there instead of at the terms.
        if (
            axios.isAxiosError(error) &&
            error.response?.data?.data?.lobby === true
        ) {
            if (document.fullscreenElement) {
                void document.exitFullscreen().catch(() => undefined);
            }

            router.visit(`/assignments/${assignment.value.id}/submit`);
        }
    } finally {
        startingExam.value = false;
    }
}

/*
|--------------------------------------------------------------------------
| Camera Permission
|--------------------------------------------------------------------------
*/

/** Long enough to answer the prompt; a browser that never replies is skipped. */
const CAMERA_WAIT_MS = 20000;
const askingCamera = ref(false);
let cameraAsked = false;

// Asked when the terms are accepted, before fullscreen: the prompt can close
// fullscreen, which looked like the student leaving it.
watch(termsAccepted, async (accepted) => {
    if (
        !accepted ||
        cameraAsked ||
        examStarted.value ||
        !isMonitored(props.exam)
    ) {
        return;
    }

    cameraAsked = true;

    if ((await checkCameraPermission()) === false) {
        recordOrQueueEvent('camera_permission_denied', {
            source: 'getUserMedia',
        });
    }
});

async function checkCameraPermission() {
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        return null;
    }

    askingCamera.value = true;
    const giveUp = window.setTimeout(() => {
        askingCamera.value = false;
    }, CAMERA_WAIT_MS);

    try {
        const stream = await navigator.mediaDevices.getUserMedia({
            video: true,
            audio: false,
        });

        stream.getTracks().forEach((track) => track.stop());

        return true;
    } catch {
        return false;
    } finally {
        window.clearTimeout(giveUp);
        askingCamera.value = false;
    }
}

/*
|--------------------------------------------------------------------------
| MCQ Navigation
|--------------------------------------------------------------------------
*/

function previousQuestion() {
    currentQuestionIndex.value = Math.max(0, currentQuestionIndex.value - 1);
}

function nextQuestion() {
    if (
        questionSkippingRestricted.value &&
        currentQuestion.value &&
        !isAnswered(answerFor(currentQuestion.value.id))
    ) {
        navigationError.value = 'Answer this question before continuing.';

        return;
    }

    navigationError.value = null;
    currentQuestionIndex.value = Math.min(
        assignment.value.questions.length - 1,
        currentQuestionIndex.value + 1,
    );
}

/*
|--------------------------------------------------------------------------
| Proctoring State
|--------------------------------------------------------------------------
*/

let flushTimer: number | undefined;

let lastResizeReport = 0;

let monitoringAttached = false;

let flushingEvents = false;

/** The server refuses larger batches. */
const MAX_EVENTS_PER_REQUEST = 20;

const eventDeliveryError = ref(false);

const pendingEvents = ref<PendingEvent[]>([]);
const pendingStartEvents: PendingEvent[] = [];

/*
|--------------------------------------------------------------------------
| Monitoring Helpers
|--------------------------------------------------------------------------
*/

const monitoringActive = computed(
    () =>
        monitoringAttached &&
        examStarted.value &&
        Boolean(props.exam?.proctoring_enabled),
);

/*
 * On a phone the keyboard, the address bar and rotation all resize the
 * window, so a resize says nothing about leaving the exam.
 */
const reportsResize = !window.matchMedia('(pointer: coarse)').matches;

const monitoringText = reportsResize
    ? 'Monitoring active: tab, window, fullscreen, clipboard, and resize activity is being recorded.'
    : 'Monitoring active: tab, window, fullscreen, and clipboard activity is being recorded.';

let eventNumber = 0;
const pageKey = `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 10)}`;

function getMonitoringMetadata() {
    return {
        // Lets the server ignore an event that is sent twice.
        event_id: `${pageKey}-${++eventNumber}`,
        visible: !document.hidden,
        fullscreen: Boolean(document.fullscreenElement),
        timestamp: new Date().toISOString(),
    };
}

/*
|--------------------------------------------------------------------------
| Queue Event
|--------------------------------------------------------------------------
*/

let lastTabEvent = { type: '', at: 0 };

function reportEvent(
    eventType: MonitorEvent,
    metadata: Record<string, number | string | boolean> = {},
) {
    if (
        !submissionId.value ||
        !examStarted.value ||
        !props.exam?.proctoring_enabled
    ) {
        return;
    }

    // One tab switch fires both window blur and visibilitychange.
    if (eventType === 'tab_hidden' || eventType === 'tab_visible') {
        if (
            eventType === lastTabEvent.type &&
            Date.now() - lastTabEvent.at < 1000
        ) {
            return;
        }

        lastTabEvent = { type: eventType, at: Date.now() };
    }

    pendingEvents.value.push({
        event_type: eventType,
        metadata: {
            ...metadata,
            ...getMonitoringMetadata(),
        },
    });

    void flushEvents();
}

function recordOrQueueEvent(
    eventType: MonitorEvent,
    metadata: Record<string, number | string | boolean> = {},
) {
    if (submissionId.value && examStarted.value) {
        reportEvent(eventType, metadata);

        return;
    }

    pendingStartEvents.push({
        event_type: eventType,
        metadata: {
            ...metadata,
            ...getMonitoringMetadata(),
        },
    });
}

/*
|--------------------------------------------------------------------------
| Flush Monitoring Events
|--------------------------------------------------------------------------
*/

async function flushEvents() {
    if (
        flushingEvents ||
        !submissionId.value ||
        pendingEvents.value.length === 0
    ) {
        return;
    }

    flushingEvents = true;

    try {
        while (submissionId.value && pendingEvents.value.length > 0) {
            const events = pendingEvents.value.splice(
                0,
                MAX_EVENTS_PER_REQUEST,
            );

            try {
                const response = await axios.post(
                    `/submissions/${submissionId.value}/proctoring-events`,
                    {
                        events,
                    },
                    {
                        headers: {
                            Accept: 'application/json',
                        },
                        timeout: 10000,
                    },
                );

                if (response.data?.success === false) {
                    throw new Error(
                        response.data?.message ??
                            'Failed to send monitoring events.',
                    );
                }

                eventDeliveryError.value = false;
            } catch (error) {
                // The attempt is closed: sending again cannot help.
                if (
                    axios.isAxiosError(error) &&
                    [403, 404, 422].includes(error.response?.status ?? 0)
                ) {
                    continue;
                }

                pendingEvents.value.unshift(...events);

                eventDeliveryError.value = true;

                console.error('PROCTORING EVENT ERROR:', error);

                break;
            }
        }
    } finally {
        flushingEvents = false;
    }
}

/*
|--------------------------------------------------------------------------
| Retry Monitoring Queue
|--------------------------------------------------------------------------
*/

function startFlushRetry() {
    if (flushTimer) {
        return;
    }

    flushTimer = window.setInterval(() => {
        if (pendingEvents.value.length > 0) {
            void flushEvents();
        }
    }, 5000);
}

function stopFlushRetry() {
    if (!flushTimer) {
        return;
    }

    window.clearInterval(flushTimer);
    flushTimer = undefined;
}

/*
|--------------------------------------------------------------------------
| Fullscreen
|--------------------------------------------------------------------------
*/

function handleFullscreenChange() {
    if (document.fullscreenElement) {
        const eventType = fullscreenLost.value
            ? 'fullscreen_recovered'
            : 'fullscreen_entered';
        fullscreenLost.value = false;

        reportEvent(eventType, {
            source: 'fullscreenchange',
        });

        return;
    }

    fullscreenLost.value = true;
    reportEvent('fullscreen_exited', {
        source: 'fullscreenchange',
    });
}

async function restoreFullscreen() {
    if (await requestFullscreen()) {
        return;
    }

    reportEvent('fullscreen_denied', {
        source: 'restore_button',
    });
    toast.error(
        'Fullscreen could not be enabled. Check your browser permission and try again.',
    );
}

async function requestFullscreen(): Promise<boolean> {
    if (!document.documentElement.requestFullscreen) {
        return Boolean(document.fullscreenElement);
    }

    if (document.fullscreenElement) {
        return true;
    }

    try {
        await document.documentElement.requestFullscreen();

        return Boolean(document.fullscreenElement);
    } catch {
        return false;
    }
}

/*
|--------------------------------------------------------------------------
| Window / Tab Monitoring
|--------------------------------------------------------------------------
*/

/*
 * A notification, a permission prompt or the phone's status bar takes focus
 * for a moment while the exam stays on screen. Only a lasting loss of focus
 * counts; leaving the tab is reported at once by visibilitychange.
 */
const BLUR_MS = 2000;
let blurTimer: number | undefined;

function cancelBlur() {
    window.clearTimeout(blurTimer);
    blurTimer = undefined;
}

function handleWindowBlur() {
    if (askingCamera.value) {
        return;
    }

    cancelBlur();
    blurTimer = window.setTimeout(() => {
        blurTimer = undefined;

        if (!document.hidden && !document.hasFocus()) {
            reportEvent('tab_hidden', {
                source: 'window_blur',
            });
        }
    }, BLUR_MS);
}

function handleWindowFocus() {
    // Back before it counted, so there is no return to report either.
    if (blurTimer !== undefined) {
        cancelBlur();

        return;
    }

    reportEvent('tab_visible', {
        source: 'window_focus',
    });
}

function handlePageHide() {
    reportEvent('tab_hidden', {
        source: 'pagehide',
    });

    void flushEvents();
}

function handleVisibilityChange() {
    if (document.hidden) {
        reportEvent('tab_hidden', {
            source: 'visibilitychange',
        });

        return;
    }

    reportEvent('tab_visible', {
        source: 'visibilitychange',
    });
}

function handleResize() {
    const now = Date.now();

    if (now - lastResizeReport < 1000) {
        return;
    }

    lastResizeReport = now;

    reportEvent('window_resized', {
        width: window.innerWidth,
        height: window.innerHeight,
    });
}

/*
|--------------------------------------------------------------------------
| Clipboard Monitoring
|--------------------------------------------------------------------------
*/

function handleCopy() {
    reportEvent('copy_detected', {
        source: 'clipboard',
    });
}

function handlePaste() {
    reportEvent('paste_detected', {
        source: 'clipboard',
    });
}

function handleCut() {
    reportEvent('cut_detected', {
        source: 'clipboard',
    });
}

function handleContextMenu(event: MouseEvent) {
    reportEvent('context_menu_used', {
        x: event.clientX,
        y: event.clientY,
    });
}

function handleKeyDown(event: KeyboardEvent) {
    if (event.key === 'PrintScreen') {
        reportEvent('print_screen_suspected', {
            source: 'keyboard',
        });
    }
}

/*
|--------------------------------------------------------------------------
| Monitoring Lifecycle
|--------------------------------------------------------------------------
*/

function attachMonitoring() {
    if (
        monitoringAttached ||
        closed.value ||
        !examStarted.value ||
        !props.exam?.proctoring_enabled ||
        !submissionId.value
    ) {
        return;
    }

    monitoringAttached = true;

    startFlushRetry();

    document.addEventListener('visibilitychange', handleVisibilityChange);

    document.addEventListener('fullscreenchange', handleFullscreenChange);

    document.addEventListener('copy', handleCopy);

    document.addEventListener('paste', handlePaste);

    document.addEventListener('cut', handleCut);

    document.addEventListener('contextmenu', handleContextMenu);

    document.addEventListener('keydown', handleKeyDown);

    if (reportsResize) {
        window.addEventListener('resize', handleResize);
    }

    window.addEventListener('blur', handleWindowBlur);

    window.addEventListener('focus', handleWindowFocus);

    window.addEventListener('pagehide', handlePageHide);

    if (!fullscreenSupported) {
        reportEvent('fullscreen_denied', {
            source: 'unsupported_browser',
        });
    } else if (!document.fullscreenElement && !fullscreenLost.value) {
        // Fullscreen was left before this listener existed, e.g. while the
        // start request was still in flight.
        fullscreenLost.value = true;
        reportEvent('fullscreen_exited', {
            source: 'monitoring_attached',
        });
    }

    reportEvent('heartbeat', {
        source: 'monitoring_attached',
        visible: !document.hidden,
        fullscreen: Boolean(document.fullscreenElement),
    });
}

function detachMonitoring() {
    if (!monitoringAttached) {
        stopFlushRetry();

        return;
    }

    monitoringAttached = false;
    cancelBlur();

    document.removeEventListener('visibilitychange', handleVisibilityChange);

    document.removeEventListener('fullscreenchange', handleFullscreenChange);

    document.removeEventListener('copy', handleCopy);

    document.removeEventListener('paste', handlePaste);

    document.removeEventListener('cut', handleCut);

    document.removeEventListener('contextmenu', handleContextMenu);

    document.removeEventListener('keydown', handleKeyDown);

    window.removeEventListener('resize', handleResize);

    window.removeEventListener('blur', handleWindowBlur);

    window.removeEventListener('focus', handleWindowFocus);

    window.removeEventListener('pagehide', handlePageHide);

    void flushEvents();

    stopFlushRetry();
}

/*
|--------------------------------------------------------------------------
| Watch Exam State
|--------------------------------------------------------------------------
*/

watch(
    hasTimer,
    (timed) => {
        if (timed) {
            startTimer();
        } else {
            stopTimer();
        }
    },
    {
        immediate: true,
    },
);

/*
|--------------------------------------------------------------------------
| Watch Monitoring State
|--------------------------------------------------------------------------
*/

watch(
    [examStarted, () => props.exam?.proctoring_enabled, submissionId, closed],
    ([started, , , isClosed]) => {
        if (
            !isClosed &&
            started &&
            props.exam?.proctoring_enabled &&
            submissionId.value
        ) {
            attachMonitoring();
        } else {
            detachMonitoring();
        }
    },
    {
        immediate: true,
    },
);

/*
|--------------------------------------------------------------------------
| Cleanup
|--------------------------------------------------------------------------
*/

onBeforeUnmount(() => {
    stopTimer();
    detachMonitoring();

    // Fullscreen belongs to the exam, and page changes do not end it. Last, so
    // that it is not recorded as the student breaking out.
    if (document.fullscreenElement) {
        void document.exitFullscreen().catch(() => undefined);
    }
});
</script>

<template>
    <Head :title="`Submit — ${assignment.title}`" />

    <div
        class="w-full min-w-0 flex-1"
        :class="
            onStage
                ? 'dark exam-stage flex min-h-dvh flex-col'
                : 'min-h-full bg-muted/20'
        "
    >
        <!-- ==========================================================
             ANSWERING: TOP BAR
        =========================================================== -->
        <div
            v-if="answering"
            class="sticky top-0 z-30 border-b bg-background/95 px-3 py-2.5 backdrop-blur supports-[backdrop-filter]:bg-background/80 sm:px-6"
        >
            <div class="flex items-center gap-3">
                <Button
                    type="button"
                    variant="outline"
                    size="icon"
                    class="h-9 w-9 shrink-0"
                    @click="leaveExam"
                >
                    <ArrowLeft class="h-4 w-4" />
                    <span class="sr-only"> Back </span>
                </Button>

                <div class="min-w-0 flex-1">
                    <h1 class="truncate text-sm font-semibold sm:text-base">
                        {{ assignment.title }}
                    </h1>
                    <p class="text-xs text-muted-foreground sm:text-sm">
                        {{
                            `${answeredCount} of ${assignment.questions.length} answered`
                        }}
                    </p>
                </div>

                <p
                    v-if="exam && hasTimer"
                    :key="timerStage"
                    class="flex shrink-0 items-center gap-1.5 font-mono text-lg font-bold tabular-nums"
                    :class="
                        timerStage === 'last-minute'
                            ? 'animate-nudge text-red-600 dark:text-red-400'
                            : timerStage === 'soon'
                              ? 'animate-nudge text-amber-700 dark:text-amber-300'
                              : ''
                    "
                >
                    <Clock class="size-4" aria-hidden="true" />
                    <span class="sr-only">Time remaining</span>
                    {{ formatRemainingTime() }}
                </p>

                <Button
                    v-if="!isLastQuestion"
                    type="button"
                    variant="ghost"
                    size="sm"
                    class="shrink-0"
                    :disabled="submitting || timeExpired || blocked"
                    @click="openReview"
                >
                    Finish
                </Button>
            </div>
            <div
                class="mt-2 h-1 overflow-hidden rounded-full bg-muted"
                aria-hidden="true"
            >
                <div
                    class="h-full rounded-full bg-primary transition-[width] duration-300 motion-reduce:transition-none"
                    :style="{
                        width: `${assignment.questions.length ? (answeredCount / assignment.questions.length) * 100 : 0}%`,
                    }"
                />
            </div>
        </div>

        <div
            class="flex w-full flex-col gap-5 p-3 sm:p-5"
            :class="
                answering
                    ? 'mx-auto max-w-screen-2xl flex-1'
                    : acceptingTerms
                      ? 'mx-auto max-w-5xl flex-1 sm:gap-6'
                      : 'mx-auto max-w-6xl sm:gap-6 lg:p-8'
            "
        >
            <!-- ==========================================================
                 HEADER
            =========================================================== -->
            <template v-if="acceptingTerms">
                <div>
                    <Button
                        variant="outline"
                        size="icon"
                        as-child
                        class="size-9"
                    >
                        <Link
                            :href="`/my-sections/${assignment.section.id}/assignments`"
                        >
                            <ArrowLeft class="size-4" />
                            <span class="sr-only">Back</span>
                        </Link>
                    </Button>
                </div>

                <header
                    class="w-full rounded-2xl bg-background/70 px-5 pt-7 pb-6 text-center sm:px-8"
                >
                    <h1 class="text-2xl font-bold break-words sm:text-3xl">
                        {{ assignment.title }}
                    </h1>
                    <p class="mt-2 text-sm text-muted-foreground">
                        {{ assignment.section.subject.code }} ·
                        {{ assignment.section.name }}
                    </p>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Max {{ assignment.max_score }} pts
                        <template v-if="assignment.due_date">
                            · Due {{ formatDateTime(assignment.due_date) }}
                        </template>
                    </p>
                </header>
            </template>

            <div
                v-else-if="!answering"
                class="rounded-2xl border bg-card px-4 py-4 shadow-sm sm:px-6"
            >
                <div class="flex min-w-0 items-start gap-3 sm:gap-4">
                    <Button
                        v-if="writingExam"
                        type="button"
                        variant="outline"
                        size="icon"
                        class="mt-0.5 h-9 w-9 shrink-0"
                        @click="leaveExam"
                    >
                        <ArrowLeft class="h-4 w-4" />
                        <span class="sr-only"> Back </span>
                    </Button>
                    <Button
                        v-else
                        variant="outline"
                        size="icon"
                        as-child
                        class="mt-0.5 h-9 w-9 shrink-0"
                    >
                        <Link
                            :href="`/my-sections/${assignment.section.id}/assignments`"
                        >
                            <ArrowLeft class="h-4 w-4" />

                            <span class="sr-only"> Back </span>
                        </Link>
                    </Button>

                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <h1
                                class="text-lg font-semibold tracking-tight break-words sm:text-xl"
                            >
                                {{ assignment.title }}
                            </h1>

                            <Badge variant="secondary" class="shrink-0">
                                {{ assignmentTypeLabel(assignment.type) }}
                            </Badge>
                            <Badge
                                v-if="exam"
                                variant="outline"
                                class="shrink-0"
                            >
                                <Timer aria-hidden="true" />
                                Timed exam
                            </Badge>
                        </div>

                        <div
                            class="mt-2 flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground sm:text-sm"
                        >
                            <span class="flex items-center gap-1.5">
                                <BookOpen class="h-3.5 w-3.5 shrink-0" />

                                {{ assignment.section.subject.code }}
                            </span>

                            <span
                                class="hidden text-muted-foreground/50 sm:inline"
                            >
                                •
                            </span>

                            <span class="break-words">
                                {{ assignment.section.name }}
                            </span>

                            <span
                                class="hidden text-muted-foreground/50 sm:inline"
                            >
                                •
                            </span>

                            <span>
                                Max
                                {{ assignment.max_score }}
                                pts
                            </span>

                            <span
                                v-if="assignment.due_date"
                                class="flex items-center gap-1.5"
                                :class="
                                    isPastDue ? 'font-medium text-red-600' : ''
                                "
                            >
                                <Clock class="h-3.5 w-3.5 shrink-0" />

                                Due
                                {{ formatDateTime(assignment.due_date) }}
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ==========================================================
                 INSTRUCTIONS
            =========================================================== -->
            <details
                class="group rounded-2xl border bg-card shadow-sm"
                :class="acceptingTerms ? 'mx-auto w-full max-w-3xl' : ''"
                :open="!answering && !examStarted"
            >
                <summary
                    class="flex cursor-pointer list-none items-center justify-between gap-3 rounded-2xl px-4 py-3.5 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:px-6 [&::-webkit-details-marker]:hidden"
                >
                    <span class="text-sm font-semibold">Instructions</span>
                    <span
                        class="flex items-center gap-1 text-xs text-muted-foreground"
                    >
                        <span class="group-open:hidden">Show</span>
                        <span class="hidden group-open:inline">Hide</span>
                        <ChevronDown
                            class="size-4 transition-transform group-open:rotate-180 motion-reduce:transition-none"
                            aria-hidden="true"
                        />
                    </span>
                </summary>

                <div class="border-t px-4 py-5 sm:px-6">
                    <div
                        class="rich-text-content text-sm leading-7 break-words text-foreground/90"
                        v-html="
                            sanitizeRichText(
                                assignment.instructions ||
                                    'No instructions provided.',
                            )
                        "
                    />
                </div>
            </details>

            <!-- ==========================================================
                 TIMED EXAM
            =========================================================== -->
            <section
                v-if="exam && !closed"
                :class="
                    answering
                        ? ''
                        : acceptingTerms
                          ? 'mx-auto w-full max-w-3xl rounded-2xl border bg-card'
                          : 'overflow-hidden rounded-2xl border border-amber-200 bg-card shadow-sm dark:border-amber-900'
                "
            >
                <!-- Exam Header -->
                <div
                    v-if="!onStage"
                    class="border-b border-amber-200 bg-amber-50/70 px-4 py-4 sm:px-6 dark:border-amber-900 dark:bg-amber-950/20"
                >
                    <div
                        class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <div class="flex min-w-0 items-start gap-3">
                            <div
                                class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-amber-100 dark:bg-amber-900/40"
                            >
                                <Timer
                                    class="h-5 w-5 text-amber-700 dark:text-amber-400"
                                />
                            </div>

                            <div class="min-w-0">
                                <h2
                                    class="font-semibold text-amber-950 dark:text-amber-100"
                                >
                                    Timed exam
                                </h2>

                                <p
                                    class="mt-1 text-xs leading-relaxed text-amber-800 sm:text-sm dark:text-amber-300"
                                >
                                    Your exam attempt is timed. Activity may be
                                    recorded for faculty review.
                                </p>
                            </div>
                        </div>

                        <div
                            v-if="hasTimer"
                            class="flex shrink-0 items-center gap-3 rounded-xl border border-amber-200 bg-white px-4 py-2.5 shadow-sm dark:border-amber-800 dark:bg-amber-950/40"
                        >
                            <Clock
                                class="h-4 w-4 text-amber-700 dark:text-amber-400"
                            />

                            <div>
                                <p
                                    class="text-[10px] font-semibold tracking-wider text-muted-foreground uppercase"
                                >
                                    Time remaining
                                </p>

                                <p
                                    class="font-mono text-xl font-bold tabular-nums"
                                    :class="
                                        remainingSeconds < 60
                                            ? 'text-red-600'
                                            : ''
                                    "
                                >
                                    {{ formatRemainingTime() }}
                                </p>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Accept Terms -->
                <div
                    v-if="!examStarted && !isPastDue"
                    class="space-y-5 px-4 py-5 sm:px-6 sm:py-6"
                >
                    <div class="rounded-xl border bg-muted/30 p-4">
                        <div class="flex items-start gap-3">
                            <ShieldCheck
                                class="mt-0.5 h-5 w-5 shrink-0 text-muted-foreground"
                            />

                            <div class="min-w-0">
                                <p class="text-sm font-medium">
                                    Before you begin
                                </p>

                                <p
                                    class="mt-1 text-xs leading-relaxed text-muted-foreground sm:text-sm"
                                >
                                    Accept the terms to reveal the exam
                                    questions. Make sure you are ready to
                                    complete the attempt within the allotted
                                    time.
                                </p>
                            </div>
                        </div>
                    </div>

                    <p
                        v-if="minutesIfStarted !== null"
                        class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200"
                    >
                        <span class="font-semibold">
                            {{
                                minutesIfStarted < 1
                                    ? 'You have less than a minute'
                                    : `You have about ${minutesIfStarted} minute${minutesIfStarted === 1 ? '' : 's'}`
                            }}
                            if you start now.
                        </span>
                        <template v-if="lobby?.ends_at">
                            The exam ends at the same time for everyone, even if
                            you start late.
                        </template>
                        Your answers are submitted automatically when time runs
                        out.
                    </p>

                    <label
                        class="flex cursor-pointer items-start gap-3 rounded-xl border p-4 transition-colors hover:bg-muted/30"
                    >
                        <input
                            v-model="termsAccepted"
                            type="checkbox"
                            class="mt-0.5 h-4 w-4 shrink-0 accent-primary"
                        />

                        <span
                            v-if="exam?.proctoring_enabled"
                            class="text-sm leading-relaxed"
                        >
                            I understand that this attempt is timed and that tab
                            changes, window activity, fullscreen changes, and
                            clipboard activity may be recorded for faculty
                            review.
                        </span>
                        <span v-else class="text-sm leading-relaxed">
                            I understand that this attempt is timed and is
                            submitted automatically when the time runs out.
                        </span>
                    </label>

                    <Button
                        type="button"
                        class="w-full sm:w-auto"
                        :disabled="
                            !termsAccepted || startingExam || askingCamera
                        "
                        @click="startExam"
                    >
                        {{
                            startingExam
                                ? 'Starting Exam...'
                                : askingCamera
                                  ? 'Answer the camera request first'
                                  : 'Accept Terms and Start Exam'
                        }}
                    </Button>
                </div>

                <!-- Active Exam -->
                <div
                    v-else-if="examStarted"
                    class="space-y-3"
                    :class="answering ? '' : 'px-4 py-4 sm:px-6'"
                >
                    <LobbyWatch
                        v-if="lobby"
                        :assignment-id="assignment.id"
                        @locked="setLocked"
                        @closed="closedByServer"
                    />

                    <div
                        v-if="fullscreenLost"
                        class="rounded-xl border border-red-300 bg-red-50 p-4 text-sm text-red-900 dark:border-red-500/50 dark:bg-red-950/30 dark:text-red-200"
                        role="alert"
                    >
                        <p class="font-semibold">
                            Fullscreen is required to continue this proctored
                            exam.
                        </p>
                        <p class="mt-1 leading-relaxed">
                            Return to fullscreen to continue answering. Your
                            timer remains controlled by the server.
                        </p>
                        <Button
                            type="button"
                            class="mt-3 w-full sm:w-auto"
                            @click="restoreFullscreen"
                        >
                            Return to fullscreen
                        </Button>
                    </div>

                    <p
                        v-if="answering && exam.proctoring_enabled"
                        class="text-xs text-muted-foreground"
                    >
                        {{
                            monitoringActive
                                ? monitoringText
                                : 'Monitoring is initializing...'
                        }}
                    </p>
                    <p
                        v-if="answering && eventDeliveryError"
                        class="text-xs font-medium text-red-400"
                    >
                        Monitoring connection interrupted. Events will be
                        retried automatically. Keep this page open and notify
                        your instructor if the problem continues.
                    </p>

                    <div
                        v-if="!answering"
                        class="flex items-start gap-3 rounded-xl bg-muted/30 p-4"
                    >
                        <CheckCircle2
                            class="mt-0.5 h-5 w-5 shrink-0 text-green-600"
                        />

                        <div class="min-w-0">
                            <p class="text-sm font-medium">
                                Exam attempt active
                            </p>

                            <p
                                v-if="exam.proctoring_enabled"
                                class="mt-1 text-xs leading-relaxed text-muted-foreground"
                            >
                                {{
                                    monitoringActive
                                        ? monitoringText
                                        : 'Monitoring is initializing...'
                                }}
                            </p>

                            <p
                                v-if="eventDeliveryError"
                                class="mt-2 text-xs leading-relaxed font-medium text-red-600"
                            >
                                Monitoring connection interrupted. Events will
                                be retried automatically. Keep this page open
                                and notify your instructor if the problem
                                continues.
                            </p>
                        </div>
                    </div>

                    <p
                        v-if="exam.proctoring_enabled && !fullscreenSupported"
                        class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200"
                        role="status"
                    >
                        This browser does not support fullscreen. You can
                        continue, and this is recorded for faculty review.
                    </p>

                    <p
                        v-if="timeExpired"
                        class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200"
                        role="alert"
                    >
                        Time is up. Your last saved answers are being submitted.
                        If this page doesn't move on, reload it; your saved
                        answers are submitted for you.
                    </p>

                    <AutosaveStatus
                        v-else-if="existing?.status !== 'approved'"
                        :state="draft.state.value"
                        :saved-at="draft.savedAt.value"
                        :online="draft.online.value"
                        @retry="draft.save()"
                    />
                </div>
            </section>

            <!-- ==========================================================
                 PAST DUE
            =========================================================== -->
            <div
                v-if="deadlinePassed"
                class="flex items-start gap-3 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700 dark:border-red-900 dark:bg-red-950/20 dark:text-red-400"
            >
                <Clock class="mt-0.5 h-4 w-4 shrink-0" />

                <p v-if="existing" class="leading-relaxed">
                    This assignment is past its due date, so your submission can
                    no longer be changed.
                    <Link
                        :href="`/submissions/${existing.id}`"
                        class="font-medium underline underline-offset-4"
                    >
                        View submission
                    </Link>
                </p>
                <p v-else class="leading-relaxed">
                    This assignment is past its due date and can no longer be
                    submitted.
                </p>
            </div>

            <!-- ==========================================================
                 ALREADY APPROVED
            =========================================================== -->
            <div
                v-else-if="existing?.status === 'approved'"
                class="rounded-2xl border border-green-200 bg-green-50 p-4 dark:border-green-900 dark:bg-green-950/20"
            >
                <div
                    class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between"
                >
                    <div class="flex items-start gap-3">
                        <CheckCircle2
                            class="mt-0.5 h-5 w-5 shrink-0 text-green-600"
                        />

                        <p
                            class="text-sm leading-relaxed text-green-700 dark:text-green-400"
                        >
                            {{ closedReasonText(existing.closed_reason) }}
                            Your submission has been graded and approved. You
                            can no longer edit it.
                        </p>
                    </div>

                    <Button
                        variant="outline"
                        size="sm"
                        class="w-full shrink-0 sm:w-auto"
                        as-child
                    >
                        <Link :href="`/submissions/${existing.id}`">
                            View result
                        </Link>
                    </Button>
                </div>
            </div>

            <!-- ==========================================================
                 MIXED — SUBMITTED, AWAITING GRADING
            =========================================================== -->
            <div
                v-else-if="alreadySubmitted && existing"
                class="rounded-2xl border bg-card p-4 shadow-sm"
            >
                <div
                    class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between"
                >
                    <div class="flex items-start gap-3">
                        <CheckCircle2
                            class="mt-0.5 h-5 w-5 shrink-0 text-green-600"
                        />
                        <p class="text-sm leading-relaxed">
                            {{
                                closedReasonText(existing.closed_reason) ||
                                'Your answers were submitted.'
                            }}
                            Your instructor will release your score after
                            grading.
                        </p>
                    </div>
                    <Button
                        variant="outline"
                        size="sm"
                        class="w-full shrink-0 sm:w-auto"
                        as-child
                    >
                        <Link :href="`/submissions/${existing.id}`">
                            View submission
                        </Link>
                    </Button>
                </div>
            </div>

            <!-- ==========================================================
                 ESSAY
            =========================================================== -->
            <form
                v-else-if="
                    assignment.type === 'essay' && (!exam || examStarted)
                "
                class="overflow-hidden rounded-2xl border bg-card shadow-sm"
                @submit.prevent="submitEssayCode"
            >
                <div class="border-b px-4 py-4 sm:px-6">
                    <h2 class="text-sm font-semibold">
                        <label for="essay-response">Your essay</label>
                    </h2>
                    <p class="mt-0.5 text-xs text-muted-foreground">
                        Write your response below.
                    </p>
                </div>

                <div class="p-4 sm:p-6">
                    <textarea
                        id="essay-response"
                        v-model="essayContent"
                        :disabled="blocked"
                        rows="16"
                        required
                        minlength="10"
                        placeholder="Write your essay here…"
                        class="min-h-[300px] w-full resize-y rounded-xl border bg-background px-4 py-3 text-sm leading-7 shadow-sm transition outline-none focus:border-primary focus:ring-2 focus:ring-primary/20 sm:min-h-[400px]"
                    ></textarea>
                </div>

                <div
                    class="flex flex-col gap-3 border-t bg-muted/20 px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6"
                >
                    <p class="text-xs leading-relaxed text-muted-foreground">
                        Your essay will be graded by AI and reviewed by your
                        faculty.
                    </p>

                    <Button
                        type="submit"
                        class="w-full sm:w-auto"
                        :disabled="submitting || blocked"
                    >
                        {{
                            submitting
                                ? 'Submitting...'
                                : existing
                                  ? 'Update submission'
                                  : 'Submit essay'
                        }}
                    </Button>
                </div>
            </form>

            <!-- ==========================================================
                 CODE
            =========================================================== -->
            <form
                v-else-if="assignment.type === 'code' && (!exam || examStarted)"
                class="overflow-hidden rounded-2xl border bg-card shadow-sm"
                @submit.prevent="submitEssayCode"
            >
                <div class="border-b px-4 py-4 sm:px-6">
                    <div
                        class="flex flex-wrap items-center justify-between gap-3"
                    >
                        <div>
                            <h2 class="text-sm font-semibold">
                                <label for="code-response">Your code</label>
                            </h2>
                            <p class="mt-0.5 text-xs text-muted-foreground">
                                Enter your solution using the required language.
                            </p>
                        </div>

                        <Badge
                            variant="outline"
                            class="shrink-0 font-mono text-xs"
                        >
                            {{ assignment.language ?? 'any' }}
                        </Badge>
                    </div>
                </div>

                <div class="bg-zinc-950 p-2 sm:p-3">
                    <textarea
                        id="code-response"
                        v-model="essayContent"
                        :disabled="blocked"
                        rows="20"
                        required
                        placeholder="# Write your code here…"
                        spellcheck="false"
                        class="min-h-[350px] w-full resize-y rounded-lg border border-zinc-800 bg-zinc-950 px-4 py-3 font-mono text-xs leading-6 text-green-400 outline-none placeholder:text-zinc-600 focus:border-zinc-700 focus:ring-2 focus:ring-primary/20 sm:min-h-[500px] sm:text-sm"
                    ></textarea>
                </div>

                <div
                    class="flex flex-col gap-3 border-t bg-muted/20 px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6"
                >
                    <p class="text-xs leading-relaxed text-muted-foreground">
                        Your code will be evaluated by AI and reviewed by your
                        faculty.
                    </p>

                    <Button
                        type="submit"
                        class="w-full sm:w-auto"
                        :disabled="submitting || blocked"
                    >
                        {{
                            submitting
                                ? 'Submitting...'
                                : existing
                                  ? 'Update submission'
                                  : 'Submit code'
                        }}
                    </Button>
                </div>
            </form>

            <!-- ==========================================================
                 QUESTION-BASED (MCQ + MIXED)
            =========================================================== -->
            <div
                v-else-if="isQuestionBased && (!exam || examStarted)"
                class="flex min-w-0 flex-1 flex-col gap-4"
            >
                <p
                    v-if="navigationError"
                    class="rounded-md border border-destructive/40 bg-destructive/5 px-3 py-2 text-sm text-destructive"
                    role="alert"
                    aria-live="assertive"
                >
                    {{ navigationError }}
                </p>

                <section
                    v-if="currentQuestion"
                    v-show="!blocked"
                    id="question-panel"
                    tabindex="-1"
                    class="flex min-w-0 flex-1 flex-col pb-1 focus:outline-none"
                    :aria-label="`Question ${currentQuestionIndex + 1} of ${assignment.questions.length}`"
                >
                    <QuestionInput
                        :key="currentQuestion.id"
                        :class="slide"
                        :model-value="answerFor(currentQuestion.id)"
                        :question="currentQuestion"
                        :number="currentQuestionIndex + 1"
                        :disabled="timeExpired || submitting || blocked"
                        :total="assignment.questions.length"
                        stage
                        @update:model-value="
                            setAnswer(currentQuestion.id, $event)
                        "
                    />
                </section>

                <p
                    v-if="!exam"
                    class="text-center text-xs text-muted-foreground"
                >
                    Your answers are kept on this device until you submit.
                </p>

                <SubmitReviewDialog
                    v-model:open="reviewOpen"
                    :answered="answeredFlags"
                    :submitting="submitting"
                    :require-all="requireAllAnswers"
                    @confirm="submitMcq"
                    @go="goToQuestion"
                />
            </div>
        </div>

        <!-- ==========================================================
             ANSWERING: BOTTOM BAR
        =========================================================== -->
        <div
            v-if="answering && currentQuestion"
            v-show="!blocked"
            class="sticky bottom-0 z-30 flex items-center justify-between gap-2 border-t bg-background/95 px-3 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] backdrop-blur supports-[backdrop-filter]:bg-background/80 sm:px-6"
        >
            <Button
                type="button"
                variant="outline"
                :disabled="currentQuestionIndex === 0 || blocked"
                @click="previousQuestion"
            >
                Previous
            </Button>

            <Button v-if="!isLastQuestion" type="button" @click="nextQuestion">
                Next
            </Button>
            <Button
                v-else
                type="button"
                :disabled="submitting || timeExpired || blocked"
                @click="openReview"
            >
                Review and submit
            </Button>
        </div>
    </div>
</template>
