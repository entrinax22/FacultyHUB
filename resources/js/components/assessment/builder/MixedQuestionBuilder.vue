<script setup lang="ts">
import { Eye, Lock, Plus } from 'lucide-vue-next';
import { computed, nextTick } from 'vue';

import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { confirmAction } from '@/composables/useConfirmDialog';
import {
    blankQuestion,
    newQuestionKey,
    QUESTION_TYPE_LABELS,
} from '@/lib/assignmentTypes';
import type { AssignmentQuestion, QuestionType } from '@/lib/assignmentTypes';
import { fieldError } from '@/lib/formErrors';
import type { FormErrors } from '@/lib/formErrors';
import { holdPlace } from '@/lib/listMotion';

import MixedQuestionCard from './MixedQuestionCard.vue';

const questions = defineModel<AssignmentQuestion[]>({ required: true });

const props = defineProps<{
    errors: FormErrors;
    /** Students have submitted: the structure can no longer change. */
    locked?: boolean;
}>();

const emit = defineEmits<{
    preview: [];
}>();

const total = computed(() =>
    questions.value.reduce(
        (sum, question) => sum + (Number(question.points) || 0),
        0,
    ),
);

const totalLabel = computed(() =>
    Number.isInteger(total.value) ? total.value : total.value.toFixed(2),
);

const countsByType = computed(() =>
    (Object.keys(QUESTION_TYPE_LABELS) as QuestionType[])
        .map((type) => ({
            type,
            count: questions.value.filter(
                (question) => (question.type ?? 'multiple_choice') === type,
            ).length,
        }))
        .filter((entry) => entry.count > 0),
);

async function focusQuestion(index: number) {
    await nextTick();
    document.getElementById(`question-${index}-text`)?.focus();
}

function add(type: QuestionType) {
    questions.value.push(blankQuestion(type));
    void focusQuestion(questions.value.length - 1);
}

function move(index: number, offset: -1 | 1) {
    const target = index + offset;

    if (target < 0 || target >= questions.value.length) {
        return;
    }

    const [item] = questions.value.splice(index, 1);
    questions.value.splice(target, 0, item);
}

function duplicate(index: number) {
    const copy: AssignmentQuestion = JSON.parse(
        JSON.stringify(questions.value[index]),
    );
    // A copy is a new question with new choices.
    delete copy.id;
    copy.key = newQuestionKey();
    copy.choices = copy.choices.map((choice) => ({
        choice_text: choice.choice_text,
        is_correct: choice.is_correct,
    }));
    questions.value.splice(index + 1, 0, copy);
    void focusQuestion(index + 1);
}

async function remove(index: number) {
    const question = questions.value[index];

    // Blank questions go straight away; written ones ask first.
    if (
        question?.question.trim() &&
        !(await confirmAction({
            title: `Delete question ${index + 1}?`,
            message:
                'Its text, answer key and points will be removed. This cannot be undone.',
            confirmText: 'Delete question',
            destructive: true,
        }))
    ) {
        return;
    }

    questions.value.splice(index, 1);
}
</script>

<template>
    <div class="space-y-4">
        <div
            v-if="props.locked"
            class="flex items-start gap-3 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200"
            role="status"
        >
            <Lock class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            <p>
                Students have already started or submitted this assessment, so
                its questions, answer keys, and points are locked to keep their
                scores accurate. You can still edit the title, instructions,
                dates, and other settings.
            </p>
        </div>

        <div
            class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1"
        >
            <p class="text-sm">
                <span class="font-semibold">{{ questions.length }}</span>
                question{{ questions.length === 1 ? '' : 's' }}
                <span v-if="countsByType.length" class="text-muted-foreground">
                    ({{
                        countsByType
                            .map(
                                (entry) =>
                                    `${entry.count} ${QUESTION_TYPE_LABELS[entry.type].toLowerCase()}`,
                            )
                            .join(', ')
                    }})
                </span>
            </p>
            <p class="text-sm" aria-live="polite">
                Total
                <span class="font-semibold tabular-nums">{{ totalLabel }}</span>
                points
                <span class="text-muted-foreground"
                    >— used as the maximum score</span
                >
            </p>
        </div>

        <InputError :message="fieldError(props.errors, 'questions')" />

        <fieldset :disabled="props.locked" class="min-w-0 space-y-4">
            <legend class="sr-only">Questions</legend>

            <p
                v-if="questions.length === 0"
                class="rounded-xl border border-dashed p-6 text-center text-sm text-muted-foreground"
            >
                Add your first question with one of the buttons below.
            </p>

            <TransitionGroup
                tag="div"
                name="card"
                class="relative space-y-4 empty:hidden"
                @before-leave="holdPlace"
            >
                <MixedQuestionCard
                    v-for="(question, index) in questions"
                    :key="question.id ?? question.key ?? index"
                    v-model="questions[index]"
                    :index="index"
                    :total="questions.length"
                    :previous="questions[index - 1]?.question"
                    :errors="props.errors"
                    @move-up="move(index, -1)"
                    @move-down="move(index, 1)"
                    @duplicate="duplicate(index)"
                    @remove="remove(index)"
                />
            </TransitionGroup>

            <div
                v-if="!props.locked"
                class="flex flex-wrap items-center gap-2 rounded-xl border border-dashed p-3"
            >
                <span class="mr-1 text-sm text-muted-foreground">Add</span>
                <Button
                    v-for="(label, type) in QUESTION_TYPE_LABELS"
                    :key="type"
                    type="button"
                    variant="outline"
                    size="sm"
                    @click="add(type)"
                >
                    <Plus class="mr-1 size-3.5" />
                    {{ label }}
                </Button>
            </div>
        </fieldset>

        <div class="flex justify-end">
            <Button
                type="button"
                variant="secondary"
                size="sm"
                :disabled="questions.length === 0"
                @click="emit('preview')"
            >
                <Eye class="mr-1.5 size-4" />
                Preview as student
            </Button>
        </div>
    </div>
</template>
